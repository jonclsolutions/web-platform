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
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use App\Traits\AppliesSafeSorting;
use App\Support\Http\PerPage;

/**
 * @description Manages CRUD operations for shop shipping configurations.
 * @note Enforces business rules regarding immutable (hardcoded) shipping logic.
 */
class ShopShippingMethodController extends Controller
{
    use LogsActivity, AppliesSafeSorting;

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
            $query->where(fn($q) => $q->where('code', 'like', "%$s%")
                ->orWhere('name', 'like', "%$s%")
                ->orWhere('description', 'like', "%$s%"));
        }

        foreach (['shipping_type', 'is_active', 'requires_pickup_point', 'allows_cod'] as $f) {
            if ($request->filled($f)) $query->where($f, $request->input($f));
        }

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
     *   be trashed, see destroy()). Orders keep their data - shop_orders.shipping_method_id is
     *   set to NULL by the foreign key.
     * @param Request $request
     * @return JsonResponse 204 | 500.
     */
    public function forceDeleteAllTrashed(Request $request): JsonResponse
    {
        try {
            $count = ShopShippingMethod::onlyTrashed()->count();
            ShopShippingMethod::onlyTrashed()->forceDelete();
            $this->logAction($request, ShopLog::class, 'force_delete_all', 'ShopShippingMethod', "Emptied shipping method trash. Count: $count");
            return response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopShippingMethod', "Error emptying shipping method trash: " . $e->getMessage());
            return response()->json(['message' => 'Emptying trash failed.'], 500);
        }
    }
}
