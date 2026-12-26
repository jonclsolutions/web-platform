<?php
/**
 * @file ShopCustomerController.php
 * @path app/Apps/Shop/Http/Controllers/ShopCustomerController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages CRUD operations for shop customers, including soft-delete lifecycle management, comprehensive audit logging, and bulk trash cleanup.
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Services\CustomerMerge;
use App\Apps\Shop\Support\Refusal;
use App\Support\Http\RequestText;
use Illuminate\Validation\Rule;
use App\Http\Controllers\Controller;
use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Http\Resources\ShopCustomerResource;
use App\Apps\Shop\Http\Requests\ShopCustomer\StoreShopCustomerRequest;
use App\Apps\Shop\Http\Requests\ShopCustomer\UpdateShopCustomerRequest;
use App\Apps\Shop\Services\CustomerDataExport;
use App\Traits\LogsActivity;
use App\Traits\RefusesStaleEdit;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use App\Traits\AppliesSafeSorting;
use App\Support\Http\PerPage;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;

/**
 * @description Controller handling shop customer account administration.
 * @note Implements soft-delete logic to preserve order history integrity while allowing administrative cleanup of inactive accounts.
 */
class ShopCustomerController extends Controller
{
    use LogsActivity, AppliesSafeSorting, RefusesStaleEdit;

    /**
     * @description Fields the customers may be filtered by with the conditions of the filter builder (ListFilter).
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id'          => ListField::number('id'),
            'email'       => ListField::text('email'),
            'first_name'  => ListField::text('first_name'),
            'last_name'   => ListField::text('last_name'),
            'phone'       => ListField::text('phone'),
            'city'        => ListField::text('city'),
            'is_active'   => ListField::choice('is_active', ['1', '0']),
            'total_spent' => ListField::number('total_spent'),
            'created_at'  => ListField::date('created_at'),
        ];
    }

    /**
     * Retrieves a paginated list of customers with optional search and status filtering.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = PerPage::of($request);
        $onlyTrashed = filter_var($request->input('only_trashed', false), FILTER_VALIDATE_BOOLEAN);

        $query = ShopCustomer::withCount('unfinishedOrders');
        $onlyTrashed ? $query->onlyTrashed() : $query->withoutTrashed();

        if ($s = $request->input('search')) {
            $query->where(fn($q) =>
                $q->whereRaw(Like::sql('email'), [Like::pattern((string) $s)])
                  ->orWhereRaw(Like::sql('first_name'), [Like::pattern((string) $s)])
                  ->orWhereRaw(Like::sql('last_name'), [Like::pattern((string) $s)])
                  ->orWhereRaw(Like::sql('phone'), [Like::pattern((string) $s)])
                  ->orWhereHas('emails', fn ($emails) => $emails->whereRaw(Like::sql('email'), [Like::pattern((string) $s)]))
            );
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        // Conditions of the filter builder (field · operator · value, ListFilter).
        ListFilter::apply($query, $request, $this->filterFields());

        $this->applySorting($query, $request, 'created_at', 'desc');

        // admin charts and reports: only the chart columns and the date of the chosen period
        if ($this->isReportRequest($request)) {
            return $this->respondReport($request, $query, ShopCustomerResource::class, ['country', 'is_active']);
        }

        $noPagination = filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN);
        $data = $noPagination ? $query->get() : $query->paginate($perPage);

        if ($noPagination) {
            return $this->respond(ShopCustomerResource::collection($data));
        }

        return $this->respondPaginated($data, ShopCustomerResource::class);
    }

    /**
     * Creates a new customer account.
     */
    public function store(StoreShopCustomerRequest $request): JsonResponse
    {
        try {
            $customer = ShopCustomer::create($request->validated());

            $this->logAction($request, ShopLog::class, 'create', 'ShopCustomer', "Created customer ID: {$customer->id}", $customer->id, 'ShopCustomer');
            return $this->respond(new ShopCustomerResource($customer), 201);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopCustomer', "Customer creation failed: " . $e->getMessage());
            return response()->json(['message' => 'Customer creation failed.'], 500);
        }
    }

    /**
     * Retrieves details for a specific customer.
     */
    public function show($id): JsonResponse
    {
        $customer = ShopCustomer::with('emails')->withCount('unfinishedOrders')->findOrFail($id);
        return $this->respond(new ShopCustomerResource($customer));
    }

    /**
     * Updates an existing customer profile.
     */
    public function update(UpdateShopCustomerRequest $request, $id): JsonResponse
    {
        $customer = ShopCustomer::findOrFail($id);
        if ($stale = $this->staleEdit($request, $customer)) {
            return $stale;
        }

        try {
            $customer->update($request->validated());

            $this->logAction($request, ShopLog::class, 'update', 'ShopCustomer', "Updated customer ID: {$customer->id}", $customer->id, 'ShopCustomer');
            return $this->respond(new ShopCustomerResource($customer));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopCustomer', "Update failed ID {$id}: " . $e->getMessage(), (int) $id, 'ShopCustomer');
            return response()->json(['message' => 'Update failed.'], 500);
        }
    }

    /**
     * Deletes a customer account using soft or hard deletion.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $forceDelete = filter_var($request->input('force_delete', false), FILTER_VALIDATE_BOOLEAN);
        $customer = ShopCustomer::withTrashed()->findOrFail($id);

        if ($forceDelete && $customer->hasRetainedOrders()) {
            return response()->json([
                'message' => 'The customer has orders, which must be kept (accounting documents). Anonymise the customer instead of deleting it permanently.',
                'code'    => 'customer_has_orders',
            ], 409);
        }

        try {
            $forceDelete ? $customer->forceDelete() : $customer->delete();

            $this->logAction($request, ShopLog::class, $forceDelete ? 'hard_delete' : 'soft_delete', 'ShopCustomer', "Deleted customer ID: $id", (int) $id, 'ShopCustomer');
            return response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopCustomer', "Deletion failed ID {$id}: " . $e->getMessage(), (int) $id, 'ShopCustomer');
            return response()->json(['message' => 'Deletion failed.'], 500);
        }
    }

    /**
     * Restores a previously soft-deleted customer account.
     */
    public function restore(Request $request, $id): JsonResponse
    {
        $customer = ShopCustomer::withTrashed()->findOrFail($id);

        try {
            $customer->restore();

            $this->logAction($request, ShopLog::class, 'restore', 'ShopCustomer', "Restored customer ID: $id", (int) $id, 'ShopCustomer');
            return $this->respond(new ShopCustomerResource($customer));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopCustomer', "Restoration failed ID {$id}: " . $e->getMessage(), (int) $id, 'ShopCustomer');
            return response()->json(['message' => 'Restoration failed.'], 500);
        }
    }

    /**
     * @description Records that may be the same person, or the ones found by `search` - for the merge.
     * @param Request $request {search?}.
     * @param int|string $id The kept customer.
     * @return JsonResponse 200 [{id, full_name, email, phone, city, orders_count, reasons}] | 404.
     */
    public function mergeCandidates(Request $request, $id): JsonResponse
    {
        $found = CustomerMerge::candidates(ShopCustomer::findOrFail($id), RequestText::of($request, 'search'));

        return $this->respond($found->map(fn (array $row) => $row['customer']->only(['id', 'email', 'phone', 'city'])
            + ['full_name' => $row['customer']->getFullName(), 'orders_count' => (int) $row['customer']->orders_count, 'reasons' => $row['reasons']])->all());
    }

    /**
     * @description Merges another record into this customer; it cannot be taken back (GuardPermanentDeletion).
     * @param Request $request {customer_id: the record that disappears}.
     * @param int|string $id The kept customer.
     * @return JsonResponse 200 the customer | 404 | 422 the same or an erased record.
     */
    public function merge(Request $request, $id): JsonResponse
    {
        $data = $request->validate(['customer_id' => ['required', 'integer', Rule::exists('shop_customers', 'id')->withoutTrashed()]]);
        $kept = ShopCustomer::findOrFail($id);
        $other = ShopCustomer::findOrFail($data['customer_id']);
        if ($kept->is($other) || $kept->isAnonymized() || $other->isAnonymized()) {
            throw Refusal::because('SHOP_MERGE_IMPOSSIBLE', 'customer_id', 'These records cannot be merged.');
        }
        $kept = CustomerMerge::merge($kept->id, $other->id);
        // No personal data in the audit log - only the ids.
        $this->logAction($request, ShopLog::class, 'update', 'ShopCustomer', "Merged customer ID: {$other->id} into ID: {$kept->id}.", $kept->id, 'ShopCustomer', ShopCustomer::AUDIT_MASKED);

        return $this->respond(new ShopCustomerResource($kept));
    }

    /**
     * @description Everything the e-shop holds about the customer, for his request (GDPR Art. 15 / 20). Logged without the data.
     * @param Request $request Current request.
     * @param int|string $id Customer id (also a trashed one).
     * @return JsonResponse 200 data of CustomerDataExport | 404 unknown | 409 anonymised - nothing is known about him any more.
     */
    public function exportData(Request $request, $id): JsonResponse
    {
        $customer = ShopCustomer::withTrashed()->findOrFail($id);
        if ($customer->isAnonymized()) {
            return response()->json(['message' => 'The customer is already anonymised.'], 409);
        }
        $this->logAction($request, ShopLog::class, 'personal_data_export', 'ShopCustomer', "Exported the personal data of customer ID: {$customer->id}.", $customer->id, 'ShopCustomer');

        return $this->respond(CustomerDataExport::of($customer))->header('Cache-Control', 'no-store');
    }

    /**
     * @description GDPR erasure of a customer that keeps his orders (finding #22): personal
     *   data of the master record are replaced, the orders keep their own contact snapshot.
     * @param Request $request Current request.
     * @param int|string $id Customer id (also a trashed one).
     * @return JsonResponse 200 with the anonymised customer, 404 unknown, 409 already anonymised.
     */
    public function anonymize(Request $request, $id): JsonResponse
    {
        $customer = ShopCustomer::withTrashed()->findOrFail($id);

        if ($customer->isAnonymized()) {
            return response()->json(['message' => 'The customer is already anonymised.'], 409);
        }
        // An unfinished order still has to reach the person; the shop decides knowing it.
        $open = $customer->unfinishedOrders()->count();
        if ($open > 0 && !$request->boolean('confirmed')) {
            return response()->json(['message' => 'The customer has unfinished orders.', 'error_code' => 'SHOP_CUSTOMER_OPEN_ORDERS', 'orders' => $open], 409);
        }

        try {
            $customer->anonymize();

            // No personal data in the audit log - only the id.
            $this->logAction($request, ShopLog::class, 'anonymize', 'ShopCustomer', "Anonymised customer ID: $id (GDPR erasure, orders kept).", (int) $id, 'ShopCustomer', ['first_name', 'last_name', 'email', 'phone']);
            return $this->respond(new ShopCustomerResource($customer->fresh()));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopCustomer', "Anonymisation failed ID {$id}: " . $e->getMessage(), (int) $id, 'ShopCustomer');
            return response()->json(['message' => 'Anonymisation failed.'], 500);
        }
    }

    /**
     * Permanently purges all soft-deleted customers (customers with orders are kept).
     */
    public function forceDeleteAllTrashed(Request $request): JsonResponse
    {
        try {
            $trashedCustomers = ShopCustomer::onlyTrashed()->get();
            $count = 0;
            $skipped = 0;

            foreach ($trashedCustomers as $customer) {
                if ($customer->hasRetainedOrders()) {
                    $skipped++;  // orders must be kept - see the header (finding #22)
                    continue;
                }
                $customer->forceDelete();
                $count++;
            }

            $this->logAction($request, ShopLog::class, 'force_delete_all', 'ShopCustomer', "Customer bin cleanup. Count: $count, kept (with orders): $skipped");

            if ($skipped > 0) {
                return $this->respond([
                    'deleted_count' => $count,
                    'skipped_count' => $skipped,
                ], 200, [], "{$count} customers deleted, {$skipped} kept because they have orders (anonymise them instead).");
            }
            return response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopCustomer', "Cleanup failed: " . $e->getMessage());
            return response()->json(['message' => 'Cleanup failed.'], 500);
        }
    }
}
