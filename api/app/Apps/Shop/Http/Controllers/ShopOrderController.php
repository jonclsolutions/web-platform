<?php
/**
 * @file ShopOrderController.php
 * @path app/Apps/Shop/Http/Controllers/ShopOrderController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages comprehensive shop order lifecycle operations, including creation, status tracking, inventory synchronization, and complex financial recalculations.
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Apps\Shop\Models\ShopCoupon;
use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Support\InsufficientStockException;
use App\Apps\Shop\Support\CountryVat;
use App\Apps\Shop\Support\CouponScope;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Support\OrderTotals;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Http\Resources\ShopOrderResource;
use App\Apps\Shop\Http\Requests\ShopOrder\StoreShopOrderRequest;
use App\Apps\Shop\Http\Requests\ShopOrder\UpdateShopOrderRequest;
use App\Support\Time\AppTime;
use App\Traits\LogsActivity;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use App\Traits\AppliesSafeSorting;
use App\Support\Http\PerPage;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;

/**
 * @description Controller responsible for administrative order management.
 * @note Integrates with inventory systems and customer records to maintain data consistency across orders.
 */
class ShopOrderController extends Controller
{
    use LogsActivity, AppliesSafeSorting;

    /**
     * @description Fields the orders may be filtered by with the conditions of the filter builder
     *   (ListFilter) - the creation date and the total amount too, which the old filter of the
     *   admin sent under names the API ignored (filter audit A-01).
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id'                 => ListField::number('id'),
            'order_number'       => ListField::text('order_number'),
            'customer_email'     => ListField::text('customer_email'),
            'customer_last_name' => ListField::text('customer_last_name'),
            'status'             => ListField::choice('status'),
            'payment_status'     => ListField::choice('payment_status'),
            'payment_method_id'  => ListField::choice('payment_method_id'),
            'shipping_method_id' => ListField::choice('shipping_method_id'),
            'final_amount'       => ListField::number('final_amount'),
            'currency'           => ListField::choice('currency', Currencies::SUPPORTED),
            'created_at'         => ListField::date('created_at'),
            'paid_at'            => ListField::date('paid_at'),
        ];
    }

    /**
     * Retrieves a paginated list of orders with flexible filtering options.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = PerPage::of($request);
        $onlyTrashed = filter_var($request->input('only_trashed', false), FILTER_VALIDATE_BOOLEAN);

        $query = ShopOrder::with([
            'customer',
            'paymentMethod',
            'shippingMethod',
            'coupon',
            'items'
        ]);

        $onlyTrashed ? $query->onlyTrashed() : $query->withoutTrashed();

        if ($s = $request->input('search')) {
            $query->where(fn($q) =>
                $q->where('id', $s)
                  ->orWhereRaw(Like::sql('order_number'), [Like::pattern((string) $s)])
                  ->orWhereRaw(Like::sql('shipping_address'), [Like::pattern((string) $s)])
                  ->orWhereRaw(Like::sql('customer_email'), [Like::pattern((string) $s)])
                  ->orWhereRaw(Like::sql('customer_last_name'), [Like::pattern((string) $s)])
                  ->orWhereHas('customer', fn($cq) =>
                      $cq->whereRaw(Like::sql('email'), [Like::pattern((string) $s)])
                        ->orWhereRaw(Like::sql('first_name'), [Like::pattern((string) $s)])
                        ->orWhereRaw(Like::sql('last_name'), [Like::pattern((string) $s)])
                  )
            );
        }

        if ($request->filled('id')) { $query->where('id', $request->input('id')); }
        if ($request->filled('order_number')) { $query->whereRaw(Like::sql('order_number'), [Like::pattern((string) $request->input('order_number'))]); }

        if ($request->filled('status')) {
            $statusValue = $request->input('status');
            if (is_string($statusValue) && str_contains($statusValue, ',')) {
                $query->whereIn('status', explode(',', $statusValue));
            } else {
                $query->where('status', $statusValue);
            }
        }

        if ($request->filled('payment_status')) { $query->where('payment_status', $request->input('payment_status')); }
        if ($request->filled('customer_id')) { $query->where('customer_id', $request->input('customer_id')); }
        if ($request->filled('amount_from')) { $query->where('final_amount', '>=', $request->input('amount_from')); }
        if ($request->filled('amount_to')) { $query->where('final_amount', '<=', $request->input('amount_to')); }
        if ($request->filled('date_from')) { AppTime::whereDay($query, 'created_at', $request->input('date_from'), '>=', 'date_from'); } // days of the person (issue #86)
        if ($request->filled('date_to')) { AppTime::whereDay($query, 'created_at', $request->input('date_to'), '<=', 'date_to'); }

        // Conditions of the filter builder (field · operator · value, ListFilter).
        ListFilter::apply($query, $request, $this->filterFields());

        $this->applySorting($query, $request, 'created_at', 'desc');

        // list preset of a calendar link ("waiting for you" - the same records as its counter)
        match ($request->input('preset')) {
            'open' => $query->awaitingProcessing(),
            default => null,
        };

        // admin charts and reports: only the chart columns and the date of the chosen period
        if ($this->isReportRequest($request)) {
            return $this->respondReport($request, $query, ShopOrderResource::class, ['status', 'payment_status']);
        }

        $noPagination = filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN);
        $data = $noPagination ? $query->get() : $query->paginate($perPage);

        if ($noPagination) {
            return $this->respond(ShopOrderResource::collection($data));
        }

        return $this->respondPaginated($data, ShopOrderResource::class);
    }

    /**
     * Stores a new order and processes associated inventory and customer data.
     */
    public function store(StoreShopOrderRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $totalAmount = 0;
        foreach ($validated['items'] as $itemData) {
            $totalAmount += (float)$itemData['quantity'] * (float)$itemData['unit_price'];
        }

        $currency = $validated['currency'] ?? Currencies::BASE;
        $coupon = !empty($validated['coupon_id']) ? ShopCoupon::find($validated['coupon_id']) : null;
        if (!empty($validated['coupon_id'])) {
            $refusal = $coupon ? $coupon->refusal($totalAmount, $this->discountedGoods($coupon, $validated['items']), $currency) : ShopCoupon::INVALID;
            if ($refusal !== null) {
                return response()->json(['message' => ($coupon ?? new ShopCoupon())->refusalMessage($refusal, $currency)], 422);
            }
        }

        try {
            DB::beginTransaction();

            $vat = CountryVat::forDelivery($validated['shipping_country'], ShopShippingMethod::find($validated['shipping_method_id']));

            // An existing customer (also a trashed one - the e-mail is unique) is only linked:
            // the order keeps its own contact snapshot, the master data stay untouched.
            $customer = ShopCustomer::withTrashed()->where('email', $validated['email'])->first()
                ?? ShopCustomer::create([
                    'email'       => $validated['email'],
                    'first_name'  => $validated['first_name'],
                    'last_name'   => $validated['last_name'],
                    'phone'       => $validated['phone'],
                    'company'     => $validated['company'] ?? null,
                    'ico'         => $validated['ico'] ?? null,
                    'dic'         => $validated['dic'] ?? null,
                    'is_active'   => true,
                    'address'     => $validated['shipping_address'],
                    'city'        => $validated['shipping_city'],
                    'postal_code' => $validated['shipping_postal_code'],
                    'country'     => $validated['shipping_country'],
                ]);

            if ($coupon) { $coupon->increment('usage_count'); }

            $order = ShopOrder::create(ShopOrder::contactSnapshot($validated) + [
                'customer_id'          => $customer->id,
                'order_number'         => ShopOrder::generateOrderNumber(),
                'status'               => $validated['status'] ?? 'pending',
                'payment_status'       => $validated['payment_status'] ?? 'pending',
                'total_amount'         => $totalAmount, // the amounts follow with the lines (OrderTotals)
                'coupon_id'            => $validated['coupon_id'] ?? null,
                'discount_type'        => $coupon?->discount_type,
                'currency'             => $currency,
                'vat_country'          => $vat->country,
                'discount_value'       => $coupon?->valueIn($currency),
                'discount_scope'       => $coupon ? CouponScope::ofCoupon($coupon)->toStored() : null,
                'payment_method_id'    => $validated['payment_method_id'],
                'shipping_method_id'   => $validated['shipping_method_id'],
                'shipping_address'     => $validated['shipping_address'],
                'shipping_city'        => $validated['shipping_city'],
                'shipping_postal_code' => $validated['shipping_postal_code'],
                'shipping_country'     => $validated['shipping_country'],
                'pickup_point'         => $validated['pickup_point'] ?? null,
                'notes'                => $validated['notes'] ?? null,
                'paid_at'              => ($validated['payment_status'] ?? 'pending') === 'paid' ? now() : null,
            ]);

            // An order entered as already cancelled / returned takes nothing out of the stock.
            $holdsStock = in_array($order->status, ShopOrder::STOCK_HOLDING_STATUSES, true);
            foreach ($validated['items'] as $itemData) {
                $quantity = (int)$itemData['quantity'];
                $product = ShopProduct::findOrFail($itemData['product_id']);
                $variantName = null;
                $vatRate = $vat->rate(ShopOrderItem::catalogueVatRate($product->id, $itemData['product_variant_id'] ?? null, $itemData['vat_rate'] ?? null));

                if (!empty($itemData['product_variant_id'])) {
                    $variantName = ShopProductVariant::findOrFail($itemData['product_variant_id'])->variant_name;
                }

                $item = ShopOrderItem::create([
                    'order_id'           => $order->id,
                    'product_id'         => $product->id,
                    'product_variant_id' => $itemData['product_variant_id'] ?? null,
                    'product_name'       => $product->name,
                    'variant_name'       => $variantName,
                    'quantity'           => $quantity,
                    'unit_price'         => $itemData['unit_price'],
                    'total_price'        => $quantity * (float) $itemData['unit_price'],
                    'vat_rate'           => $vatRate,
                ]);
                if ($holdsStock) { $item->adjustStock(-$quantity); }
            }

            $this->recalculateOrderTotals($order, null);
            DB::commit();

            if ($order->customer) { $order->customer->recalculateTotalSpent(); }

            $order->load(['customer', 'paymentMethod', 'shippingMethod', 'coupon', 'items']);
            $this->logAction($request, ShopLog::class, 'create', 'ShopOrder', "Created order: {$order->order_number}.", $order->id, 'ShopOrder');

            return $this->respond(new ShopOrderResource($order), 201);

        } catch (InsufficientStockException $e) {
            DB::rollBack();
            return $e->toResponse();
        } catch (\Exception $e) {
            DB::rollBack();
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopOrder', "Order creation failed: " . $e->getMessage());
            return response()->json(['message' => 'Order creation failed.'], 500);
        }
    }

    /**
     * Retrieves full order details including relations.
     */
    public function show($id): JsonResponse
    {
        $order = ShopOrder::with(['customer', 'paymentMethod', 'shippingMethod', 'coupon', 'items', 'withdrawals'])->findOrFail($id);
        return $this->respond(new ShopOrderResource($order));
    }

    /**
     * Updates an existing order, including customer details, items, and recalculates totals.
     */
    public function update(UpdateShopOrderRequest $request, $id): JsonResponse
    {
        $order = ShopOrder::findOrFail($id);

        try {
            DB::beginTransaction();
            $validated = $request->validated();
            $oldStatus = $order->status;
            $before = $this->pricingInputs($order->load('items'));
            $country = $order->shipping_country;

            // Contact fields change this order's snapshot only, not the customer master data.
            $updateData = collect($validated)->except(['items', 'delete_items', 'first_name', 'last_name', 'email', 'phone', 'company', 'ico', 'dic'])->toArray();
            $order->update(ShopOrder::contactSnapshot($validated) + $updateData);

            // Item edits move stock only while the order (still in its old status) holds it;
            // a status change below then moves the whole - already edited - item set.
            $holdsStock = in_array($oldStatus, ShopOrder::STOCK_HOLDING_STATUSES, true);

            if ($request->has('delete_items')) {
                $deleted = $order->items()->whereIn('id', $request->input('delete_items'))->get();
                foreach ($deleted as $item) {
                    if ($holdsStock) { $item->adjustStock($item->quantity); }
                    $item->delete();
                }
            }

            if ($request->has('items')) {
                $this->updateOrderItems($order, $request->input('items'), $holdsStock);
            }

            $order->load('items');
            if ($this->movedToAnotherVat($order, $before + ['country' => $country])) {
                $order->save();
                $order->items->each->save();
            }
            $this->moveStockOnStatusChange($order, $oldStatus, $order->status);
            $this->recalculateOrderTotals($order, $before);
            DB::commit();

            if ($order->customer) { $order->customer->recalculateTotalSpent(); }

            $order->load(['customer', 'paymentMethod', 'shippingMethod', 'coupon', 'items']);
            $this->logAction($request, ShopLog::class, 'update', 'ShopOrder', "Updated order: {$order->order_number}", $order->id, 'ShopOrder');

            return $this->respond(new ShopOrderResource($order));
        } catch (InsufficientStockException $e) {
            DB::rollBack();
            return $e->toResponse();
        } catch (\Exception $e) {
            DB::rollBack();
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopOrder', "Update failed for ID {$id}: " . $e->getMessage(), (int) $id, 'ShopOrder');
            return response()->json(['message' => 'Update failed.'], 500);
        }
    }

    /**
     * @description Returns the pieces to stock when an active order is cancelled /
     *   returned, and takes them out again when such an order is reopened.
     * @param ShopOrder $order Order with loaded items.
     * @param string $oldStatus Status before the update.
     * @param string $newStatus Status after the update.
     * @return void
     */
    private function moveStockOnStatusChange(ShopOrder $order, string $oldStatus, string $newStatus): void
    {
        $wasHolding = in_array($oldStatus, ShopOrder::STOCK_HOLDING_STATUSES, true);
        $isHolding  = in_array($newStatus, ShopOrder::STOCK_HOLDING_STATUSES, true);

        if ($wasHolding && in_array($newStatus, ShopOrder::STOCK_RELEASED_STATUSES, true)) {
            $order->restoreStock();
        } elseif (!$wasHolding && $isHolding) {
            $order->deductStock();
        }
    }

    /**
     * Performs a soft or hard delete of an order; a hard delete returns the pieces that have not
     * left the warehouse yet (ShopOrder::returnsStockWhenDeleted()).
     */
    public function destroy(Request $request, $id)
    {
        $forceDelete = filter_var($request->input('force_delete', false), FILTER_VALIDATE_BOOLEAN);
        $order = ShopOrder::withTrashed()->with(['items', 'customer'])->findOrFail($id);

        try {
            DB::beginTransaction();

            if ($forceDelete) {
                if ($order->returnsStockWhenDeleted()) { $order->restoreStock(); }
                $order->items()->forceDelete();
                $order->forceDelete();
            } else {
                $order->delete();
            }

            DB::commit();
            if ($order->customer) { $order->customer->recalculateTotalSpent(); }

            $this->logAction($request, ShopLog::class, $forceDelete ? 'hard_delete' : 'soft_delete', 'ShopOrder', "Deleted order ID: $id", (int) $id, 'ShopOrder');

            return response()->json(null, 204);
        } catch (\Exception $e) {
            DB::rollBack();
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopOrder', "Deletion failed for ID {$id}: " . $e->getMessage(), (int) $id, 'ShopOrder');
            return response()->json(['message' => 'Deletion failed.'], 500);
        }
    }

    /**
     * Restores a soft-deleted order.
     */
    public function restore(Request $request, $id): JsonResponse
    {
        $order = ShopOrder::withTrashed()->findOrFail($id);

        try {
            $order->restore();

            $order->load(['customer', 'paymentMethod', 'shippingMethod', 'coupon', 'items']);
            $this->logAction($request, ShopLog::class, 'restore', 'ShopOrder', "Restored order ID: $id", (int) $id, 'ShopOrder');

            return $this->respond(new ShopOrderResource($order));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopOrder', "Restoration failed for ID {$id}: " . $e->getMessage(), (int) $id, 'ShopOrder');
            return response()->json(['message' => 'Order restoration failed.'], 500);
        }
    }

    /**
     * Purges all soft-deleted orders.
     */
    public function forceDeleteAllTrashed(Request $request): JsonResponse
    {
        try {
            $trashedOrders = ShopOrder::onlyTrashed()->with('items')->get();
            $count = $trashedOrders->count();
            DB::beginTransaction();

            foreach ($trashedOrders as $order) {
                if ($order->returnsStockWhenDeleted()) { $order->restoreStock(); }
                $order->items()->forceDelete();
                $order->forceDelete();
            }

            DB::commit();
            $this->logAction($request, ShopLog::class, 'force_delete_all', 'ShopOrder', "Purged trashed orders. Count: $count");
            return response()->json(null, 204);
        } catch (\Exception $e) {
            DB::rollBack();
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopOrder', "Error purging trash: " . $e->getMessage());
            return response()->json(['message' => 'Error purging trash.'], 500);
        }
    }

    /**
     * @description Updates or adds order items during an order update.
     * @param ShopOrder $order The edited order.
     * @param array<int, array<string, mixed>> $items Validated items (with `id` = existing line).
     * @param bool $holdsStock Whether the order holds stock (quantity changes / new lines move it).
     * @return void
     * @note An existing line keeps its stored VAT rate (rate of the sale); a new line gets the
     *   catalogue rate (finding #21) in the country whose VAT the order has.
     */
    private function updateOrderItems(ShopOrder $order, array $items, bool $holdsStock): void
    {
        foreach ($items as $itemData) {
            $quantity = (int) $itemData['quantity'];

            if (isset($itemData['id']) && $itemData['id'] > 0) {
                // Only items of THIS order (IDOR, see header) - a foreign id is ignored.
                $item = $order->items()->find($itemData['id']);
                if ($item) {
                    if ($holdsStock) { $item->adjustStock($item->quantity - $quantity); }
                    $item->update([
                        'quantity' => $quantity,
                        'unit_price' => $itemData['unit_price'],
                        'total_price' => $quantity * $itemData['unit_price'],
                    ]);
                }
            } else {
                $product = ShopProduct::find($itemData['product_id']);
                $variantId = !empty($itemData['product_variant_id']) ? (int) $itemData['product_variant_id'] : null;
                $variant = $variantId ? ShopProductVariant::find($variantId) : null;

                $item = ShopOrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $itemData['product_id'],
                    'product_variant_id' => $variantId,
                    'product_name' => $product->name,
                    'variant_name' => $variant?->variant_name,
                    'quantity' => $quantity,
                    'unit_price' => $itemData['unit_price'],
                    'total_price' => $quantity * $itemData['unit_price'],
                    'vat_rate' => CountryVat::ofOrder($order->vat_country)->rate(ShopOrderItem::catalogueVatRate($product->id, $variantId, $itemData['vat_rate'] ?? null)),
                ]);
                if ($holdsStock) { $item->adjustStock(-$quantity); }
            }
        }
    }

    /**
     * @description What the price of an order is made of - compared before and after an edit.
     * @param ShopOrder $order The order with its lines loaded.
     * @return array{coupon_id: ?int, shipping_method_id: ?int, payment_method_id: ?int, vat_country: ?string, items: array<int, string>}
     */
    private function pricingInputs(ShopOrder $order): array
    {
        return [
            'coupon_id'          => $order->coupon_id === null ? null : (int) $order->coupon_id,
            'shipping_method_id' => $order->shipping_method_id === null ? null : (int) $order->shipping_method_id,
            'payment_method_id'  => $order->payment_method_id === null ? null : (int) $order->payment_method_id,
            'vat_country'        => $order->vat_country,
            'items'              => $order->items->sortBy(fn (ShopOrderItem $item) => $item->id ?? PHP_INT_MAX)->values()
                ->map(fn (ShopOrderItem $item) => "{$item->id}:{$item->quantity}:{$item->unit_price}")->all(),
        ];
    }

    /**
     * @description Another country of the delivery (or another shipping method - a pickup in the shop is a Czech sale)
     *   can change whose VAT the order has: its lines then get the rates of that country. Nothing else changes the
     *   rates of the sale - neither the settings nor the catalogue.
     * @param ShopOrder $order The edited order with loaded lines, changed here (not stored).
     * @param array{country: ?string, shipping_method_id: ?int, vat_country: ?string} $before Country and method before the edit.
     * @return bool Whether the VAT changed.
     */
    private function movedToAnotherVat(ShopOrder $order, array $before): bool
    {
        if ($order->shipping_country === $before['country'] && (int) $order->shipping_method_id === (int) $before['shipping_method_id']) {
            return false;
        }
        $vat = CountryVat::forDelivery($order->shipping_country, ShopShippingMethod::withTrashed()->find($order->shipping_method_id));
        if ($vat->country === $before['vat_country']) {
            return false;
        }
        $order->vat_country = $vat->country;
        foreach ($order->items as $item) {
            $item->vat_rate = $vat->rate(ShopOrderItem::catalogueVatRate((int) $item->product_id, $item->product_variant_id ? (int) $item->product_variant_id : null, $item->vat_rate));
        }

        return true;
    }

    /**
     * @description Price of the entered lines a coupon applies to.
     * @param ShopCoupon $coupon The coupon.
     * @param array<int, array<string, mixed>> $items Validated lines.
     * @return float
     */
    private function discountedGoods(ShopCoupon $coupon, array $items): float
    {
        $products = CouponScope::ofCoupon($coupon)->among(array_column($items, 'product_id'));

        return (float) collect($items)->whereIn('product_id', $products)->sum(fn (array $item) => (float) $item['quantity'] * (float) $item['unit_price']);
    }

    /**
     * @description Amounts of an order with its lines as they are now. The agreed price of an existing
     *   order holds: nothing changed = the stored amounts; the price of the shipping and the fee are
     *   read again only for ANOTHER method and the discount keeps the rule of the time of the sale
     *   (ShopOrder::discountFor()), also when the coupon has expired, is used up or was deleted
     *   (shop audit 2026-12-24, O-01).
     * @param ShopOrder $order The order with loaded (also not stored) lines; another coupon puts its rule into it.
     * @param array{coupon_id: ?int, shipping_method_id: ?int, payment_method_id: ?int, items: array<int, string>}|null $before
     *   pricingInputs() before the edit, null = a new order.
     * @return array<string, float>|null OrderTotals::of(), null = the price did not change.
     */
    private function amountsOf(ShopOrder $order, ?array $before): ?array
    {
        $after = $this->pricingInputs($order);
        if ($after === $before) {
            return null;
        }

        if ($after['coupon_id'] !== ($before['coupon_id'] ?? null)) {
            $coupon = $after['coupon_id'] ? ShopCoupon::find($after['coupon_id']) : null;
            $order->fill([
                'discount_type'   => $coupon?->discount_type,
                'discount_value'  => $coupon?->valueIn($order->currency),
                'discount_scope'  => $coupon ? CouponScope::ofCoupon($coupon)->toStored() : null,
                'discount_amount' => 0,
            ]);
        }

        $sameShipping = $before && $after['shipping_method_id'] === $before['shipping_method_id'];
        $sameFee = $sameShipping && $after['payment_method_id'] === $before['payment_method_id'];
        $order->load(['shippingMethod', 'paymentMethod']);
        $lines = $order->pricedLines();
        $discount = $order->discountFor(OrderTotals::discountable($lines));
        $shipping = $sameShipping
            ? (float) $order->shipping_amount
            : $order->shippingMethod?->priceFor(round((float) $lines->sum('total') - $discount, 2), $order->currency) ?? 0.0;
        $fee = $sameFee ? (float) $order->payment_fee : $order->paymentMethod?->feeWith($order->shippingMethod, $order->currency) ?? 0.0;

        return OrderTotals::of($lines, $discount, $shipping, $fee);
    }

    /**
     * @description Stores the amounts after an edit (amountsOf()) and the share of the discount of every line.
     * @param ShopOrder $order The order.
     * @param array{coupon_id: ?int, shipping_method_id: ?int, payment_method_id: ?int, items: array<int, string>}|null $before
     *   pricingInputs() before the edit, null = a new order.
     * @return void
     */
    private function recalculateOrderTotals(ShopOrder $order, ?array $before): void
    {
        $totals = $this->amountsOf($order->load('items'), $before);
        if ($totals === null) {
            return;
        }
        foreach (OrderTotals::lineDiscounts($order->pricedLines(), $totals['discount_amount']) as $i => $share) {
            $order->items[$i]->update(['discount_amount' => $share]);
        }
        $order->update($totals);
    }

    /**
     * @description Price of an order as the form has it now, by the same rules as saving it - nothing is
     *   stored. The form of the administration shows it, so it does not calculate itself.
     * @param Request $request {order_id? (null = a new order), items [{id?, product_id, product_variant_id?,
     *   quantity, unit_price, vat_rate?}], shipping_method_id?, payment_method_id?, coupon_id?, currency? (a new
     *   order; an existing one keeps its own)}.
     * @return JsonResponse 200 {totals, vat, coupon_problem} | 404 unknown order | 422.
     */
    public function quote(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_id'                   => 'nullable|integer',
            'items'                      => 'present|array|max:500',
            'items.*.id'                 => 'nullable|integer',
            'items.*.product_id'         => 'nullable|integer',
            'items.*.product_variant_id' => 'nullable|integer',
            'items.*.quantity'           => 'nullable|integer|min:0|max:1000000',
            'items.*.unit_price'         => 'nullable|numeric|min:0|max:99999999',
            'items.*.vat_rate'           => 'nullable|numeric|between:0,100',
            'shipping_method_id'         => 'nullable|integer',
            'shipping_country'           => 'nullable|string|max:50',
            'payment_method_id'          => 'nullable|integer',
            'coupon_id'                  => 'nullable|integer',
            'currency'                   => ['nullable', Rule::in(Currencies::SUPPORTED)],
        ]);

        $order = empty($validated['order_id']) ? new ShopOrder(['currency' => $validated['currency'] ?? Currencies::BASE]) : ShopOrder::with('items')->findOrFail($validated['order_id']);
        $stored = $order->exists ? $order->items->keyBy('id') : collect();
        $before = $order->exists ? $this->pricingInputs($order) : null;
        $country = $order->shipping_country;

        $order->fill([
            'shipping_method_id' => $validated['shipping_method_id'] ?? null,
            'payment_method_id'  => $validated['payment_method_id'] ?? null,
            'coupon_id'          => $validated['coupon_id'] ?? null,
            'shipping_country'   => $validated['shipping_country'] ?? $order->shipping_country,
        ]);
        if (!$order->exists) {
            $order->vat_country = CountryVat::forDelivery($order->shipping_country, ShopShippingMethod::find($order->shipping_method_id))->country;
        }
        $vat = CountryVat::ofOrder($order->vat_country);
        $order->setRelation('items', (new ShopOrderItem())->newCollection(array_map(function (array $input) use ($stored, $vat) {
            $line = $stored->get($input['id'] ?? 0)?->replicate() ?? new ShopOrderItem();
            $productId = (int) ($line->product_id ?? $input['product_id'] ?? 0);
            $variantId = $line->product_variant_id ?? $input['product_variant_id'] ?? null;
            $line->id = $stored->has($input['id'] ?? 0) ? (int) $input['id'] : null;

            return $line->fill([
                'product_id'         => $productId,
                'product_variant_id' => $variantId,
                'quantity'           => (int) ($input['quantity'] ?? 0),
                'unit_price'         => (float) ($input['unit_price'] ?? 0),
                'total_price'        => (int) ($input['quantity'] ?? 0) * (float) ($input['unit_price'] ?? 0),
                'vat_rate'           => $line->vat_rate ?? $vat->rate(ShopOrderItem::catalogueVatRate($productId, $variantId, $input['vat_rate'] ?? null)),
            ]);
        }, $validated['items'])));
        if ($before) {
            $this->movedToAnotherVat($order, $before + ['country' => $country]);
        }

        $problem = $this->newCouponProblem($order, $before);
        if ($problem !== null) {
            $order->coupon_id = null;
        }
        $totals = $this->amountsOf($order, $before);
        if ($totals !== null) {
            $order->fill($totals);
        }

        return $this->respond([
            'totals'         => array_map('floatval', $order->only(['total_amount', 'discount_amount', 'shipping_amount', 'payment_fee', 'tax_amount', 'final_amount'])),
            'vat'            => $order->vatByRate(),
            'coupon_problem' => $problem,
        ]);
    }

    /**
     * @description Why a coupon newly put on the order cannot be used; the coupon an order was sold with is
     *   not checked again - it was used by this very order (O-02).
     * @param ShopOrder $order The order with its lines loaded.
     * @param array<string, mixed>|null $before pricingInputs() of the stored order.
     * @return array{reason: string, min_order_amount: float}|null
     */
    private function newCouponProblem(ShopOrder $order, ?array $before): ?array
    {
        if (!$order->coupon_id || (int) $order->coupon_id === ($before['coupon_id'] ?? null)) {
            return null;
        }
        $coupon = ShopCoupon::find($order->coupon_id);
        $lines = $order->items->map(fn (ShopOrderItem $item) => ['product_id' => $item->product_id, 'quantity' => $item->quantity, 'unit_price' => $item->unit_price])->all();
        $reason = $coupon ? $coupon->refusal((float) $order->items->sum('total_price'), $this->discountedGoods($coupon, $lines), $order->currency) : ShopCoupon::INVALID;

        return $reason === null ? null : ['reason' => $reason, 'min_order_amount' => (float) $coupon?->minimumIn($order->currency)];
    }
}
