<?php
/**
 * @file SalesOrderController.php
 * @path app/Apps/ProjectPortal/Http/Controllers/SalesOrderController.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Orders of the project portal: the public order form (store() - only with the token
 * of a sales lead, VP-05; both consents kept with their document versions, VP-13), the admin list with attachments and audit log, and the editable confirmation
 * e-mail (emailTemplate() / updateEmailTemplate()).
 *
 * Decisions of the audit (PP-04 / 06 / 07 / 08 / 10 / 11, 2026-11):
 * - only the client creates an order (the public form) - the administration has no create route,
 *   it would record the client's GDPR / terms consent on the client's behalf;
 * - what the client ordered stays as sent: the description, the consents, the language and the
 *   lead are never changed. The team corrects the contact data (rectification of personal data,
 *   the log names the changed fields, never their values), sets the salesman, adds files (the
 *   contract) and keeps an internal note;
 * - a lead whose form was sent gets the state `order_received`; an order without a lead (older
 *   records - the form needs a lead since the audit of the public part) has no salesman (null -
 *   the admin shows "without a lead");
 * - deleting for good only from the trash (422 MOVE_TO_TRASH_FIRST); page size capped and typed
 *   text escaped (ListQuery); a full list (`no_pagination`) is not logged here - a real export is
 *   logged by the LogDataExport middleware.
 *
 * @note This resource is NOT a good candidate for future bulk import - store() has
 * an atomic binding to lead_token (lockForUpdate transaction consuming a single-use
 * link) and requires explicit GDPR consent (data_processing_agreement/tos_agreement),
 * which cannot be meaningfully "consented to" retroactively for historical imported data.
 */

namespace App\Apps\ProjectPortal\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Apps\AppManifest;
use App\Apps\ProjectPortal\Models\SalesOrder;
use App\Apps\ProjectPortal\Models\SalesLead;
use App\Apps\ProjectPortal\Models\ProjectPortalLog;
use App\Apps\ProjectPortal\Models\ProjectPortalSetting;
use App\Apps\ProjectPortal\Support\ListQuery;
use App\Support\Legal\LegalDocuments;
use App\Apps\ProjectPortal\Support\SalesOrderEmailTemplate;
use App\Http\Controllers\Api\TranslationController;
use App\Support\Time\AppTime;
use App\Traits\HandlesAttachments;
use App\Traits\LogsActivity;
use App\Apps\ProjectPortal\Http\Resources\SalesOrderResource;
use App\Apps\ProjectPortal\Http\Requests\StoreSalesOrderRequest;
use App\Apps\ProjectPortal\Http\Requests\UpdateSalesOrderRequest;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Apps\ProjectPortal\Mail\SalesOrderReceivedMail;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpKernel\Exception\HttpException;
use App\Traits\AppliesSafeSorting;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Audit\Authorship;

/**
 * @description Controller responsible for orchestrating sales order processing and tracking.
 * @note Automates sales representative assignment based on linked lead records and manages persistent document storage.
 */
class SalesOrderController extends Controller
{
    use HandlesAttachments, AppliesSafeSorting;
    use LogsActivity;

    /**
     * Storage folder for attachments within public disk.
     */
    private const ATTACHMENT_FOLDER = 'web/sales_orders';

    /**
     * @description Request keys of a new order never copied into the audit log: the personal
     *   fields of the model (masked in the changes as well) and the uploaded files (their names).
     */
    private const LOG_PRIVATE_KEYS = [...SalesOrder::AUDIT_MASKED, 'attachments'];

    /**
     * @description Fields the orders may be filtered by with the conditions of the filter builder (ListFilter).
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id'            => ListField::number('id'),
            'client_name'   => ListField::text('client_name'),
            'client_email'  => ListField::text('client_email'),
            'ico'           => ListField::text('ico'),
            'salesman_name' => ListField::text('salesman_name'),
            'created_at'    => ListField::date('created_at'),
        ];
    }

    /**
     * Retrieves a paginated list of sales orders with filtering and eager-loaded lead data.
     */
    public function index(Request $request)
    {
        $perPage = ListQuery::perPage($request);
        $onlyTrashed = filter_var($request->input('only_trashed', false), FILTER_VALIDATE_BOOLEAN);

        $query = SalesOrder::query()->with(['lead', 'project']);
        $onlyTrashed ? $query->onlyTrashed() : $query->withoutTrashed();

        if ($request->filled('search')) {
            ListQuery::search($query, ['client_name', 'salesman_name', 'ico', 'client_email'], (string) $request->input('search'));
        }
        foreach (['id', 'lead_id', 'ico'] as $f) {
            if ($request->filled($f)) $query->where($f, $request->input($f));
        }
        ListQuery::containsFilters($query, $request, ['client_name', 'salesman_name', 'client_email']);

        if ($request->filled('created_at')) AppTime::whereDay($query, 'created_at', $request->created_at); // the day of the person (issue #86)

        // Conditions of the filter builder (field · operator · value, ListFilter).
        ListFilter::apply($query, $request, $this->filterFields());

        $this->applySorting($query, $request, 'id', 'desc');

        // list preset of a calendar link ("waiting for you" - the same records as its counter)
        match ($request->input('preset')) {
            'without_project' => $query->withoutProject(),
            default => null,
        };

        // admin charts and reports: only the chart columns and the date of the chosen period
        if ($this->isReportRequest($request)) {
            return $this->respondReport($request, $query, SalesOrderResource::class, ['salesman_name', 'data_processing_agreement', 'tos_agreement']);
        }

        $noPagination = filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN);

        if ($noPagination) {
            return $this->respond(SalesOrderResource::collection($query->get()));
        }

        $data = $query->paginate($perPage);

        return $this->respondPaginated($data, SalesOrderResource::class);
    }

    /**
     * Stores a new sales order of the public form - only with the token of a lead's link (VP-05):
     * atomically links it to the lead and marks the link as used. Both consents are kept with their
     * time and the privacy policy / terms versions of the page's language (VP-13); the answer is
     * only the id (VP-23).
     */
    public function store(StoreSalesOrderRequest $request): JsonResponse
    {
        $leadToken = (string) $request->validated('lead_token');

        try {
            $validated = $request->safe()->except(['attachments', 'lead_id', 'lead_token']);
            if (($validated['lang'] ?? null) === null) {
                unset($validated['lang']);
            }

            $validated['data_processing_agreement'] = (bool) ($validated['dataProcessingAgreement'] ?? false);
            $validated['tos_agreement'] = (bool) ($validated['tosAgreement'] ?? false);
            unset($validated['dataProcessingAgreement'], $validated['tosAgreement']);
            $validated['consent_at'] = now();
            $validated['privacy_policy_version_id'] = LegalDocuments::versionIdFor('gdpr', $validated['lang'] ?? null);
            $validated['terms_version_id'] = LegalDocuments::versionIdFor('tos', $validated['lang'] ?? null);

            $order = DB::transaction(function () use ($leadToken, $validated) {
                $lead = SalesLead::where('public_token', $leadToken)
                    ->lockForUpdate()
                    ->first();

                if (!$lead) {
                    abort(404, 'The link is invalid or has expired.');
                }

                if ($lead->public_token_used_at) {
                    abort(410, 'This form has already been submitted once and the link cannot be used again.');
                }

                if ($lead->publicTokenExpired()) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(
                        response()->json(['message' => 'The link has expired.', 'error_code' => 'LINK_EXPIRED'], 410)
                    );
                }

                $validated['lead_id'] = $lead->id;
                $validated['salesman_name'] = $lead->salesman_name;

                $order = SalesOrder::create($validated);

                $lead->status = SalesLead::STATUS_ORDER_RECEIVED;
                $lead->public_token_used_at = now();
                $lead->save();

                return $order;
            });

            $this->storeAttachments($request, $order, self::ATTACHMENT_FOLDER);

            $this->logAction($request, ProjectPortalLog::class, 'create', 'SalesOrder', "Created sales order ID: {$order->id}", $order->id, 'SalesOrder', self::LOG_PRIVATE_KEYS);

            try {
                Mail::to($order->client_email)
                    ->queue(new SalesOrderReceivedMail($order));
            } catch (\Throwable $e) {
                report($e); // full detail (class, file, trace) to the core log
                $this->logAction($request, ProjectPortalLog::class, 'error', 'SalesOrder', "Failed to send confirmation email: " . $e->getMessage(), $order->id, 'SalesOrder', self::LOG_PRIVATE_KEYS);
            }

            return response()->json(['data' => ['id' => $order->id]], 201);
        } catch (HttpException $e) {
            $this->logAction($request, ProjectPortalLog::class, 'error', 'SalesOrder', "Sales order creation rejected (token): " . $e->getMessage(), null, null, self::LOG_PRIVATE_KEYS);
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            // Expired lead link (410 LINK_EXPIRED) - the prepared answer as it is.
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ProjectPortalLog::class, 'error', 'SalesOrder', 'Sales order creation rejected (token): link expired', null, null, self::LOG_PRIVATE_KEYS);
            return $e->getResponse();
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ProjectPortalLog::class, 'error', 'SalesOrder', "Error creating sales order: " . $e->getMessage(), null, null, self::LOG_PRIVATE_KEYS);
            return response()->json(['message' => 'Sales order creation failed.'], 500);
        }
    }

    /**
     * Retrieves detailed information about a specific order, including soft-deleted ones
     * and its attachments.
     */
    public function show($id): JsonResponse
    {
        $sales_order = SalesOrder::withTrashed()->with(['lead', 'attachments', 'project'])->findOrFail($id);
        return $this->respond(new SalesOrderResource($sales_order));
    }

    /**
     * Updates an existing order record: the contact data, the salesman and the internal note
     * (UpdateSalesOrderRequest - what the client ordered, the consents and the lead cannot be
     * changed). Newly uploaded attachments are ADDED to the existing set (not replaced).
     */
    public function update(UpdateSalesOrderRequest $request, $id): JsonResponse
    {
        $order = SalesOrder::findOrFail($id);

        try {
            $validated = $request->safe()->except(['attachments']);

            $order->update($validated);

            $this->storeAttachments($request, $order, self::ATTACHMENT_FOLDER);

            $changed = array_keys(array_diff_key($order->getChanges(), array_flip(['updated_at', ...Authorship::COLUMNS])));
            $this->logAction($request, ProjectPortalLog::class, 'update', 'SalesOrder', "Updated sales order ID: {$order->id}"
                . ($changed !== [] ? ' (' . implode(', ', $changed) . ')' : ''), $order->id, 'SalesOrder', self::LOG_PRIVATE_KEYS);
            return $this->respond(new SalesOrderResource($order->fresh()->load(['lead', 'attachments', 'project'])));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ProjectPortalLog::class, 'error', 'SalesOrder', "Error updating sales order ID {$id}: " . $e->getMessage(), (int) $id, 'SalesOrder');
            return response()->json(['message' => 'Sales order update failed.'], 500);
        }
    }

    /**
     * Handles soft or hard deletion of an order.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $item = SalesOrder::withTrashed()->with('attachments')->findOrFail($id);

        try {
            $forceDelete = filter_var($request->input('force_delete', false), FILTER_VALIDATE_BOOLEAN);
            if ($forceDelete && !$item->trashed()) {
                return response()->json([
                    'message'    => 'Move the order to the trash first - only an order in the trash can be deleted for good.',
                    'error_code' => 'MOVE_TO_TRASH_FIRST',
                ], 422);
            }

            if ($forceDelete) {
                $this->deleteAllAttachments($item);
                $item->forceDelete();
            } else {
                $item->delete();
            }

            $this->logAction($request, ProjectPortalLog::class, $forceDelete ? 'hard_delete' : 'soft_delete', 'SalesOrder', "Deleted sales order ID: $id", (int) $id, 'SalesOrder');
            return response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ProjectPortalLog::class, 'error', 'SalesOrder', "Error deleting sales order ID $id: " . $e->getMessage(), (int) $id, 'SalesOrder');
            return response()->json(['message' => 'Sales order deletion failed.'], 500);
        }
    }

    /**
     * @description Bulk deletes selected sales orders in a single request - see
     * TableBuilderComponent.onBulkDeleteClick() (calls POST project-portal/sales_orders/bulk-delete).
     * Replicates THE SAME logic as destroy() (cleanup of attachments from disk on
     * force_delete=true) - not generic Model::destroy($ids), which would silently skip
     * this cleanup and leave orphaned files in storage/app/public/sales_orders.
     * @param Request $request Body contains { ids: number[], force_delete?: boolean }.
     */
    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids'          => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*'        => ['integer'],
            'force_delete' => ['sometimes', 'boolean'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));
        $forceDelete = filter_var($validated['force_delete'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $requestedCount = count($ids);
        $deletedCount = 0;

        try {
            DB::transaction(function () use ($ids, $forceDelete, &$deletedCount) {
                // Deleting for good takes only orders already in the trash; the others are skipped.
                $items = ($forceDelete ? SalesOrder::onlyTrashed() : SalesOrder::query())->with('attachments')->whereIn('id', $ids)->get();

                foreach ($items as $item) {
                    if ($forceDelete) {
                        $this->deleteAllAttachments($item);
                        $item->forceDelete();
                    } else {
                        $item->delete();
                    }
                    $deletedCount++;
                }
            });
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ProjectPortalLog::class, 'error', 'SalesOrder', "Error during bulk deletion of sales orders: " . $e->getMessage());
            return response()->json(['message' => 'Bulk deletion failed.'], 500);
        }

        $skippedCount = $requestedCount - $deletedCount;
        $idsPreview = implode(',', array_slice($ids, 0, 50)) . (count($ids) > 50 ? '...' : '');

        $this->logAction(
            $request,
            ProjectPortalLog::class,
            $forceDelete ? 'hard_delete_bulk' : 'soft_delete_bulk',
            'SalesOrder',
            'Bulk ' . ($forceDelete ? 'permanent ' : '') . "deletion of {$deletedCount} sales orders (requested {$requestedCount}, IDs: {$idsPreview}).",
            null,
            'SalesOrder'
        );

        return $this->respond([
            'deleted_count' => $deletedCount,
            'skipped_count' => $skippedCount,
            'requested'     => $requestedCount,
        ]);
    }

    /**
     * Restores a previously soft-deleted order.
     */
    public function restore(Request $request, $id): JsonResponse
    {
        $item = SalesOrder::withTrashed()->findOrFail($id);

        try {
            $item->restore();
            $this->logAction($request, ProjectPortalLog::class, 'restore', 'SalesOrder', "Restored sales order ID: $id", (int) $id, 'SalesOrder');
            return $this->respond(new SalesOrderResource($item->load(['lead', 'attachments'])));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ProjectPortalLog::class, 'error', 'SalesOrder', "Error restoring sales order ID $id: " . $e->getMessage(), (int) $id, 'SalesOrder');
            return response()->json(['message' => 'Sales order restoration failed.'], 500);
        }
    }

    /**
     * Permanently purges all soft-deleted orders and their associated attachment files.
     */
    public function forceDeleteAllTrashed(Request $request): JsonResponse
    {
        try {
            $trashedOrders = SalesOrder::onlyTrashed()->with('attachments')->get();
            $count = $trashedOrders->count();

            foreach ($trashedOrders as $order) {
                $this->deleteAllAttachments($order);
                $order->forceDelete();
            }

            $this->logAction($request, ProjectPortalLog::class, 'force_delete_all', 'SalesOrder', "Emptied sales order trash. Count: $count");
            return response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ProjectPortalLog::class, 'error', 'SalesOrder', "Error emptying sales order trash: " . $e->getMessage());
            return response()->json(['message' => 'Emptying trash failed.'], 500);
        }
    }

    /**
     * @description Editable confirmation e-mail of an order (VT-15) - subject / title / intro /
     *   outro / labels, each an i18n object keyed by language code - and `missing` (language →
     *   keys of the empty texts, the central languages visitors see + Czech).
     * @return JsonResponse { data: { sales_order_email_*_i18n, missing } }
     */
    public function emailTemplate(): JsonResponse
    {
        $settings = ProjectPortalSetting::current();

        return $this->respond($settings->only(ProjectPortalSetting::SALES_ORDER_TEMPLATE_FIELDS) + [
            // texts missing per active language of the editor (the central languages; Czech always)
            'missing' => (object) SalesOrderEmailTemplate::missingByLanguage($settings, TranslationController::activeLanguageCodes(AppManifest::CORE_LANGUAGES)),
        ]);
    }

    /**
     * @description Saves the editable confirmation e-mail of an order (only the permission of the
     *   route, no password confirmation - texts only). Refused (422, `errors.missing`) while a
     *   Czech text is empty - Czech is the default language every other language falls back to.
     * @param Request $request { sales_order_email_*_i18n }.
     * @return JsonResponse { data: { sales_order_email_*_i18n } }
     */
    public function updateEmailTemplate(Request $request): JsonResponse
    {
        $validated = $request->validate(array_fill_keys(ProjectPortalSetting::SALES_ORDER_TEMPLATE_FIELDS, 'sometimes|nullable|array'));

        $settings = ProjectPortalSetting::current();
        $settings->fill($validated);
        if (($missing = SalesOrderEmailTemplate::missingDefaults($settings)) !== []) {
            return response()->json(['message' => SalesOrderEmailTemplate::MISSING_MESSAGE, 'errors' => ['missing' => $missing]], 422);
        }
        $settings->save();

        $this->logAction($request, ProjectPortalLog::class, 'update', 'ProjectPortalSetting', 'Updated confirmation email template (orders).', $settings->id, 'ProjectPortalSetting');

        return $this->respond($settings->only(ProjectPortalSetting::SALES_ORDER_TEMPLATE_FIELDS));
    }
}
