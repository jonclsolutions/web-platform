<?php

/**
 * @file app/Apps/Shop/Http/Resources/PlacedOrderResource.php
 * @path Answer of the checkout: the order as the buyer has just sent it. Never the record of the customer the order was linked to - it is found by the e-mail anybody can type, so it would show the data of somebody else.
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description ShopOrder
 */

namespace App\Apps\Shop\Http\Resources;

use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Support\BillingAddress;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Apps\Shop\Models\ShopOrder
 */
class PlacedOrderResource extends JsonResource
{
    /**
     * @param Request $request Request.
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $amounts = [];
        foreach (['total_amount', 'shipping_amount', 'payment_fee', 'rounding_amount', 'tax_amount', 'discount_amount', 'final_amount'] as $field) {
            $amounts[$field] = (float) $this->{$field};
        }

        return $this->resource->only(['id', 'order_number', 'status', 'payment_status', 'currency', 'shipping_address', 'shipping_city', 'shipping_postal_code', 'shipping_country',
            ...BillingAddress::FIELDS, 'pickup_point', 'customer_note', 'terms_version']) + $amounts + [
            // The contact written into the order - what the buyer typed.
            'contact'           => $this->contact(),
            'terms_accepted_at' => AppTime::api($this->terms_accepted_at),
            'vat'               => $this->vatByRate(),
            'without_vat'       => (bool) $this->without_vat,
            'items'             => $this->items->map(fn (ShopOrderItem $item) => $item->only(['product_id', 'product_variant_id', 'product_name', 'variant_name', 'quantity'])
                + ['unit_price' => (float) $item->unit_price, 'total_price' => (float) $item->total_price, 'vat_rate' => (float) $item->vat_rate])->all(),
        ];
    }
}
