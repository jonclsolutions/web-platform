<?php
/**
 * @file ShopShippingMethodController.php
 * @path app/Apps/Shop/Http/Controllers/ShopShippingMethodController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Controller managing shipping methods, including filtering, lifecycle operations, and administrative logging. Implements safety checks to protect system-critical hardcoded shipping methods from modification or deletion.
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Http\Resources\ShopShippingMethodResource;
use App\Apps\Shop\Http\Requests\ShopShippingMethod\StoreShopShippingMethodRequest;
use App\Apps\Shop\Http\Requests\ShopShippingMethod\UpdateShopShippingMethodRequest;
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
 * @description Manages CRUD operations for shop shipping configurations.
 * @note Enforces business rules regarding immutable (hardcoded) shipping logic.
 */
class ShopShippingMethodController extends Controller
{
    use LogsActivity, AppliesSafeSorting, RefusesStaleEdit;

    /** @description Error of deleting for good a method some order was sent by. */
    public const USED = 'SHOP_SHIPPING_USED';

    /**
     * @description Fields the shipping methods may be filtered by with the conditions of the filter builder
     *   (ListFilter) - the ID and the name too, which the old filter of the admin sent but the API
     *   ignored (filter audit A-01).
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id'                    => ListField::number('id'),
            'name'                  => ListField::text('name'),
            'code'                  => ListField::text('code'),
            'shipping_type'         => ListField::choice('shipping_type'),
            'base_price'            => ListField::number('base_price'),
            'is_active'             => ListField::choice('is_active', ['1', '0']),
            'requires_pickup_point' => ListField::choice('requires_pickup_point', ['1', '0']),
            'allows_cod'            => ListField::choice('allows_cod', ['1', '0']),
        ];
    }

    /**
     * Retrieves a paginated list of shipping methods with filtering support.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = PerPage::of($request);
        $onlyTrashed = filter_var($request->input('only_trashed', false), FILTER_VALIDATE_BOOLEAN);

        $query = ShopShippingMethod::query();
        $onlyTrashed ? $query->onlyTrashed() : $query->withoutTrashed();

        if ($s = $request->input('search')) {
            $query->where(fn($q) => $q->whereRaw(Like::sql('code'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('name'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('description'), [Like::pattern((string) $s)]));
        }

        foreach (['shipping_type', 'is_active', 'requires_pickup_point', 'allows_cod'] as $f) {
            if ($request->filled($f)) $query->where($f, $request->input($f));
        }

        // Conditions of the filter builder (field · operator · value, ListFilter).
        ListFilter::apply($query, $request, $this->filterFields());

        $this->applySorting($query, $request, 'sort_order', 'asc');

        // admin charts and reports: only the chart columns and the date of the chosen period
        if ($this->isReportRequest($request)) {
            return $this->respondReport($request, $query, ShopShippingMethodResource::class, ['shipping_type', 'allows_cod', 'requires_pickup_point', 'is_active']);
        }

        $data = filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN)
            ? $query->get()
            : $query->paginate($perPage);

        return $data instanceof \Illuminate\Support\Collection
            ? $this->respond(ShopShippingMethodResource::collection($data))
            : $this->respondPaginated($data, ShopShippingMethodResource::class);
    }

    /**
     * Persists a new shipping method into the system.
     * @note An error is written to the audit log; the client gets a generic message only (no
     * internal details).
     */
    public function store(StoreShopShippingMethodRequest $request): JsonResponse
    {
        try {
            $method = ShopShippingMethod::create($request->validated());
            $this->logAction($request, ShopLog::class, 'create', 'ShopShippingMethod', "Created shipping method: {$method->name}", $method->id, 'ShopShippingMethod');
            return $this->respond(new ShopShippingMethodResource($method), 201);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopShippingMethod', "Error creating shipping method: " . $e->getMessage());
            return response()->json(['message' => 'Error creating shipping method.'], 500);
        }
    }

    /**
     * Retrieves a single shipping method by ID.
     */
    public function show($id): JsonResponse
    {
        $method = ShopShippingMethod::withTrashed()->findOrFail($id);
        return $this->respond(new ShopShippingMethodResource($method));
    }

    /**
     * Updates an existing shipping method, enforcing integrity rules for hardcoded methods.
     */
    public function update(UpdateShopShippingMethodRequest $request, $id): JsonResponse
    {
        $method = ShopShippingMethod::withTrashed()->findOrFail($id);
        if ($stale = $this->staleEdit($request, $method)) {
            return $stale;
        }

        try {
            $data = $request->validated();

            if ($method->isHardcoded()) {
                unset($data['code']);
            }

            $method->update($data);
            $this->logAction($request, ShopLog::class, 'update', 'ShopShippingMethod', "Updated shipping method: {$method->name}", $method->id, 'ShopShippingMethod');
            return $this->respond(new ShopShippingMethodResource($method));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopShippingMethod', "Update failed for ID {$id}: " . $e->getMessage(), (int) $id, 'ShopShippingMethod');
            return response()->json(['message' => 'Update failed.'], 500);
        }
    }

    /**
     * Removes a shipping method from the system. Prevents deletion of hardcoded entries.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $item = ShopShippingMethod::withTrashed()->findOrFail($id);

        if ($item->isHardcoded()) {
            return response()->json([
                'message' => 'System shipping methods (Personal pickup / Nearest carrier) cannot be deleted.'
            ], 403);
        }

        $force = filter_var($request->input('force_delete', false), FILTER_VALIDATE_BOOLEAN);
        if ($force && $item->orders()->exists()) {
            return response()->json(['message' => 'A shipping method of some order must be kept.', 'error_code' => self::USED], 422);
        }
        $force ? $item->forceDelete() : $item->delete();

        $this->logAction($request, ShopLog::class, $force ? 'hard_delete' : 'soft_delete', 'ShopShippingMethod', "Deleted shipping method ID: $id", (int) $id, 'ShopShippingMethod');
        return response()->json(null, 204);
    }

    /**
     * Restores a previously soft-deleted shipping method.
     */
    public function restore(Request $request, $id): JsonResponse
    {
        $item = ShopShippingMethod::withTrashed()->findOrFail($id);
        $item->restore();
        $this->logAction($request, ShopLog::class, 'restore', 'ShopShippingMethod', "Restored shipping method ID: $id", (int) $id, 'ShopShippingMethod');
        return $this->respond(new ShopShippingMethodResource($item));
    }

    /**
     * @description Permanently deletes all trashed shipping methods (system methods can never
     *   be trashed, see destroy()). A method of some order is kept: the order
     *   needs its name, the link of the carrier and whether the goods are picked up in the store.
     * @param Request $request
     * @return JsonResponse 204 | 200 {deleted_count, skipped_count} some were kept | 500.
     */
    public function forceDeleteAllTrashed(Request $request): JsonResponse
    {
        try {
            $kept = ShopShippingMethod::onlyTrashed()->whereHas('orders')->count();
            $count = ShopShippingMethod::onlyTrashed()->whereDoesntHave('orders')->forceDelete();
            $this->logAction($request, ShopLog::class, 'force_delete_all', 'ShopShippingMethod', "Emptied shipping method trash. Count: $count, kept (in orders): $kept");
            return $kept > 0 ? $this->respond(['deleted_count' => $count, 'skipped_count' => $kept]) : response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopShippingMethod', "Error emptying shipping method trash: " . $e->getMessage());
            return response()->json(['message' => 'Emptying trash failed.'], 500);
        }
    }
}
