<?php
/**
 * @file WebRawRequestCommissionController.php
 * @path app/Apps/Web/Http/Controllers/WebRawRequestCommissionController.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Manages raw commission request submissions, supporting multiple file
 * attachments, status tracking, and administrative audit logging. The public inquiry form of the
 * website has its own action publicStore() (only the visitor's fields, the consent kept, the id
 * answered - audit of the public part 2026-11).
 */

namespace App\Apps\Web\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Apps\Web\Models\WebRawRequestCommission;
use App\Apps\Web\Models\WebLog;
use App\Support\Time\AppTime;
use App\Traits\HandlesAttachments;
use App\Traits\HandlesImportBatches;
use App\Traits\LogsActivity;
use App\Apps\Web\Http\Resources\WebRawRequestCommissionResource;
use App\Apps\Web\Http\Requests\WebRawRequestCommission\StorePublicRawRequestCommissionRequest;
use App\Apps\Web\Http\Requests\WebRawRequestCommission\StoreWebRawRequestCommissionRequest;
use App\Apps\Web\Http\Requests\WebRawRequestCommission\UpdateWebRawRequestCommissionRequest;
use App\Services\Import\ImportFileParser;
use App\Services\Import\ImportRowValidator;
use App\Support\Legal\LegalDocuments;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Apps\Web\Mail\WebRawRequestCommissionReceived;
use Illuminate\Support\Facades\Mail;
use App\Traits\AppliesSafeSorting;
use App\Support\Http\PerPage;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;

/**
 * @description Controller responsible for processing raw commission inquiries submitted via the website.
 * @note Implements soft-delete functionality and managed file storage for request attachments.
 */
class WebRawRequestCommissionController extends Controller
{
    use HandlesAttachments, AppliesSafeSorting;
    use HandlesImportBatches;
    use LogsActivity;

    /**
     * Storage folder for attachments within the private disk.
     */
    private const ATTACHMENT_FOLDER = 'web/raw_request_commissions';

    /**
     * @description Request keys of a new request never copied into the audit log: the personal
     *   fields of the model (masked in the changes as well) and the uploaded files (their names).
     */
    private const LOG_PRIVATE_KEYS = [...WebRawRequestCommission::AUDIT_MASKED, 'attachments'];

    /**
     * @description Columns allowed to come from the import file - whitelist. `lang`
     * (defaults to 'cz') and `attachment` (file, tabular import cannot carry it)
     * are INTENTIONALLY excluded, just like in the previous central version.
     */
    private const IMPORTABLE_COLUMNS = [
        'thema', 'contact_email', 'contact_phone', 'order_description', 'status', 'priority', 'note',
    ];

    /**
     * Retrieves a paginated or full collection of commission requests with search and filtering.
     */
    /**
     * @description Fields the inquiries may be filtered by with the conditions of the filter builder (ListFilter).
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id'            => ListField::number('id'),
            'thema'         => ListField::choice('thema'),
            'contact_email' => ListField::text('contact_email'),
            'contact_phone' => ListField::text('contact_phone'),
            'status'        => ListField::choice('status'),
            'priority'      => ListField::choice('priority'),
            'created_at'    => ListField::date('created_at'),
        ];
    }

    /**
     * Retrieves a paginated or full collection of commission requests with search and filtering.
     */
    public function index(Request $request)
    {
        $perPage = PerPage::of($request);
        $onlyTrashed = filter_var($request->input('only_trashed', false), FILTER_VALIDATE_BOOLEAN);

        $query = WebRawRequestCommission::query()->with('attachments');
        $onlyTrashed ? $query->onlyTrashed() : $query->withoutTrashed();

        if ($s = $request->input('search')) {
            $query->where(fn($q) => $q->whereRaw(Like::sql('thema'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('order_description'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('contact_email'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('contact_phone'), [Like::pattern((string) $s)]));
        }

        foreach (['id', 'status', 'priority'] as $f) {
            if ($request->filled($f)) $query->where($f, $request->input($f));
        }

        foreach (['contact_email', 'contact_phone', 'thema', 'order_description'] as $f) {
            if ($request->filled($f)) $query->whereRaw(Like::sql($f), [Like::pattern((string) $request->input($f))]);
        }

        if ($request->filled('created_at')) AppTime::whereDay($query, 'created_at', $request->created_at); // the day of the person (issue #86)

        // GraphBuilderComponent date-range filter (admin analytics popup). Independent of the single-day 'created_at' filter above
        // this block, both conditions can (but do not have to) apply simultaneously.
        if ($request->filled('date_from')) {
            AppTime::whereDay($query, 'created_at', $request->input('date_from'), '>=', 'date_from');
        }
        if ($request->filled('date_to')) {
            AppTime::whereDay($query, 'created_at', $request->input('date_to'), '<=', 'date_to');
        }

        // Conditions of the filter builder (field · operator · value, ListFilter).
        ListFilter::apply($query, $request, $this->filterFields());

        $this->applySorting($query, $request, 'id', 'desc');

        // list preset of a calendar link ("waiting for you" - the same records as its counter)
        match ($request->input('preset')) {
            'new' => $query->where('status', 'new'),
            default => null,
        };

        // admin charts and reports: only the chart columns and the date of the chosen period
        if ($this->isReportRequest($request)) {
            return $this->respondReport($request, $query, WebRawRequestCommissionResource::class, ['thema', 'status', 'priority']);
        }

        $noPagination = filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN);
        $data = $noPagination ? $query->get() : $query->paginate($perPage);

        if ($noPagination) {
            return $this->respond(WebRawRequestCommissionResource::collection($data));
        }

        return $this->respondPaginated($data, WebRawRequestCommissionResource::class);
    }

    /**
     * Stores a new commission request created in the administration, handling multiple optional
     * file uploads (the team may set the status, priority and note).
     * @note The audit log rows of the request carry no copy of the contact data or the file names
     *   (LOG_PRIVATE_KEYS) - the changes are masked by the model (AUDIT_MASKED), so an erased
     *   request leaves no copy in the log.
     */
    public function store(StoreWebRawRequestCommissionRequest $request): JsonResponse
    {
        $data = $request->safe()->except(['attachments']);
        // No language = the default of the column (an explicit null used to end in a 500, VP-06).
        if (($data['lang'] ?? null) === null) {
            unset($data['lang']);
        }
        $commission = $this->createCommission($request, $data);

        return $commission === null
            ? response()->json(['message' => 'Request creation failed.'], 500)
            : $this->respond(new WebRawRequestCommissionResource($commission->load('attachments')), 201);
    }

    /**
     * @description The inquiry form of the website (public route, PublicFormGuard in front):
     *   - only the visitor's fields; the request is always new / neutral without a note (VP-01);
     *   - the consent is kept with its time and the privacy policy version of the page's language
     *     (VP-13);
     *   - the answer is only the id - the visitor gets no copy of the record (VP-23).
     * @param StorePublicRawRequestCommissionRequest $request Validated public form.
     * @return JsonResponse 201 {id} | 500
     */
    public function publicStore(StorePublicRawRequestCommissionRequest $request): JsonResponse
    {
        $data = array_filter(
            $request->safe()->only(['thema', 'contact_email', 'contact_phone', 'order_description', 'lang']),
            fn ($value) => $value !== null
        );
        $data['status'] = 'new';
        $data['priority'] = 'neutral';
        $data['privacy_consent_at'] = now();
        $data['privacy_policy_version_id'] = LegalDocuments::versionIdFor('gdpr', $data['lang'] ?? null);

        $commission = $this->createCommission($request, $data);

        return $commission === null
            ? response()->json(['message' => 'Request creation failed.'], 500)
            : response()->json(['data' => ['id' => $commission->id]], 201);
    }

    /**
     * @description Creates the request with its attachments, logs it and queues the confirmation
     *   e-mail to the contact address.
     * @param Request $request Request with the attachments.
     * @param array<string, mixed> $data Columns of the new request.
     * @return WebRawRequestCommission|null Null when the creation failed (reported and logged).
     */
    private function createCommission(Request $request, array $data): ?WebRawRequestCommission
    {
        $private = self::LOG_PRIVATE_KEYS;
        try {
            $commission = WebRawRequestCommission::create($data);

            $this->storeAttachments($request, $commission, self::ATTACHMENT_FOLDER);

            $this->logAction($request, WebLog::class, 'create', 'WebRawRequestCommission', "Commission request created: {$commission->thema}", $commission->id, 'WebRawRequestCommission', $private);

            try {
                Mail::to($commission->contact_email)
                    ->queue(new WebRawRequestCommissionReceived($commission));
            } catch (\Throwable $e) {
                report($e); // full detail (class, file, trace) to the core log
                $this->logAction($request, WebLog::class, 'error', 'WebRawRequestCommission', "Failed to send confirmation email: " . $e->getMessage(), $commission->id, 'WebRawRequestCommission', $private);
            }

            return $commission;
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, WebLog::class, 'error', 'WebRawRequestCommission', "Error creating request: " . $e->getMessage(), null, null, $private);
            return null;
        }
    }

    /**
     * Retrieves a single commission request by ID, including trashed records and attachments.
     */
    public function show($id): JsonResponse
    {
        $rawRequestCommission = WebRawRequestCommission::withTrashed()->with('attachments')->findOrFail($id);
        return $this->respond(new WebRawRequestCommissionResource($rawRequestCommission));
    }

    /**
     * Updates an existing request. Newly uploaded attachments are ADDED to the existing
     * set (not replaced).
     */
    public function update(UpdateWebRawRequestCommissionRequest $request, $id): JsonResponse
    {
        $rawRequestCommission = WebRawRequestCommission::findOrFail($id);

        try {
            $validated = $request->safe()->except(['attachments', 'attachments_removed_ids']);
            $rawRequestCommission->update($validated);

            $removedIds = $request->input('attachments_removed_ids', []);
            if (!empty($removedIds)) {
                $this->deleteAttachmentsByIds($rawRequestCommission, $removedIds);
            }

            $this->storeAttachments($request, $rawRequestCommission, self::ATTACHMENT_FOLDER);

            $this->logAction($request, WebLog::class, 'update', 'WebRawRequestCommission', "Updated request ID: {$rawRequestCommission->id}", $rawRequestCommission->id, 'WebRawRequestCommission');

            return $this->respond(new WebRawRequestCommissionResource($rawRequestCommission->fresh()->load('attachments')));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, WebLog::class, 'error', 'WebRawRequestCommission', "Error updating request ID {$id}: " . $e->getMessage(), (int) $id, 'WebRawRequestCommission');
            return response()->json(['message' => 'Request update failed.'], 500);
        }
    }

    /**
     * Deletes a request (Soft or Hard). On hard delete, all associated attachment files
     * and their DB records are removed too.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $item = WebRawRequestCommission::withTrashed()->with('attachments')->findOrFail($id);

        try {
            $forceDelete = filter_var($request->input('force_delete', false), FILTER_VALIDATE_BOOLEAN);

            if ($forceDelete) {
                $this->deleteAllAttachments($item);
                $item->forceDelete();
            } else {
                $item->delete();
            }

            $this->logAction($request, WebLog::class, $forceDelete ? 'hard_delete' : 'soft_delete', 'WebRawRequestCommission', "Deleted commission request ID: $id", (int) $id, 'WebRawRequestCommission');

            return response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, WebLog::class, 'error', 'WebRawRequestCommission', "Error deleting request ID $id: " . $e->getMessage(), (int) $id, 'WebRawRequestCommission');
            return response()->json(['message' => 'Request deletion failed.'], 500);
        }
    }

    /**
     * @description Bulk deletes selected requests in a single request - see
     * TableBuilderComponent.onBulkDeleteClick() (calls POST
     * web/raw_request_commissions/bulk-delete). Replicates the SAME logic as destroy()
     * (cleanup of attachments from disk when force_delete=true) - not generic Model::destroy($ids),
     * which would silently skip this cleanup and leave orphaned files on disk.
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
                $items = WebRawRequestCommission::withTrashed()->with('attachments')->whereIn('id', $ids)->get();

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
            $this->logAction($request, WebLog::class, 'error', 'WebRawRequestCommission', "Error during bulk deletion of requests: " . $e->getMessage());
            return response()->json(['message' => 'Bulk deletion failed.'], 500);
        }

        $skippedCount = $requestedCount - $deletedCount;
        $idsPreview = implode(',', array_slice($ids, 0, 50)) . (count($ids) > 50 ? '...' : '');

        $this->logAction(
            $request,
            WebLog::class,
            $forceDelete ? 'hard_delete_bulk' : 'soft_delete_bulk',
            'WebRawRequestCommission',
            'Bulk ' . ($forceDelete ? 'permanent ' : '') . "deletion of {$deletedCount} requests (requested {$requestedCount}, IDs: {$idsPreview}).",
            null,
            'WebRawRequestCommission'
        );

        return $this->respond([
            'deleted_count' => $deletedCount,
            'skipped_count' => $skippedCount,
            'requested'     => $requestedCount,
        ]);
    }

    /**
     * @description Downloads an empty import template (CSV/TXT/JSON) with columns
     * from IMPORTABLE_COLUMNS.
     */
    public function importTemplate(Request $request)
    {
        $format = (string) $request->query('format', 'csv');
        if (!in_array($format, ['csv', 'json', 'txt'], true)) {
            return response()->json(['message' => 'Unsupported template format.'], 422);
        }

        $columns = self::IMPORTABLE_COLUMNS;
        $baseFilename = 'import-template-web-raw_request_commissions';

        if ($format === 'csv' || $format === 'txt') {
            $delimiter = $format === 'txt' ? "\t" : ';';
            $mime = $format === 'txt' ? 'text/plain' : 'text/csv';
            return response(implode($delimiter, $columns) . "\n", 200, [
                'Content-Type'        => "{$mime}; charset=UTF-8",
                'Content-Disposition' => "attachment; filename=\"{$baseFilename}.{$format}\"",
            ]);
        }

        // json
        $example = array_fill_keys($columns, '');
        return response(json_encode([$example], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), 200, [
            'Content-Type'        => 'application/json; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$baseFilename}.json\"",
        ]);
    }

    /**
     * @description Dry-run validation of the import file - DOES NOT write anything to DB. Stores
     * the file temporarily and returns an import_token for the subsequent importCommit().
     */
    public function importValidate(
        Request $request,
        ImportFileParser $parser,
        ImportRowValidator $rowValidator
    ): JsonResponse {
        $validated = $request->validate([
            'format' => ['required', 'string', 'in:csv,json,txt'],
            'file'   => ['required', 'file', 'max:10240'],
        ]);

        try {
            $parsed = $parser->parse($request->file('file'), $validated['format'], self::IMPORTABLE_COLUMNS, 20000);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $rules = $rowValidator->buildRules(StoreWebRawRequestCommissionRequest::class, self::IMPORTABLE_COLUMNS);

        $validRows = [];
        $invalidCount = 0;
        $errors = [];
        foreach ($parsed['rows'] as $i => $row) {
            $rowErrors = $rowValidator->validateRow($row, $rules);
            if ($rowErrors === null) {
                $validRows[$i] = $row;
            } else {
                $invalidCount++;
                if (count($errors) < 200) {
                    $errors[] = ['row' => $i + 2, 'errors' => $rowErrors];
                }
            }
        }

        $batch = $this->startImportBatch(
            $request,
            'web/raw_request_commissions',
            $validated['format'],
            count($parsed['rows']),
            count($validRows),
            $invalidCount,
            $errors
        );

        return $this->respond([
            'import_token' => $batch->id,
            'total_rows'   => $batch->total_rows,
            'valid_rows'   => $batch->valid_rows,
            'invalid_rows' => $batch->invalid_rows,
            'errors'       => $errors,
            'can_commit'   => $batch->valid_rows > 0,
        ]);
    }

    /**
     * @description Confirms and executes the actual import write. PARSES AND VALIDATES
     * the file AGAIN (never trusts the dry-run result without verification). DOES NOT CALL store()/Mail::queue() -
     * the import intentionally does not send a confirmation email and cannot carry an attachment.
     */
    public function importCommit(
        Request $request,
        ImportFileParser $parser,
        ImportRowValidator $rowValidator
    ): JsonResponse {
        $validated = $request->validate(['import_token' => ['required', 'integer']]);
        $batch = $this->findPendingImportBatch($request, $validated['import_token']);

        if ($batch === null) {
            return response()->json(['message' => 'Import not found or already processed.'], 404);
        }

        try {
            $result = $this->runImportCommit($batch, function ($uploadedFile) use ($parser, $rowValidator, $batch) {
                $parsed = $parser->parse($uploadedFile, $batch->format, self::IMPORTABLE_COLUMNS, 20000);
                $rules = $rowValidator->buildRules(StoreWebRawRequestCommissionRequest::class, self::IMPORTABLE_COLUMNS);

                $imported = 0;
                DB::transaction(function () use ($parsed, $rules, $rowValidator, &$imported) {
                    foreach ($parsed['rows'] as $row) {
                        if ($rowValidator->validateRow($row, $rules) !== null) {
                            continue;
                        }
                        // Same column whitelist as store(), but INTENTIONALLY WITHOUT attachment and
                        // WITHOUT Mail::queue() - see the class header.
                        WebRawRequestCommission::create(
                            array_intersect_key($row, array_flip(self::IMPORTABLE_COLUMNS))
                        );
                        $imported++;
                    }
                });

                return [
                    'imported_count' => $imported,
                    'skipped_count'  => count($parsed['rows']) - $imported,
                ];
            });

            $this->logAction(
                $request,
                WebLog::class,
                'import',
                'WebRawRequestCommission',
                "Bulk import: added {$result['imported_count']} requests, skipped {$result['skipped_count']} (file '{$batch->original_filename}').",
                null,
                'WebRawRequestCommission'
            );

            return $this->respond([
                'queued'         => false,
                'imported_count' => $result['imported_count'],
                'skipped_count'  => $result['skipped_count'],
                'skip_reasons'   => [],
            ]);
        } catch (\Exception $e) {
            // Expired temporary file - see runImportCommit(), code 410.
            if ($e instanceof \RuntimeException && $e->getCode() === 410) {
                return response()->json(['message' => $e->getMessage()], 410);
            }
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, WebLog::class, 'error', 'WebRawRequestCommission', "Error during import: " . $e->getMessage());
            return response()->json(['message' => 'Import failed.'], 500);
        }
    }

    /**
     * Restores a soft-deleted request.
     */
    public function restore(Request $request, $id): JsonResponse
    {
        $item = WebRawRequestCommission::withTrashed()->findOrFail($id);

        try {
            $item->restore();

            $this->logAction($request, WebLog::class, 'restore', 'WebRawRequestCommission', "Restored request ID: $id", (int) $id, 'WebRawRequestCommission');

            return $this->respond(new WebRawRequestCommissionResource($item->load('attachments')));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, WebLog::class, 'error', 'WebRawRequestCommission', "Error restoring request ID $id: " . $e->getMessage(), (int) $id, 'WebRawRequestCommission');
            return response()->json(['message' => 'Request restoration failed.'], 500);
        }
    }

    /**
     * Permanently deletes all soft-deleted records and all their attachment files.
     */
    public function forceDeleteAllTrashed(Request $request): JsonResponse
    {
        try {
            $trashed = WebRawRequestCommission::onlyTrashed()->with('attachments')->get();
            $count = $trashed->count();

            foreach ($trashed as $item) {
                $this->deleteAllAttachments($item);
                $item->forceDelete();
            }

            $this->logAction($request, WebLog::class, 'force_delete_all', 'WebRawRequestCommission', "Emptied commission trash. Count: $count");

            return response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, WebLog::class, 'error', 'WebRawRequestCommission', "Error emptying commission trash: " . $e->getMessage());
            return response()->json(['message' => 'Emptying trash failed.'], 500);
        }
    }
}
