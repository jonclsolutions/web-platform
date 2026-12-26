<?php
/**
 * @file ShopCouponController.php
 * @path app/Apps/Shop/Http/Controllers/ShopCouponController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Handles CRUD operations for promotional coupons, including soft-delete functionality, restore capabilities, and integrity-checked batch cleanup.
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Apps\Shop\Models\ShopCoupon;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Http\Resources\ShopCouponResource;
use App\Apps\Shop\Http\Requests\ShopCoupon\StoreShopCouponRequest;
use App\Apps\Shop\Http\Requests\ShopCoupon\UpdateShopCouponRequest;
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
 * @description Controller responsible for managing shop coupon lifecycle and audit logs.
 * @note Features specific cleanup logic to ensure coupons linked to existing order history are not permanently destroyed.
 */
class ShopCouponController extends Controller
{
    use LogsActivity, AppliesSafeSorting, RefusesStaleEdit;

    /**
     * @description Fields the coupons may be filtered by with the conditions of the filter builder
     *   (ListFilter) - the ID and the code too, which the old filter of the admin sent but the API
     *   ignored (filter audit A-01).
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id'             => ListField::number('id'),
            'code'           => ListField::text('code'),
            'description'    => ListField::text('description'),
            'discount_type'  => ListField::choice('discount_type'),
            'discount_value' => ListField::number('discount_value'),
            'applies_to'     => ListField::choice('applies_to'),
            'is_active'      => ListField::choice('is_active', ['1', '0']),
            // days of the installation, as the list shows them (audit 2026-12-03, 3rd round V4)
            'valid_from'     => ListField::installationDay('valid_from'),
            'valid_until'    => ListField::installationDay('valid_until'),
        ];
    }

    /**
     * Retrieves a list of coupons with optional filtering and pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = PerPage::of($request);
        $onlyTrashed = filter_var($request->input('only_trashed', false), FILTER_VALIDATE_BOOLEAN);

        $query = ShopCoupon::query();
        $onlyTrashed ? $query->onlyTrashed() : $query->withoutTrashed();

        if ($s = $request->input('search')) {
            $query->where(fn($q) => $q->whereRaw(Like::sql('code'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('description'), [Like::pattern((string) $s)]));
        }

        foreach (['discount_type', 'applies_to', 'is_active'] as $f) {
            if ($request->filled($f)) $query->where($f, $request->input($f));
        }

        // Conditions of the filter builder (field · operator · value, ListFilter).
        ListFilter::apply($query, $request, $this->filterFields());

        $this->applySorting($query, $request, 'id', 'desc');

        // admin charts and reports: only the chart columns and the date of the chosen period
        if ($this->isReportRequest($request)) {
            return $this->respondReport($request, $query, ShopCouponResource::class, ['discount_type', 'applies_to', 'is_active']);
        }

        $data = filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN)
            ? $query->get()
            : $query->paginate($perPage);

        return $data instanceof \Illuminate\Support\Collection
            ? $this->respond(ShopCouponResource::collection($data))
            : $this->respondPaginated($data, ShopCouponResource::class);
    }

    /**
     * Persists a new coupon.
     */
    public function store(StoreShopCouponRequest $request): JsonResponse
    {
        try {
            $coupon = ShopCoupon::create($request->validated());
            $this->logAction($request, ShopLog::class, 'create', 'ShopCoupon', "Created coupon: {$coupon->code}", $coupon->id, 'ShopCoupon');
            return $this->respond(new ShopCouponResource($coupon), 201);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopCoupon', "Error creating coupon: " . $e->getMessage());
            return response()->json(['message' => 'Error creating coupon.'], 500);
        }
    }

    /**
     * Shows details for a specific coupon (including trashed).
     */
    public function show($id): JsonResponse
    {
        $coupon = ShopCoupon::withTrashed()->findOrFail($id);
        return $this->respond(new ShopCouponResource($coupon));
    }

    /**
     * Updates an existing coupon.
     */
    public function update(UpdateShopCouponRequest $request, $id): JsonResponse
    {
        $coupon = ShopCoupon::withTrashed()->findOrFail($id);
        if ($stale = $this->staleEdit($request, $coupon)) {
            return $stale;
        }

        try {
            $coupon->update($request->validated());
            $this->logAction($request, ShopLog::class, 'update', 'ShopCoupon', "Updated coupon: {$coupon->code}", $coupon->id, 'ShopCoupon');
            return $this->respond(new ShopCouponResource($coupon));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopCoupon', "Update failed ID {$id}: " . $e->getMessage(), (int) $id, 'ShopCoupon');
            return response()->json(['message' => 'Update failed.'], 500);
        }
    }

    /**
     * Permanently deletes all soft-deleted coupons that are not linked to any existing orders.
     */
    public function forceDeleteAllTrashed(Request $request): JsonResponse
    {
        try {
            $trashed = ShopCoupon::onlyTrashed()->get();
            $deletedCount = 0;

            foreach ($trashed as $coupon) {
                $isUsedInOrders = ShopOrder::withTrashed()->where('coupon_id', $coupon->id)->exists();

                if (!$isUsedInOrders) {
                    $coupon->forceDelete();
                    $deletedCount++;
                }
            }

            $this->logAction($request, ShopLog::class, 'force_delete_all', 'ShopCoupon', "Emptied coupon trash. Permanently deleted: {$deletedCount} out of " . $trashed->count() . " (the rest are linked to existing orders).");

            return $deletedCount === $trashed->count() ? response()->json(null, 204) : $this->respond(['deleted_count' => $deletedCount, 'skipped_count' => $trashed->count() - $deletedCount]);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopCoupon', "Error clearing coupon trash: " . $e->getMessage());
            return response()->json(['message' => 'Error clearing coupon trash.'], 500);
        }
    }

    /**
     * @description Deletes a coupon (soft or hard); one used in an order cannot be deleted for good.
     * @return JsonResponse 204 | 422 SHOP_COUPON_USED.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $force = filter_var($request->input('force_delete', false), FILTER_VALIDATE_BOOLEAN);
        $item = ShopCoupon::withTrashed()->findOrFail($id);
        // An order keeps the coupon it was paid with, also an order in the trash.
        if ($force && ShopOrder::withTrashed()->where('coupon_id', $item->id)->exists()) {
            return response()->json(['message' => 'A coupon used in an order must be kept.', 'error_code' => 'SHOP_COUPON_USED'], 422);
        }
        $force ? $item->forceDelete() : $item->delete();
        $this->logAction($request, ShopLog::class, $force ? 'hard_delete' : 'soft_delete', 'ShopCoupon', "Deleted coupon ID: $id", (int) $id, 'ShopCoupon');
        return response()->json(null, 204);
    }

    /**
     * Restores a soft-deleted coupon.
     */
    public function restore(Request $request, $id): JsonResponse
    {
        $item = ShopCoupon::withTrashed()->findOrFail($id);
        $item->restore();
        $this->logAction($request, ShopLog::class, 'restore', 'ShopCoupon', "Restored coupon ID: $id", (int) $id, 'ShopCoupon');
        return $this->respond(new ShopCouponResource($item));
    }
}
