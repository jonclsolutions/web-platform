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

use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Services\OrderSources;
use App\Apps\Shop\Services\PickupStores;
use App\Apps\Shop\Support\WarehouseAccess;
use App\Apps\Shop\Support\WarehouseChoice;
use App\Http\Controllers\Controller;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopProductPrice;
use App\Apps\Shop\Http\Resources\ShopCouponResource;
use App\Apps\Shop\Mail\ShopOrderConfirmation;
use App\Apps\Shop\Models\ShopCoupon;
use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\Refusal;
use App\Apps\Shop\Support\ShopFeatures;
use App\Apps\Shop\Support\InsufficientStockException;
use App\Apps\Shop\Services\OrderProgress;
use App\Apps\Shop\Services\OrderParcels;
use App\Apps\Shop\Services\OrderPacking;
use App\Apps\Shop\Services\OrderStock;
use App\Apps\Shop\Support\BillingAddress;
use App\Apps\Shop\Support\CountryVat;
use App\Apps\Shop\Support\CouponScope;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Support\OrderTotals;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Http\Resources\ShopOrderResource;
use App\Apps\Shop\Http\Requests\ShopOrder\AdvanceOrderRequest;
use App\Apps\Shop\Http\Requests\ShopOrder\AdvanceOrdersRequest;
use App\Apps\Shop\Http\Requests\ShopOrder\PackOrdersRequest;
use App\Apps\Shop\Http\Requests\ShopOrder\ReceiveOrderReturnRequest;
use App\Apps\Shop\Http\Requests\ShopOrder\StoreShopOrderRequest;
use App\Apps\Shop\Http\Requests\ShopOrder\UpdateShopOrderRequest;
use App\Models\Legal\SiteSetting;
use App\Support\Time\AppTime;
use App\Apps\Shop\Http\Requests\ShopOrder\RefundPaymentRequest;
use App\Apps\Shop\Services\OnlineRefunds;
use App\Apps\Shop\Support\StripeException;
use App\Traits\LogsActivity;
use App\Traits\RequiresPasswordConfirmation;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use App\Traits\AppliesSafeSorting;
use App\Support\Http\PerPage;
use App\Support\Database\Like;
use App\Apps\Shop\Support\WordSearch;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Http\RequestText;

/**
 * @description Controller responsible for administrative order management.
 * @note Integrates with inventory systems and customer records to maintain data consistency across orders.
 */
class ShopOrderController extends Controller
{
    use RequiresPasswordConfirmation;
    use LogsActivity, AppliesSafeSorting;

    /** @description Products offered for the typed text. */
    private const FOUND_GOODS = 20;

    /** @description What the detail of an order needs. */
    private const DETAIL = ['customer', 'paymentMethod', 'shippingMethod', 'coupon', 'items.soldProduct', 'items.soldVariant', 'withdrawals', 'complaints', 'payments.refunds', 'shipments.items', 'invoices'];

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
        ])->withExists('shipments');

        $onlyTrashed ? $query->onlyTrashed() : $query->withoutTrashed();

        $this->search($query, RequestText::of($request, 'search'));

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

        // Orders with something to do in the chosen warehouse, or in the ones of the account.
        $chosen = $request->filled('warehouse_id') ? WarehouseChoice::of($request) : false;
        if (($places = $chosen === false ? WarehouseAccess::references($request) : [$chosen]) !== null) {
            $query->inWarehouses($places);
        }

        // Conditions of the filter builder (field · operator · value, ListFilter).
        ListFilter::apply($query, $request, $this->filterFields());

        $this->applySorting($query, $request, 'created_at', 'desc');

        // list preset of a calendar link ("waiting for you" - the same records as its counter)
        match ($request->input('preset')) {
            'open' => $query->awaitingProcessing(),
            // online payments that cannot be settled (the notification of the menu)
            'payments_to_settle' => $query->whereHas('payments', fn ($payments) => $payments->toSettle()),
            // accepted orders whose bank transfer has not come, and differences of changed paid orders
            'held_unpaid' => $query->heldUnpaid(),
            'sent_unpaid' => $query->sentUnpaid(),
            'to_settle' => $query->toSettle(),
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
     * @description Finds orders by what the customer has at hand: number, name, e-mail, phone, address, number of the parcel or name of the goods.
     *   A phone typed with spaces is found too, its groups are words.
     * @param \Illuminate\Database\Eloquent\Builder $query Orders.
     * @param string|null $text Typed text.
     * @return void
     */
    private function search($query, ?string $text): void
    {
        $columns = ['order_number', 'shipping_address', 'shipping_city', 'customer_email', 'customer_first_name', 'customer_last_name', 'customer_company', 'customer_phone', 'tracking_number'];
        WordSearch::apply($query, (string) $text, function ($places, string $word) use ($columns, $text) {
            $pattern = Like::pattern($word);
            if (trim((string) $text) === $word && ctype_digit($word)) {
                $places->orWhere('id', $word);
            }
            $anyOf = function (array $names) use ($pattern) {
                return fn ($related) => $related->where(function ($q) use ($names, $pattern) {
                    foreach ($names as $column) {
                        $q->orWhereRaw(Like::sql($column), [$pattern]);
                    }
                });
            };
            foreach ($columns as $column) {
                $places->orWhereRaw(Like::sql($column), [$pattern]);
            }
            $places->orWhereHas('customer', $anyOf(['email', 'first_name', 'last_name']))
                ->orWhereHas('items', $anyOf(['product_name', 'variant_name']))
                ->orWhereHas('shipments', $anyOf(['tracking_number']));
        });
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

            $vat = CountryVat::forDelivery($validated['shipping_country'] ?? null, ShopShippingMethod::find($validated['shipping_method_id']));

            // An existing customer (also a trashed one - the e-mail is unique) is only linked:
            // the order keeps its own contact snapshot, the master data stay untouched.
            $customer = ShopCustomer::ofEmail($validated['email'])
                ?? ShopCustomer::create([
                    'email'       => $validated['email'],
                    'first_name'  => $validated['first_name'],
                    'last_name'   => $validated['last_name'],
                    'phone'       => $validated['phone'],
                    'company'     => $validated['company'] ?? null,
                    'ico'         => $validated['ico'] ?? null,
                    'dic'         => $validated['dic'] ?? null,
                    'is_active'   => true,
                    'address'     => $validated['shipping_address'] ?? null,
                    'city'        => $validated['shipping_city'] ?? null,
                    'postal_code' => $validated['shipping_postal_code'] ?? null,
                    'country'     => $validated['shipping_country'] ?? null,
                ]);

            $order = ShopOrder::create(ShopOrder::contactSnapshot($validated) + [
                'customer_id'          => $customer->id,
                'order_number'         => ShopOrder::generateOrderNumber(),
                'status'               => $validated['status'] ?? 'pending',
                'payment_status'       => $validated['payment_status'] ?? 'pending',
                'total_amount'         => $totalAmount, // the amounts follow with the lines (OrderTotals)
                'coupon_id'            => $validated['coupon_id'] ?? null,
                'discount_type'        => $coupon?->discount_type,
                'currency'             => $currency,
                'lang'                 => $validated['lang'] ?? ShopOrder::languageOf($validated['email']),
                'vat_country'          => $vat->country,
                'without_vat'          => !$vat->payer,
                'discount_value'       => $coupon?->valueIn($currency),
                'discount_scope'       => $coupon ? CouponScope::ofCoupon($coupon)->toStored() : null,
                'payment_method_id'    => $validated['payment_method_id'],
                'shipping_method_id'   => $validated['shipping_method_id'],
                'shipping_address'     => $validated['shipping_address'] ?? null,
                'shipping_city'        => $validated['shipping_city'] ?? null,
                'shipping_postal_code' => $validated['shipping_postal_code'] ?? null,
                'shipping_country'     => $validated['shipping_country'] ?? null,
                ...Arr::only($validated, BillingAddress::FIELDS),
                'pickup_point'         => $validated['pickup_point'] ?? null,
                ...PickupStores::fields(ShopShippingMethod::find($validated['shipping_method_id']), $validated['pickup_warehouse_id'] ?? null),
                'notes'                => $validated['notes'] ?? null,
                'tracking_number'      => $validated['tracking_number'] ?? null,
                'paid_at'              => ($validated['payment_status'] ?? 'pending') === 'paid' ? now() : null,
            ]);

            // The same rules as in the checkout: the limits hold also for two orders at once.
            if ($coupon && $order->usedCouponId()) {
                ShopCustomer::withTrashed()->whereKey($customer->id)->lockForUpdate()->first();
                $refusal = $coupon->isUsedUpBy($validated['email'], $order->id) ? ShopCoupon::USED_BY_CUSTOMER : ($coupon->claimUse() ? null : ShopCoupon::USED_UP);
                if ($refusal !== null) {
                    DB::rollBack();
                    return response()->json(['message' => $coupon->refusalMessage($refusal, $currency)], 422);
                }
            }

            $lines = [];
            foreach ($validated['items'] as $itemData) {
                $quantity = (int)$itemData['quantity'];
                $product = ShopProduct::findOrFail($itemData['product_id']);
                $vatRate = $vat->rate(ShopOrderItem::catalogueVatRate($product->id, $itemData['product_variant_id'] ?? null, $itemData['vat_rate'] ?? null));

                $variant = empty($itemData['product_variant_id']) ? null : ShopProductVariant::findOrFail($itemData['product_variant_id']);

                $lines[] = ShopOrderItem::create([
                    'order_id'           => $order->id,
                    'product_id'         => $product->id,
                    'product_variant_id' => $itemData['product_variant_id'] ?? null,
                    ...ShopOrderItem::namesOf($product, $variant, $order->lang),
                    'quantity'           => $quantity,
                    'unit_price'         => $itemData['unit_price'],
                    'regular_price'      => ShopOrderItem::regularPriceOf($product, $variant, $order->currency, (float) $itemData['unit_price']),
                    'total_price'        => $quantity * (float) $itemData['unit_price'],
                    'vat_rate'           => $vatRate,
                ]);
            }
            // An order entered as already cancelled / returned takes nothing out of the stock.
            OrderStock::addLines($order, $lines, $order->status);

            $this->recalculateOrderTotals($order, null);
            if ($order->payment_status === 'paid') {
                $order->markPaidInFull();
            }
            DB::commit();

            if ($order->customer) { $order->customer->recalculateTotalSpent(); }

            $order->load(['customer', 'paymentMethod', 'shippingMethod', 'coupon', 'items']);
            $this->logAction($request, ShopLog::class, 'create', 'ShopOrder', "Created order: {$order->order_number}.", $order->id, 'ShopOrder');
            if ($request->boolean('send_confirmation')) {
                $this->sendConfirmation($request, $order);
            }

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
     * @description Sends the customer the confirmation of an order entered or changed by the admin; a failure is only logged, the order stays.
     * @param Request $request The request.
     * @param ShopOrder $order The order.
     * @param bool $updated It is a stored order that has changed.
     * @return void
     */
    private function sendConfirmation(Request $request, ShopOrder $order, bool $updated = false): void
    {
        try {
            Mail::to($order->customer_email)->queue(new ShopOrderConfirmation($order, $updated));
        } catch (\Throwable $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopOrder', 'Failed to send the order confirmation e-mail.', $order->id, 'ShopOrder');
        }
    }

    /**
     * @description What the form of an order offers: goods with their prices, payment and shipping methods, coupons. Only what the form needs, so a person
     *   who takes care of the orders does not have to see the pages of the goods, the methods and the coupons.
     * @return JsonResponse 200 {payment_methods, shipping_methods, coupons, vat_payer, pickup_stores}
     */
    public function formOptions(): JsonResponse
    {
        return $this->respond([
            'payment_methods' => ShopPaymentMethod::orderBy('sort_order')->orderBy('id')->get()->map->only(['id', 'code', 'name', 'is_active'])->all(),
            'shipping_methods' => ShopShippingMethod::orderBy('sort_order')->orderBy('id')->get()
                ->map->only(['id', 'code', 'name', 'shipping_type', 'base_price', 'countries', 'requires_pickup_point', 'currency_prices', 'allows_cod', 'is_active'])->all(),
            'coupons' => ShopFeatures::on(ShopFeatures::COUPONS) ? ShopCouponResource::collection(ShopCoupon::orderByDesc('id')->get()) : [],
            'vat_payer' => ShopSiteSetting::first()->is_vat_payer ?? true,
            'pickup_stores' => ShopWarehouse::pickupStores()->map(PickupStores::card(...))->all(),
        ]);
    }

    /**
     * @description Goods for a line of an order, found by the words of their name, variant, code or EAN.
     * @param Request $request {search?}.
     * @return JsonResponse 200 the first FOUND_GOODS products with prices and variants.
     */
    public function goods(Request $request): JsonResponse
    {
        // The prices of now, a sale included - the same ones the customer would pay.
        $prices = fn (?ShopProductPrice $prices) => $prices ? [
            'vat_rate' => $prices->vat_rate, 'price_eur_with_vat' => $prices->withVatIn(Currencies::BASE),
            'currency_prices' => collect($prices->currency_prices)->map(fn ($price, string $currency) => $prices->withVatIn($currency))->all() ?: null,
        ] : null;

        $query = ShopProduct::with(['prices', 'variants.prices'])->orderBy('name')->orderBy('id')->limit(self::FOUND_GOODS);
        WordSearch::apply($query, (string) RequestText::of($request, 'search'), function ($places, string $word) {
            $pattern = Like::pattern($word);
            foreach (['name', 'sku', 'ean'] as $column) {
                $places->orWhereRaw(Like::sql($column), [$pattern]);
            }
            $places->orWhereHas('variants', fn ($variants) => $variants->where(function ($q) use ($pattern) {
                foreach (['variant_name', 'sku_variant', 'ean'] as $column) {
                    $q->orWhereRaw(Like::sql($column), [$pattern]);
                }
            }));
        });

        return $this->respond($query->get(['id', 'name', 'sku', 'stock_quantity'])->map(fn (ShopProduct $product) => [
            ...$product->only(['id', 'name', 'sku', 'stock_quantity']),
            'prices'   => $prices($product->prices),
            'variants' => $product->variants->map(fn (ShopProductVariant $variant) => $variant->only(['id', 'variant_name', 'sku_variant', 'stock_quantity']) + ['prices' => $prices($variant->prices)])->all(),
        ])->all());
    }

    /**
     * Retrieves full order details including relations.
     */
    public function show($id): JsonResponse
    {
        $order = ShopOrder::with(self::DETAIL)->findOrFail($id);
        return $this->respond(new ShopOrderResource($order));
    }

    /**
     * Updates an existing order, including customer details, items, and recalculates totals.
     */
    public function update(UpdateShopOrderRequest $request, $id): JsonResponse
    {
        ShopOrder::findOrFail($id);

        try {
            DB::beginTransaction();
            // Locked: two edits (or the automatic cancellation) cannot both return the same pieces.
            $order = ShopOrder::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($request->filled('opened_at') && $request->input('opened_at') !== AppTime::api($order->updated_at)) {
                DB::rollBack();
                return response()->json(['message' => 'Somebody changed the order meanwhile.', 'error_code' => 'SHOP_ORDER_CHANGED'], 409);
            }
            $unusual = OrderProgress::unusual($order, $request->input('status', $order->status), $request->input('payment_status', $order->payment_status));
            if (OrderProgress::changesSentAddress($order, $request->validated())) {
                $unusual[] = 'sent_address';
            }
            $wasPaid = $order->payment_status === 'paid';
            $due = (float) $order->amount_due;
            $validated = $request->safe()->except(['opened_at', 'unusual_confirmed', 'count_refund', 'send_confirmation']);
            $order->countEarlierRefund = $request->boolean('count_refund', true);
            $oldStatus = $order->status;
            $usedCoupon = $order->usedCouponId();
            $before = $this->pricingInputs($order->load('items'));
            $country = $order->shipping_country;

            if ($order->shipments()->exists()) {
                // An order sent in more parts has the numbers at its parcels.
                unset($validated['tracking_number']);
            }
            // Contact fields change this order's snapshot only, not the customer master data.
            $updateData = collect($validated)->except(['items', 'delete_items', 'first_name', 'last_name', 'email', 'phone', 'company', 'ico', 'dic'])->toArray();
            if (isset($validated['shipping_method_id']) || array_key_exists('pickup_warehouse_id', $validated)) {
                $store = PickupStores::fields(ShopShippingMethod::withTrashed()->find($validated['shipping_method_id'] ?? $order->shipping_method_id),
                    array_key_exists('pickup_warehouse_id', $validated) ? $validated['pickup_warehouse_id'] : $order->pickup_warehouse_id);
                // The same store keeps the name and the address the buyer was told.
                $updateData = ($store['pickup_warehouse_id'] !== null && $store['pickup_warehouse_id'] === $order->pickup_warehouse_id ? ['pickup_point' => $order->pickup_point] : $store) + $updateData;
            }
            $order->update(ShopOrder::contactSnapshot($validated) + $updateData);
            if ($order->wasChanged('lang')) {
                $order->items()->with(['soldProduct', 'soldVariant'])->get()->each->nameForBuyer($order->lang);
            }

            // Item edits move the stock by the old status; a status change below then moves the whole -
            // already edited - item set.
            if ($request->has('delete_items')) {
                $deleted = $order->items()->whereIn('id', $request->input('delete_items'))->get();
                foreach ($deleted as $item) {
                    OrderStock::removeLine($item, $oldStatus);
                    $item->delete();
                }
            }

            if ($request->has('items')) {
                $this->updateOrderItems($order, $request->input('items'), $oldStatus);
            }

            $order->load('items');
            if ($order->items->isEmpty() && $request->filled('delete_items')) {
                throw Refusal::because('SHOP_ORDER_EMPTY', 'items', 'The order must contain at least one item.');
            }
            if ($problem = $this->newCouponProblem($order, $before)) {
                throw Refusal::because('SHOP_ORDER_COUPON', 'coupon_id', (ShopCoupon::find($order->coupon_id) ?? new ShopCoupon())->refusalMessage($problem['reason'], $order->currency));
            }
            if ($this->movedToAnotherVat($order, $before + ['country' => $country])) {
                $order->save();
                $order->items->each->save();
            }
            OrderStock::followStatus($order, $oldStatus);
            ShopCoupon::moveUse($usedCoupon, $order->usedCouponId());
            $this->recalculateOrderTotals($order, $before);
            if (!$wasPaid && $order->payment_status === 'paid') {
                $order->markPaidInFull();
            }
            if ($wasPaid && $order->payment_status === 'paid' && (float) $order->amount_due !== $due) {
                $unusual[] = 'paid_amount';
            }
            // Asked only now: the new price is known after the change of the lines. Without the confirmation nothing is stored.
            if ($unusual && !$request->boolean('unusual_confirmed')) {
                DB::rollBack();

                return response()->json(['message' => 'Confirm the unusual change of the order.', 'error_code' => 'SHOP_ORDER_UNUSUAL', 'changes' => $unusual, 'amount_due' => (float) $order->amount_due], 409);
            }
            DB::commit();

            if ($order->customer) { $order->customer->recalculateTotalSpent(); }

            $order->load(['customer', 'paymentMethod', 'shippingMethod', 'coupon', 'items']);
            if ($request->boolean('send_confirmation') && $order->customer_email) {
                $this->sendConfirmation($request, $order, true);
            }
            $this->logAction($request, ShopLog::class, 'update', 'ShopOrder', "Updated order: {$order->order_number}" . ($unusual ? ' (confirmed: ' . implode(', ', $unusual) . ')' : ''), $order->id, 'ShopOrder');

            return $this->respond(new ShopOrderResource($order));
        } catch (InsufficientStockException $e) {
            DB::rollBack();
            return $e->toResponse();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopOrder', "Update failed for ID {$id}: " . $e->getMessage(), (int) $id, 'ShopOrder');
            return response()->json(['message' => 'Update failed.'], 500);
        }
    }

    /**
     * @description Does a step of the order (OrderProgress::advance()) and - when asked - tells the buyer. A failed e-mail
     *   never takes the step back, it is logged.
     * @param AdvanceOrderRequest $request {step, tracking_number?, items?, warehouse_id?, reason?, paid?, notify?}.
     * @param int|string $id Order id.
     * @return JsonResponse 200 the order (meta.notified) | 404 | 422 the step is not possible.
     */
    public function advance(AdvanceOrderRequest $request, $id): JsonResponse
    {
        $data = $request->validated();
        if ($data['step'] === OrderProgress::SHIP && !isset($data['warehouse_id'])) {
            $data += $this->ownPlace($request, ShopOrder::with('items')->findOrFail($id));
        }
        [$order, $notified] = $this->doStep($request, (int) $id, $data['step'], $data);

        return $this->respond(new ShopOrderResource($order->load(self::DETAIL)), 200, ['notified' => $notified]);
    }

    /**
     * @description Orders for the printed picking list and packing slips.
     * @param PackOrdersRequest $request {ids}.
     * @return JsonResponse 200 {company: sender on the slip, orders: OrderPacking::of()} | 422.
     */
    public function packing(PackOrdersRequest $request): JsonResponse
    {
        return $this->respond([
            'company' => SiteSetting::first()?->only(['company_name', 'address', 'contact_email', 'contact_phone']),
            'orders'  => OrderPacking::of($request->validated()['ids'], WarehouseAccess::references($request)),
        ]);
    }

    /**
     * @description Does one step for more orders. Each order stands alone: one that cannot do the step (any more) is left out and told, the
     *   others go on. Goods of an order the buyer has withdrawn from are never sent this way.
     * @param AdvanceOrdersRequest $request {ids, step, paid?, notify?}.
     * @return JsonResponse 200 {done, notified, refused: [{id, order_number, reason: state / withdrawn}], unpaid: [{id, order_number}] = sent without the (whole) money} | 422.
     */
    public function advanceMany(AdvanceOrdersRequest $request): JsonResponse
    {
        $data = $request->validated();
        $done = $notified = 0;
        $refused = $unpaid = [];
        foreach (ShopOrder::with('paymentMethod')->whereKey($data['ids'])->orderBy('id')->get() as $order) {
            if ($data['step'] === OrderProgress::SHIP && OrderProgress::isWithdrawn($order)) {
                $refused[] = ['id' => $order->id, 'order_number' => $order->order_number, 'reason' => 'withdrawn'];
                continue;
            }
            try {
                $paid = !empty($data['paid']) && OrderProgress::isPaidAtHandover($order);
                [$sent, $told] = $this->doStep($request, $order->id, $data['step'], ['paid' => $paid] + ($data['step'] === OrderProgress::SHIP ? $this->ownPlace($request, $order) : []));
                if ($data['step'] === OrderProgress::SHIP && $sent->amountToPay() > 0 && !OrderProgress::isPaidAtHandover($sent)) {
                    $unpaid[] = ['id' => $sent->id, 'order_number' => $sent->order_number];
                }
                $done++;
                $notified += (int) $told;
            } catch (ValidationException) {
                $refused[] = ['id' => $order->id, 'order_number' => $order->order_number, 'reason' => 'state'];
            }
        }

        return $this->respond(['done' => $done, 'notified' => $notified, 'refused' => $refused, 'unpaid' => $unpaid]);
    }

    /**
     * @description Nobody sends goods of a warehouse he does not take care of: the first place of a limited account where the order waits.
     * @param Request $request The request.
     * @param ShopOrder $order The order.
     * @return array{warehouse_id?: int} [] = the account is not limited, or nothing waits elsewhere.
     */
    private function ownPlace(Request $request, ShopOrder $order): array
    {
        $mine = WarehouseAccess::ids($request);
        $waiting = $mine === null ? [] : array_column(OrderSources::overview($order), 'id');

        return array_diff($waiting, $mine ?? []) ? ['warehouse_id' => array_values(array_intersect($waiting, $mine))[0] ?? $mine[0]] : [];
    }

    /**
     * @description A step of an order with everything around it: the money of the customer, the log and the e-mail. A failed e-mail never
     *   takes the step back, it is logged.
     * @param Request $request The request (notify).
     * @param int $id Order id.
     * @param string $step Step.
     * @param array<string, mixed> $data Details (OrderProgress::advance()).
     * @return array{0: ShopOrder, 1: bool} The order and whether the buyer is told.
     * @throws ValidationException The step is not possible.
     */
    private function doStep(Request $request, int $id, string $step, array $data): array
    {
        $order = OrderProgress::advance($id, $step, $data);
        $order->customer?->recalculateTotalSpent();
        $this->logAction($request, ShopLog::class, $step === OrderProgress::PAY ? 'payment' : 'update', 'ShopOrder', "Order {$order->order_number}: {$step}" . ($step === OrderProgress::SHIP && $order->status !== 'shipped' ? ' (a part)' : '') . '.', $order->id, 'ShopOrder');
        if (!$request->boolean('notify')) {
            return [$order, false];
        }
        try {
            return [$order, OrderProgress::notify($order, $step, $step === OrderProgress::REFUND && isset($data['amount']) ? (float) $data['amount'] : null)];
        } catch (\Throwable $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopOrder', "Failed to send the e-mail about order {$order->order_number}: " . $e->getMessage(), $order->id, 'ShopOrder');

            return [$order, false];
        }
    }

    /**
     * @description Sends goods of an order from another warehouse than the proposed one (OrderSources::change()).
     * @param Request $request {from, to, items?: [{id, pieces}]} - without items everything that waits in the first one.
     * @param int $id Order id.
     * @return JsonResponse 200 the order | 404 | 422 the goods do not wait there, SHOP_OUT_OF_STOCK in the other one.
     */
    public function changeSource(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'from'           => ['required', ...WarehouseChoice::rules($request)],
            'to'             => ['required', 'different:from', ...WarehouseChoice::anyRules()],
            'items'          => 'sometimes|array|min:1|max:500',
            'items.*.id'     => 'required|integer|distinct',
            'items.*.pieces' => 'required|integer|between:0,1000000',
        ]);
        try {
            [$order, $pieces] = DB::transaction(function () use ($data, $id) {
                $order = ShopOrder::whereKey($id)->lockForUpdate()->firstOrFail()->load('items');

                return [$order, OrderSources::change($order, ShopWarehouse::referenceOf((int) $data['from']), ShopWarehouse::referenceOf((int) $data['to']),
                    isset($data['items']) ? collect($data['items'])->pluck('pieces', 'id')->map(fn ($pieces) => (int) $pieces)->all() : null)];
            });
        } catch (InsufficientStockException $e) {
            return $e->toResponse();
        }
        $this->logAction($request, ShopLog::class, 'update', 'ShopOrder', "Order {$order->order_number}: {$pieces} pcs will be sent from another warehouse.", $order->id, 'ShopOrder');

        return $this->respond(new ShopOrderResource($order->load(self::DETAIL)));
    }

    /**
     * @description Changes the number of a parcel of an order sent in more parts.
     * @param Request $request {tracking_number}.
     * @param int $id Order id.
     * @param int $shipment Parcel id.
     * @return JsonResponse 200 the order | 404 | 422.
     */
    public function updateShipment(Request $request, int $id, int $shipment): JsonResponse
    {
        $data = $request->validate(['tracking_number' => ['present', 'nullable', 'string', 'max:100']]);
        $order = OrderParcels::renumber($id, $shipment, $data['tracking_number']);
        $this->logAction($request, ShopLog::class, 'update', 'ShopOrder', "Order {$order->order_number}: changed the number of parcel ID {$shipment}.", $order->id, 'ShopOrder');

        return $this->respond(new ShopOrderResource($order->load(self::DETAIL)));
    }

    /**
     * @description Takes back a parcel entered by mistake (OrderParcels::takeBack()).
     * @param Request $request Current request.
     * @param int $id Order id.
     * @param int $shipment Parcel id.
     * @return JsonResponse 200 the order | 404 | 422 the order is finished, or its goods have come back.
     */
    public function destroyShipment(Request $request, int $id, int $shipment): JsonResponse
    {
        $order = OrderParcels::takeBack($id, $shipment);
        $order->customer?->recalculateTotalSpent();
        $this->logAction($request, ShopLog::class, 'update', 'ShopOrder', "Order {$order->order_number}: took back parcel ID {$shipment}.", $order->id, 'ShopOrder');

        return $this->respond(new ShopOrderResource($order->load(self::DETAIL)));
    }

    /**
     * @description Returns money of an online payment to the card of the buyer, whole or a part, after the confirmation by the password.
     *   Without an answer of the gateway the refund waits and is sent again by the scheduler.
     * @param RefundPaymentRequest $request {amount, note?, notify?}.
     * @param OnlineRefunds $refunds Service.
     * @param int|string $id Order id.
     * @param int|string $payment Payment id.
     * @return JsonResponse 200 the order (meta.notified, meta.refund = state) | 403 password | 404 | 422 too much, refused by the gateway.
     */
    public function refundPayment(RefundPaymentRequest $request, OnlineRefunds $refunds, $id, $payment): JsonResponse
    {
        $order = ShopOrder::withTrashed()->findOrFail($id);
        $payment = $order->payments()->findOrFail($payment);
        if ($refused = $this->requirePasswordConfirmation($request, "shop-refund:{$payment->id}")) {
            return $refused;
        }
        $amount = round((float) $request->validated('amount'), 2);
        try {
            $refund = $refunds->refund($payment, $amount, $request->validated('note'));
        } catch (StripeException $e) {
            report($e);
            $this->logAction($request, ShopLog::class, 'error', 'ShopPayment (Refund)', "The gateway refused to return {$amount} {$payment->currency} of order {$order->order_number} ({$e->reason}).", $order->id, 'ShopOrder');

            return response()->json(['message' => 'The gateway refused the refund.', 'error_code' => $e->isAboutTheKey() ? 'SHOP_REFUND_KEY' : 'SHOP_REFUND_REFUSED'], 422);
        }
        $this->logAction($request, ShopLog::class, 'payment_refund', 'ShopPayment (Refund)', "Returned {$amount} {$payment->currency} of order {$order->order_number} ({$refund->status}).", $order->id, 'ShopOrder');

        $order = $order->fresh();
        $order->customer?->recalculateTotalSpent();
        $notified = false;
        if ($request->boolean('notify')) {
            try {
                $notified = OrderProgress::notify($order, OrderProgress::REFUND, $amount);
            } catch (\Throwable $e) {
                report($e);
                $this->logAction($request, ShopLog::class, 'error', 'ShopOrder', "Failed to send the e-mail about order {$order->order_number}: " . $e->getMessage(), $order->id, 'ShopOrder');
            }
        }

        return $this->respond(new ShopOrderResource($order->load(self::DETAIL)), 200, ['notified' => $notified, 'refund' => $refund->status]);
    }

    /**
     * @description Receives goods a customer returned (OrderStock::receiveReturn()): good pieces to the stock, damaged
     *   ones written off.
     * @param ReceiveOrderReturnRequest $request {items: [{id, restock, discard}], warehouse_id?, note?, set_returned?}.
     * @param int|string $id Order id.
     * @return JsonResponse 200 the order | 404 | 422 not sent yet, too many pieces.
     */
    public function receiveReturn(ReceiveOrderReturnRequest $request, $id): JsonResponse
    {
        $data = $request->validated();
        [$order, $sum] = DB::transaction(function () use ($data, $id) {
            $order = ShopOrder::whereKey($id)->lockForUpdate()->firstOrFail()->load('items');
            $sum = OrderStock::receiveReturn($order, $data['items'], $data['note'] ?? null, empty($data['warehouse_id']) ? false : ShopWarehouse::referenceOf((int) $data['warehouse_id']));
            // An order that is still being sent stays open.
            if (!empty($data['set_returned']) && !OrderStock::isOnSite($order->status)) {
                $order->update(['status' => 'returned']);
            }

            return [$order, $sum];
        });

        if ($order->customer) { $order->customer->recalculateTotalSpent(); }
        $this->logAction($request, ShopLog::class, 'update', 'ShopOrder', "Received a return of order {$order->order_number}: {$sum['restocked']} pcs to the stock, {$sum['discarded']} pcs written off.", $order->id, 'ShopOrder');

        return $this->respond(new ShopOrderResource($order->load(self::DETAIL)));
    }

    /**
     * Performs a soft or hard delete of an order; both give back the pieces that have not left the
     * warehouse yet - an order in the trash must not hold goods nobody sees (restore() takes them again).
     */
    public function destroy(Request $request, $id)
    {
        $forceDelete = filter_var($request->input('force_delete', false), FILTER_VALIDATE_BOOLEAN);
        ShopOrder::withTrashed()->findOrFail($id);

        try {
            DB::beginTransaction();
            $order = ShopOrder::withTrashed()->with(['items', 'customer'])->lockForUpdate()->findOrFail($id);

            if (!$forceDelete && !$order->trashed() && $order->mustBeKept() && !$request->boolean('confirmed')) {
                DB::rollBack();
                return response()->json(['message' => 'A paid or sent order. Confirm that it goes to the trash.', 'error_code' => 'SHOP_ORDER_DELETE_KEPT'], 409);
            }

            if (OrderStock::isOnSite($order->status) && !$order->trashed()) { OrderStock::release($order); }
            $coupon = $order->usedCouponId();
            if ($forceDelete && $order->mustBeKept()) {
                DB::rollBack();
                return response()->json(['message' => 'A paid or sent order must be kept.', 'error_code' => 'SHOP_ORDER_KEPT'], 422);
            }
            if ($forceDelete) {
                $order->items()->forceDelete();
                $order->forceDelete();
            } else {
                $order->delete();
            }
            // An order in the trash does not use its coupon - restore() takes the use again.
            ShopCoupon::moveUse($coupon, null);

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
     * Restores a soft-deleted order; one that has not left yet sets its pieces aside again (422 when
     * they were sold meanwhile).
     */
    public function restore(Request $request, $id): JsonResponse
    {
        ShopOrder::withTrashed()->findOrFail($id);

        try {
            $order = DB::transaction(function () use ($id) {
                $order = ShopOrder::withTrashed()->lockForUpdate()->findOrFail($id);
                $order->restore();
                if (OrderStock::isOnSite($order->status)) { OrderStock::hold($order->load('items')); }
                ShopCoupon::moveUse(null, $order->usedCouponId());

                return $order;
            });

            $order->load(['customer', 'paymentMethod', 'shippingMethod', 'coupon', 'items']);
            $this->logAction($request, ShopLog::class, 'restore', 'ShopOrder', "Restored order ID: $id", (int) $id, 'ShopOrder');

            return $this->respond(new ShopOrderResource($order));
        } catch (InsufficientStockException $e) {
            return $e->toResponse();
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
            // Paid and sent orders are business documents - they stay in the trash.
            [$kept, $trashedOrders] = $trashedOrders->partition(fn (ShopOrder $order) => $order->mustBeKept());
            $count = $trashedOrders->count();
            DB::beginTransaction();

            foreach ($trashedOrders as $order) {
                if (OrderStock::isOnSite($order->status)) { OrderStock::release($order); }
                $order->items()->forceDelete();
                $order->forceDelete();
            }

            DB::commit();
            $this->logAction($request, ShopLog::class, 'force_delete_all', 'ShopOrder', "Purged trashed orders. Count: $count, kept: {$kept->count()}");

            return $kept->isEmpty() ? response()->json(null, 204) : $this->respond(['deleted_count' => $count, 'skipped_count' => $kept->count()]);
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
     * @param string $status State of the order before the edit (quantity changes / new lines move the stock by it).
     * @return void
     * @note An existing line keeps its stored VAT rate (rate of the sale); a new line gets the
     *   catalogue rate (finding #21) in the country whose VAT the order has.
     */
    private function updateOrderItems(ShopOrder $order, array $items, string $status): void
    {
        $new = [];
        foreach ($items as $itemData) {
            $quantity = (int) $itemData['quantity'];

            if (isset($itemData['id']) && $itemData['id'] > 0) {
                // Only items of THIS order (IDOR, see header) - a foreign id is ignored.
                $item = $order->items()->find($itemData['id']);
                if ($item) {
                    OrderStock::changeLine($item, $quantity, $status);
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

                $new[] = ShopOrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $itemData['product_id'],
                    'product_variant_id' => $variantId,
                    ...ShopOrderItem::namesOf($product, $variant, $order->lang),
                    'quantity' => $quantity,
                    'unit_price' => $itemData['unit_price'],
                    'regular_price' => ShopOrderItem::regularPriceOf($product, $variant, $order->currency, (float) $itemData['unit_price']),
                    'total_price' => $quantity * $itemData['unit_price'],
                    'vat_rate' => CountryVat::ofOrder($order)->rate(ShopOrderItem::catalogueVatRate($product->id, $variantId, $itemData['vat_rate'] ?? null)),
                ]);
            }
        }
        OrderStock::addLines($order, $new, $status);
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
        $vat = CountryVat::forDelivery($order->shipping_country, ShopShippingMethod::withTrashed()->find($order->shipping_method_id), !$order->without_vat);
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

        return OrderTotals::of($lines, $discount, $shipping, $fee, (bool) $order->paymentMethod?->rounds((string) $order->currency));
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
            $sale = CountryVat::forDelivery($order->shipping_country, ShopShippingMethod::find($order->shipping_method_id));
            $order->fill(['vat_country' => $sale->country, 'without_vat' => !$sale->payer]);
        }
        $vat = CountryVat::ofOrder($order);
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
            'totals'         => array_map('floatval', $order->only(['total_amount', 'discount_amount', 'shipping_amount', 'payment_fee', 'rounding_amount', 'tax_amount', 'final_amount'])),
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
        if ($reason === null && $order->customer_email && $coupon->isUsedUpBy((string) $order->customer_email, $order->id)) {
            $reason = ShopCoupon::USED_BY_CUSTOMER;
        }

        return $reason === null ? null : ['reason' => $reason, 'min_order_amount' => (float) $coupon?->minimumIn($order->currency)];
    }
}
