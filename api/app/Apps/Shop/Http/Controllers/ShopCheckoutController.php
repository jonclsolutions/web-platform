<?php
/**
 * @file ShopCheckoutController.php
 * @path app/Apps/Shop/Http/Controllers/ShopCheckoutController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages the end-to-end checkout process, including the price of the cart (quote), order persistence, atomic inventory stock updates, coupon validation, the confirmation e-mail of the order and payment simulation.
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Services\CartReminders;
use App\Apps\Shop\Services\OrderStock;
use App\Apps\Shop\Services\PickupStores;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\TranslationController;
use App\Apps\Shop\Mail\ShopNewOrder;
use App\Apps\Shop\Mail\ShopOrderConfirmation;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopCoupon;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Http\Resources\PlacedOrderResource;
use App\Apps\Shop\Support\BillingAddress;
use App\Apps\Shop\Support\CompanyIds;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Services\OnlinePayments;
use App\Apps\Shop\Services\OrderPricing;
use App\Traits\LogsActivity;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Lottery;
use App\Support\Legal\TermsVersion;
use Illuminate\Validation\Rule;
use App\Apps\Shop\Support\CountryVat;
use App\Apps\Shop\Support\DeliveryCountries;
use App\Apps\Shop\Support\OrderDocuments;
use App\Apps\Shop\Support\Phone;
use App\Apps\Shop\Support\ShopFeatures;
use App\Apps\Shop\Support\ShopLanguage;

/**
 * @description Controller responsible for processing customer checkouts.
 * @note Uses database transactions and row-level locking to prevent race conditions during inventory decrementation.
 */
class ShopCheckoutController extends Controller
{
    use LogsActivity;

    /**
     * @description Checkout fields never copied into the audit log: the contact of the buyer (the
     *   same fields as the personal data of the customer, ShopCustomer::AUDIT_MASKED) - the order
     *   and the customer hold them, an anonymised customer leaves no copy in the log.
     */
    private const LOG_PRIVATE_KEYS = ShopCustomer::AUDIT_MASKED;

    /** @description Difference still taken as the same price (rounding of the browser). */
    private const PRICE_TOLERANCE = 0.011;

    /** @description Code of the 409 answer when the shown total is not the price of now. */
    public const PRICE_CHANGED = 'SHOP_PRICE_CHANGED';

    /** @description `error_code`: the coupon does not apply, `reason` says why (ShopCoupon::refusal()). */
    public const COUPON_REFUSED = 'SHOP_COUPON_REFUSED';

    /** @description Unknown coupon codes a visitor may try in a minute (quote()). */
    public const COUPON_GUESSES = 10;

    /**
     * @description Orchestrates the order creation process: customer identification,
     *   catalogue prices, coupon, stock decrement under row locks, tax calculation; after the
     *   commit the confirmation e-mail goes to the buyer in the language of the storefront
     *   (Directive 2011/83/EU, Art. 8(7)) - a failed e-mail never fails the order (logged).
     * @param Request $request Checkout form (customer, address, methods, coupon_code, items,
     *   lang = language of the storefront; unknown / missing = cz; is_company + company, ico
     *   (required then) and dic - buying on a company; is_company false drops them; country = ISO
     *   code of a delivery country the shipping method serves (U-02); terms_accepted - the consent
     *   with the terms and conditions, required; stored with its time and the accepted wording,
     *   TermsVersion; total_amount - the total the buyer saw, required and only compared with the
     *   price of now); billing_* - the address of the document when it is not the delivery one; pickup_point - the pickup point of the carrier, required for a method that
     *   needs one; pickup_warehouse_id - the store of the shop, required for the pickup when there are more of them).
     * @note The route is guarded like every public form (PublicFormGuard): captcha, honeypot and
     *   the quota of orders per e-mail of the buyer - the confirmation e-mail goes to that address.
     * @return JsonResponse 201 order | 200 the order of the same purchase sent before (checkout_key) | 409 the price changed {error_code, totals} | 422 validation /
     *   coupon / availability | 500 error.
     */
    public function createOrder(Request $request): JsonResponse
    {
        // Lengths = column sizes of shop_customers / shop_orders. IČO / DIČ normalised first
        // (spaces removed, upper case); buying on a company needs the company name and the IČO.
        if ($request->has('is_company') && !$request->boolean('is_company')) {
            // A private buyer: no company data even when the browser sent some.
            $request->merge(['company' => null, 'ico' => null, 'dic' => null]);
        }
        CompanyIds::normalize($request);
        // The country as its ISO code (U-02); a legacy name of a cached page is read as its code.
        if ($request->has('country')) {
            $request->merge(['country' => DeliveryCountries::code($request->input('country')) ?? $request->input('country')]);
        }
        Phone::normalize($request, $request->input('country'));
        // Goods picked up in the shop need no address of the buyer - it is neither asked for nor stored (data minimisation).
        $needsAddress = !is_scalar($request->input('shipping_method_id')) || ShopShippingMethod::needsAddress($request->input('shipping_method_id'), $request->boolean('is_company'));
        $address = $needsAddress ? 'required' : 'nullable';
        $validated = $request->validate([
            'email' => 'required|email|max:150',
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'phone' => ['required', ...Phone::rules()],
            'is_company' => 'sometimes|boolean',
            'company' => 'nullable|required_if:is_company,true|string|max:150',
            'ico' => ['required_if:is_company,true', ...CompanyIds::icoRules(BillingAddress::companyCountry($request, 'country'))],
            'dic' => CompanyIds::DIC_RULE,
            'address' => "{$address}|string|max:255",
            'city' => "{$address}|string|max:100",
            'postal_code' => "{$address}|string|max:10",
            'country' => ['required', 'string', Rule::in(DeliveryCountries::EU)],
            // Only a method that is offered now - a page opened before it was switched off must not order it.
            'payment_method_id' => ['required', 'integer', self::offered('shop_payment_methods')],
            'shipping_method_id' => ['required', 'integer', self::offered('shop_shipping_methods')],
            'pickup_point' => 'nullable|string|max:255',
            // Store the goods are picked up in.
            'pickup_warehouse_id' => 'nullable|integer',
            // Address of the document when it is not the delivery one.
            ...BillingAddress::rules(),
            'coupon_code' => 'nullable|string',
            'notes' => 'nullable|string|max:1000',
            // Consent with the terms and conditions - stored with the order (U-04).
            'terms_accepted' => 'accepted',
            'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer|exists:shop_products,id',
            'items.*.product_variant_id' => 'nullable|integer|exists:shop_product_variants,id',
            'items.*.quantity' => 'required|integer|min:1|max:100000',
            // The total on the screen of the buyer: never the price of the order, only compared with it.
            'total_amount' => 'required|numeric|min:0|max:99999999',
            // Sent by the storefront, never trusted.
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.vat_rate' => 'nullable|numeric|between:0,100',
            'lang' => 'sometimes|nullable|string|max:10',
            // Currency the total was shown in - only one the shop offers now.
            'currency' => ['nullable', 'string', Rule::in(Currencies::shown())],
            // The same purchase sent again (a lost answer, a double click) has the same key.
            'checkout_key' => 'nullable|uuid',
        ], CompanyIds::MESSAGES + Phone::MESSAGES);
        $validated['delivery_country'] = $validated['country'];
        if (!$needsAddress) {
            $validated['address'] = $validated['city'] = $validated['postal_code'] = $validated['country'] = null;
        }
        $key = $validated['checkout_key'] ?? null;
        if ($key === null) {
            return $this->placeOrder($request, $validated);
        }

        // The second one waits for the first one and gets its order.
        return Cache::lock("shop-checkout:{$key}", 60)->block(20, function () use ($request, $validated, $key) {
            $order = ShopOrder::where('checkout_key', $key)->first();

            return $order ? $this->orderAnswer($order, 200) : $this->placeOrder($request, $validated);
        });
    }

    /**
     * @description Creates the order of a validated checkout (see createOrder()).
     * @param Request $request The request.
     * @param array<string, mixed> $validated Validated body.
     * @return JsonResponse
     */
    private function placeOrder(Request $request, array $validated): JsonResponse
    {
        if (!OrderDocuments::arePublished($this->orderLanguage($validated['lang'] ?? null))) {
            return response()->json(['message' => 'Orders are not accepted now: the terms or the privacy policy are not published.', 'error_code' => OrderDocuments::MISSING], 422);
        }
        $currency = $validated['currency'] ?? Currencies::shown()[0];

        $shippingMethod = ShopShippingMethod::findOrFail($validated['shipping_method_id']);
        $paymentMethod = ShopPaymentMethod::findOrFail($validated['payment_method_id']);
        $refused = match (true) {
            // The chosen shipping method must deliver to the chosen country (U-02).
            !$shippingMethod->deliversTo($validated['delivery_country']) => ['shipping_method_id', 'The shipping method does not deliver to the chosen country.'],
            !$shippingMethod->availableIn($currency) => ['shipping_method_id', 'The shipping method is not offered in the chosen currency.'],
            !$paymentMethod->isReady() => ['payment_method_id', 'The payment method is not offered.'],
            !$paymentMethod->availableIn($currency) => ['payment_method_id', 'The payment method is not offered in the chosen currency.'],
            !$shippingMethod->allowsPayment($paymentMethod, $currency) => ['payment_method_id', 'The payment method cannot be used with the chosen shipping method.'],
            $shippingMethod->requires_pickup_point && trim((string) ($validated['pickup_point'] ?? '')) === '' => ['pickup_point', 'Choose a pickup point.'],
            default => null,
        };
        if ($refused) {
            return response()->json(['message' => $refused[1], 'errors' => [$refused[0] => [$refused[1]]]], 422);
        }

        $stores = $shippingMethod->shipping_type === ShopShippingMethod::STORE_PICKUP ? ShopWarehouse::pickupStores()->modelKeys() : [];
        // With a single store there is nothing to choose.
        $store = count($stores) === 1 ? $stores[0] : ($validated['pickup_warehouse_id'] ?? null);
        if ($stores && !in_array($store, $stores, true)) {
            return response()->json(['message' => 'Choose the store.', 'errors' => ['pickup_warehouse_id' => ['Choose the store.']]], 422);
        }

        try {
            DB::beginTransaction();

            $customer = $this->resolveCustomer($validated);

            // Lock and price every line from the catalogue BEFORE anything else is written.
            $coupon = empty($validated['coupon_code']) || !ShopFeatures::on(ShopFeatures::COUPONS) ? null : ShopCoupon::where('code', $validated['coupon_code'])->first();
            $vat = CountryVat::forDelivery($validated['delivery_country'], $shippingMethod);
            $pricing = new OrderPricing($validated['items'], $coupon, true, $currency, $vat);
            $problem = collect($pricing->lines)->pluck('message')->filter()->first();
            if ($problem === null && !empty($validated['coupon_code'])) {
                if ($coupon?->max_usage_per_customer) {
                    ShopCustomer::withTrashed()->whereKey($customer->id)->lockForUpdate()->first(); // two orders at once: one after another
                }
                $reason = match (true) {
                    !$coupon                                    => ShopCoupon::INVALID,
                    $pricing->couponProblem !== null            => $pricing->couponProblem,
                    $coupon->isUsedUpBy($validated['email'])    => ShopCoupon::USED_BY_CUSTOMER,
                    default                                     => null,
                };
                if ($reason !== null) {
                    DB::rollBack();
                    return response()->json(['message' => ($coupon ?? new ShopCoupon())->refusalMessage($reason, $currency), 'error_code' => self::COUPON_REFUSED, 'reason' => $reason], 422);
                }
            }
            if ($problem !== null) {
                DB::rollBack();
                return response()->json(['message' => $problem], 422);
            }

            if (!$shippingMethod->carries($pricing->weight())) {
                DB::rollBack();
                return response()->json(['message' => 'The goods are too heavy for the shipping method.', 'errors' => ['shipping_method_id' => ['The goods are too heavy for the shipping method.']]], 422);
            }

            $totals = $pricing->totals($shippingMethod, $paymentMethod);
            // The buyer orders for the price on the screen: when the catalogue changed since the cart
            // was filled, nothing is ordered and the storefront gets the prices of now to confirm.
            if (abs($totals['final_amount'] - (float) $validated['total_amount']) > self::PRICE_TOLERANCE) {
                DB::rollBack();
                return response()->json([
                    'message'    => 'The price has changed. Check the new total and confirm the order again.',
                    'error_code' => self::PRICE_CHANGED,
                    'totals'     => $totals,
                ], 409);
            }

            if (!$paymentMethod->takes($totals['final_amount'], $currency)) {
                DB::rollBack();
                return response()->json(['message' => 'The amount is too small for this payment.', 'errors' => ['payment_method_id' => ['The amount is too small for this payment.']]], 422);
            }

            if ($coupon) {
                // One use of the coupon is taken atomically with its limit: when a parallel checkout
                // used the last one after the check above, no row matches and the order is refused.
                if (!$coupon->claimUse()) {
                    DB::rollBack();
                    return response()->json(['message' => 'The coupon has been exhausted.'], 422);
                }
            }

            $language = $this->orderLanguage($validated['lang'] ?? null);
            $terms = TermsVersion::current($language);

            $order = ShopOrder::create(ShopOrder::contactSnapshot($validated) + [
                'customer_id' => $customer->id,
                'order_number' => ShopOrder::generateOrderNumber(),
                'checkout_key' => $validated['checkout_key'] ?? null,
                'status' => 'pending',
                // Nothing to pay (a coupon for everything) = paid; it would be asked for and canceled otherwise.
                'payment_status' => $totals['final_amount'] > 0 ? 'pending' : 'paid',
                'currency' => $currency,
                'vat_country' => $vat->country,
                'without_vat' => !$vat->payer,
                ...$totals,
                ...$pricing->discountRule(),
                'payment_method_id' => $validated['payment_method_id'],
                'shipping_method_id' => $validated['shipping_method_id'],
                'shipping_address' => $validated['address'],
                'shipping_city' => $validated['city'],
                'shipping_postal_code' => $validated['postal_code'],
                'shipping_country' => $validated['country'],
                // Goods picked up in the shop have one address at most, the one of the document.
                ...($shippingMethod->shipping_type === ShopShippingMethod::STORE_PICKUP ? [] : Arr::only($validated, BillingAddress::FIELDS)),
                'pickup_point' => $shippingMethod->requires_pickup_point ? trim($validated['pickup_point']) : null,
                ...PickupStores::fields($shippingMethod, $stores ? $store : null),
                'customer_note' => $validated['notes'] ?? null,
                'lang' => $language,
                'terms_accepted_at' => now(),
                'terms_version' => $terms['version'],
                'terms_hash' => $terms['hash'],
            ]);

            $discounts = $pricing->lineDiscounts();
            $items = [];
            foreach ($pricing->lines as $i => $line) {
                /** @var ShopProduct $product */
                $product = $line['product'];
                /** @var ShopProductVariant|null $variant */
                $variant = $line['variant'];

                $items[] = ShopOrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'product_variant_id' => $variant?->id,
                    ...ShopOrderItem::namesOf($product, $variant, $language),
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'regular_price' => ShopOrderItem::regularPriceOf($product, $variant, $currency, $line['unit_price']),
                    'total_price' => $line['total'],
                    'vat_rate' => $line['vat_rate'],
                    'discount_amount' => $discounts[$i],
                ]);
            }
            OrderStock::addLines($order, $items, $order->status);

            DB::commit();

            $customer->recalculateTotalSpent();
            CartReminders::done($order->customer_email);

            $order->load(['customer', 'paymentMethod', 'shippingMethod', 'coupon', 'items']);

            $this->logAction($request, ShopLog::class, 'create', 'ShopOrder (Checkout)', "Created order: {$order->order_number}", $order->id, 'ShopOrder', self::LOG_PRIVATE_KEYS);

            try {
                Mail::to($order->customer_email)->queue(new ShopOrderConfirmation($order));
            } catch (\Throwable $e) {
                report($e); // full detail (class, file, trace) to the core log
                $this->logAction($request, ShopLog::class, 'error', 'ShopOrder (Checkout)', "Failed to send the order confirmation e-mail: " . $e->getMessage(), $order->id, 'ShopOrder', self::LOG_PRIVATE_KEYS);
            }

            $this->tellTheShop($request, $order);

            return $this->orderAnswer($order, 201);

        } catch (\Exception $e) {
            DB::rollBack();
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopOrder (Checkout)', "Error creating order: " . $e->getMessage(), null, null, self::LOG_PRIVATE_KEYS);
            return response()->json(['message' => 'Error creating order.'], 500);
        }
    }

    /**
     * @description Tells the shop about a new order, when it wants to know (`new_order_email`, off by default). A failure never bothers the buyer.
     * @param Request $request The request (log).
     * @param ShopOrder $order The new order.
     * @return void
     */
    private function tellTheShop(Request $request, ShopOrder $order): void
    {
        $email = ShopSiteSetting::first()?->new_order_email;
        if (!$email) {
            return;
        }
        try {
            Mail::to($email)->queue(new ShopNewOrder($order));
        } catch (\Throwable $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopOrder (Checkout)', 'Failed to tell the shop about a new order.', $order->id, 'ShopOrder', self::LOG_PRIVATE_KEYS);
        }
    }

    /**
     * @description Answer of the checkout: the order, the key of its page, which is shown right after, and whether the buyer goes on to
     *   the payment page of the gateway (`pay_online`).
     * @param ShopOrder $order The order.
     * @param int $status 201 = created now, 200 = the same purchase was sent again.
     * @return JsonResponse
     */
    private function orderAnswer(ShopOrder $order, int $status): JsonResponse
    {
        // The buyer's token of the payment simulation (dev / test systems only, VT-16).
        $meta = config('shop.payment_simulation') ? ['payment_token' => $order->paymentSimulationToken()] : [];

        return $this->respond(new PlacedOrderResource($order->loadMissing(['paymentMethod', 'items'])), $status, $meta + ['order_key' => $order->accessKey(), 'pay_online' => OnlinePayments::canPay($order)]);
    }

    /**
     * @description Price of the cart for the checkout page, calculated the same way as the order itself
     *   (OrderPricing): lines with their problems, discount, the offered shipping and payment
     *   methods with their prices, the amounts and the VAT by rate. Nothing is stored.
     * @param Request $request {items, country?, shipping_method_id?, payment_method_id?, coupon_code?,
     *   currency? (one that is not shown = the default one)}.
     *   A method that is not offered (any more) is replaced by the first offered one - the answer
     *   says which methods the amounts are for.
     * @return JsonResponse 200 {orders_open, currency, lines, coupon, shipping_methods, payment_methods, shipping_method_id,
     *   payment_method_id, pickup_stores, totals, vat} | 422.
     * @note Guessing coupon codes is limited: COUPON_GUESSES unknown codes a minute per IP, then
     *   every code answers `too_many`.
     */
    public function quote(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer',
            'items.*.product_variant_id' => 'nullable|integer',
            'items.*.quantity' => 'required|integer|min:1|max:100000',
            'country' => 'nullable|string|max:50',
            'shipping_method_id' => 'nullable|integer',
            'payment_method_id' => 'nullable|integer',
            'coupon_code' => 'nullable|string|max:50',
            'currency' => 'nullable|string|max:3',
            'lang' => 'nullable|string|max:10',
        ]);
        $currency = Currencies::of($request);

        [$coupon, $couponProblem] = $this->quotedCoupon($request, trim((string) ($validated['coupon_code'] ?? '')));
        $country = DeliveryCountries::code($validated['country'] ?? null);

        $shippings = ShopShippingMethod::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (ShopShippingMethod $method) => $method->availableIn($currency) && ($country === null || $method->deliversTo($country)))->values();
        // A carrier takes goods only up to its weight limit.
        $weight = (new OrderPricing($validated['items'], null, false, $currency))->weight();
        [$shippings, $tooHeavy] = [$shippings->filter(fn (ShopShippingMethod $method) => $method->carries($weight))->values(), $shippings];
        $shipping = $shippings->firstWhere('id', $validated['shipping_method_id'] ?? null) ?? $shippings->first();
        $payments = ShopPaymentMethod::offered()
            ->filter(fn (ShopPaymentMethod $method) => $method->availableIn($currency) && $shipping?->allowsPayment($method, $currency))->values();
        $pricing = new OrderPricing($validated['items'], $coupon, false, $currency, CountryVat::forDelivery($country, $shipping));
        // The gateway takes no very small amounts.
        $sum = $pricing->totals($shipping, null)['final_amount'];
        $payments = $payments->filter(fn (ShopPaymentMethod $method) => $method->takes($sum, $currency))->values();
        $payment = $payments->firstWhere('id', $validated['payment_method_id'] ?? null) ?? $payments->first();
        $totals = $pricing->totals($shipping, $payment);

        return $this->respond([
            // Without published terms nothing can be ordered - the page says so before the form is filled in.
            'orders_open' => OrderDocuments::arePublished(),
            'currency' => $currency,
            'lines' => array_map(fn (array $line) => [
                'product_id'            => $line['product_id'],
                'product_variant_id'    => $line['product_variant_id'],
                'product_name'          => $line['product']?->textIn('name', ShopLanguage::of($request)),
                'variant_name'          => $line['variant']?->textIn('variant_name', ShopLanguage::of($request)),
                'quantity'              => $line['quantity'],
                'unit_price'            => $line['unit_price'],
                'price_without_vat'     => $line['price_without_vat'],
                'vat_rate'              => $line['vat_rate'],
                'total'                 => $line['total'],
                'available'             => $line['available'],
                'problem'               => $line['problem'],
            ], $pricing->lines),
            'coupon' => $coupon || $couponProblem ? [
                'code'             => $coupon->code ?? $validated['coupon_code'],
                'problem'          => $couponProblem ?? $pricing->couponProblem,
                'min_order_amount' => $coupon ? (float) $coupon->minimumIn($currency) : null,
            ] : null,
            'shipping_methods' => $shippings->map(fn (ShopShippingMethod $method) => [
                'id'        => $method->id,
                'price'     => $method->priceFor($pricing->discountedGoods(), $currency),
                // What is missing to the free shipping (null = the method is never free, or it already is).
                'missing_to_free' => $method->priceFor($pricing->discountedGoods(), $currency) > 0 && (float) $method->amountIn('free_shipping_threshold', $currency) > 0
                    ? round((float) $method->amountIn('free_shipping_threshold', $currency) - $pricing->discountedGoods(), 2) : null,
            ])->all(),
            // Something delivers there, but nothing carries so much.
            'too_heavy' => $shippings->isEmpty() && $tooHeavy->isNotEmpty(),
            'payment_methods' => $payments->map(fn (ShopPaymentMethod $method) => ['id' => $method->id, 'fee' => $method->feeWith($shipping, $currency)])->all(),
            'shipping_method_id' => $shipping?->id,
            'payment_method_id' => $payment?->id,
            // Stores to pick the goods up in and whether the goods are there ([] = nothing to choose).
            'pickup_stores' => $shippings->contains('shipping_type', ShopShippingMethod::STORE_PICKUP) ? PickupStores::forCart($pricing->lines) : [],
            'totals' => $totals,
            // Empty for a seller who is no VAT payer.
            'vat' => (ShopSiteSetting::first()->is_vat_payer ?? true) ? $pricing->vat($totals) : [],
        ]);
    }

    /**
     * @description Coupon of a quote by its code; unknown codes are counted per IP.
     * @param Request $request The request.
     * @param string $code Code typed by the buyer ('' = none).
     * @return array{0: ?ShopCoupon, 1: ?string} The coupon, or why there is none.
     */
    private function quotedCoupon(Request $request, string $code): array
    {
        if ($code === '') {
            return [null, null];
        }
        $key = 'shop-coupon-guess:' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, self::COUPON_GUESSES)) {
            return [null, 'too_many'];
        }
        $coupon = ShopFeatures::on(ShopFeatures::COUPONS) ? ShopCoupon::where('code', $code)->first() : null;
        if (!$coupon || !$coupon->is_active) {
            RateLimiter::hit($key);

            return [null, ShopCoupon::INVALID];
        }

        return [$coupon, null];
    }

    /**
     * @description Rule: the method exists, is active and is not in the trash.
     * @param string $table Table of the methods.
     * @return \Illuminate\Validation\Rules\Exists
     */
    private static function offered(string $table): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists($table, 'id')->where('is_active', true)->whereNull('deleted_at');
    }

    /**
     * @description Language of the order: a language of the e-shop (TranslationController
     *   languages, module shop), otherwise Czech (the built-in language).
     * @param string|null $lang Language sent by the storefront.
     * @return string Lower-case language code.
     */
    private function orderLanguage(?string $lang): string
    {
        $lang = strtolower(trim((string) $lang));

        return in_array($lang, TranslationController::languageCodes('shop'), true) ? $lang : 'cz';
    }

    /**
     * @description Finds the customer by e-mail or creates it. An existing customer's master
     *   data are not overwritten (only empty fields are filled in) and a trashed customer is
     *   not restored - the order carries its own contact snapshot (finding #23). A parallel
     *   insert of the same e-mail is answered by re-reading the row.
     * @param array $validated Validated checkout data.
     * @return ShopCustomer
     * @throws \Exception When the customer can neither be found nor created.
     */
    private function resolveCustomer(array $validated): ShopCustomer
    {
        $email = trim(strtolower($validated['email']));
        $data = [
            'first_name'  => $validated['first_name'],
            'last_name'   => $validated['last_name'],
            'phone'       => $validated['phone'],
            'company'     => $validated['company'] ?? null,
            'ico'         => $validated['ico'] ?? null,
            'dic'         => $validated['dic'] ?? null,
            'address'     => $validated['address'],
            'city'        => $validated['city'],
            'postal_code' => $validated['postal_code'],
            'country'     => $validated['country'],
        ];

        $customer = ShopCustomer::ofEmail($email);

        if (!$customer) {
            try {
                return ShopCustomer::create($data + ['email' => $email, 'is_active' => true]);
            } catch (\Illuminate\Database\QueryException $e) {
                // Parallel checkout with the same e-mail inserted it first - use that row.
                $customer = ShopCustomer::ofEmail($email);
                if (!$customer) {
                    // Without the e-mail and the text of the query - the technical log holds no personal data.
                    throw new \RuntimeException('The customer could not be created (SQLSTATE ' . $e->getCode() . ').');
                }
            }
        }

        if (!$customer->trashed()) {
            $missing = array_filter($data, fn ($value, $field) => $value !== null && $value !== ''
                && ($customer->{$field} === null || $customer->{$field} === ''), ARRAY_FILTER_USE_BOTH);
            if ($missing) {
                $customer->update($missing);
            }
        }

        return $customer;
    }

    /**
     * @description Simulates a payment gateway response (90 % success) - dev / test
     *   systems only, see config `shop.payment_simulation` (off by default, never in
     *   production). Needs the `payment_token` create-order gave the buyer (VT-16): an unknown
     *   order and a wrong token answer the same 404, so order ids cannot be probed.
     * @param Request $request {order_id, payment_token}.
     * @return JsonResponse 200 paid | 402 declined | 404 disabled / unknown / wrong token | 409 not payable | 422 | 500.
     */
    public function simulatePayment(Request $request): JsonResponse
    {
        if (!config('shop.payment_simulation')) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $validated = $request->validate([
            'order_id'      => 'required|integer',
            'payment_token' => 'required|string|size:64',
        ]);

        $order = ShopOrder::find($validated['order_id']);
        if (!$order || !hash_equals($order->paymentSimulationToken(), $validated['payment_token'])) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        try {
            if ($order->payment_status !== 'pending' || $order->status !== 'pending') {
                return response()->json(['message' => 'This order is not waiting for payment.'], 409);
            }

            if (!Lottery::odds(9, 10)->choose()) {
                return response()->json(['message' => 'Payment was declined (simulation).'], 402);
            }

            $order->update([
                'payment_status' => 'paid',
                'status' => 'confirmed',
                'paid_at' => now()
            ]);

            $this->logAction($request, ShopLog::class, 'payment', 'ShopOrder (Checkout)', "Payment simulated: {$order->order_number}", $order->id, 'ShopOrder');

            return $this->respond(new PlacedOrderResource($order), 200, [], 'Payment was successfully processed.');
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopOrder (Checkout)', "Error during payment simulation: " . $e->getMessage());
            return response()->json(['message' => 'Error during payment simulation'], 500);
        }
    }
}
