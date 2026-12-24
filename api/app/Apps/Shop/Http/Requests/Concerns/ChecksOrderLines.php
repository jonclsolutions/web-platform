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

use App\Apps\Shop\Models\ShopProductVariant;
use Illuminate\Validation\Validator;

/**
 * @description Used by the form requests of the orders.
 */
trait ChecksOrderLines
{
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
}
