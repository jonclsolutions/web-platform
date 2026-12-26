<?php

/**
 * @file ChecksOrderLines.php
 * @path app/Apps/Shop/Http/Requests/Concerns/ChecksOrderLines.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shared check of the lines of an order entered or edited in the administration: a
 *   variant belongs to the product of its line and a product with variants is ordered as one of
 *   them (the same rule as the checkout). Otherwise the pieces would be taken out elsewhere than
 *   they are, or from the sum of the variants.
 * @note Only new lines: a stored line of a product that got variants later must stay editable.
 * @dependencies ShopProductVariant; StoreShopOrderRequest, UpdateShopOrderRequest.
 */

namespace App\Apps\Shop\Http\Requests\Concerns;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Support\Currencies;
use Illuminate\Validation\Validator;

/**
 * @description Used by the form requests of the orders.
 */
trait ChecksOrderLines
{
    /** @description Highest amount the columns of the order can hold. */
    private const MAX_AMOUNT = 99999999;
    /** @description Highest number of pieces of a line (the same as in the calculation of the price). */
    private const MAX_PIECES = 1000000;
    /** @description Rules of the price of a piece. */
    private const UNIT_PRICE = ['required', 'numeric', 'min:0', 'max:' . self::MAX_AMOUNT];

    /**
     * @description Adds the check after the basic rules passed.
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $this->checkMethods($validator);
            if (collect((array) $this->input('items', []))->sum(fn (array $item) => (float) $item['quantity'] * (float) $item['unit_price']) > self::MAX_AMOUNT) {
                $validator->errors()->add('items', 'The price of the order is too high.');
            }
            foreach ((array) $this->input('items', []) as $index => $item) {
                if (!empty($item['id'])) {
                    continue;
                }
                $variants = ShopProductVariant::where('product_id', $item['product_id']);
                if (!empty($item['product_variant_id'])) {
                    if (!$variants->whereKey($item['product_variant_id'])->exists()) {
                        $validator->errors()->add("items.{$index}.product_variant_id", 'The variant does not belong to the product.');
                    }
                } elseif ($variants->exists()) {
                    $validator->errors()->add("items.{$index}.product_variant_id", 'Choose a variant of the product.');
                }
            }
        }];
    }

    /**
     * @description The payment and the shipping must be ones the buyer could choose too: switched on, and possible together. The ones an
     *   existing order has stay - only a new choice is checked.
     * @param Validator $validator The validator after the basic rules.
     * @return void
     */
    private function checkMethods(Validator $validator): void
    {
        $order = ($id = $this->route('id') ?? $this->route('order')) ? ShopOrder::withTrashed()->find($id) : null;
        $payment = ShopPaymentMethod::withTrashed()->find($this->input('payment_method_id', $order?->payment_method_id));
        $shipping = ShopShippingMethod::withTrashed()->find($this->input('shipping_method_id', $order?->shipping_method_id));
        $newPayment = $payment && $payment->id !== (int) $order?->payment_method_id;
        $newShipping = $shipping && $shipping->id !== (int) $order?->shipping_method_id;
        if ($newPayment && ($payment->trashed() || !$payment->is_active)) {
            $validator->errors()->add('payment_method_id', 'The payment method is switched off.');
        }
        if ($newShipping && ($shipping->trashed() || !$shipping->is_active)) {
            $validator->errors()->add('shipping_method_id', 'The shipping method is switched off.');
        }
        if (($newPayment || $newShipping) && $payment && $shipping && !$shipping->allowsPayment($payment, $order->currency ?? $this->input('currency') ?? Currencies::BASE)) {
            $validator->errors()->add('payment_method_id', 'This payment is not possible with the chosen shipping.');
        }
    }
}
