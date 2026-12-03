<?php
/**
 * @file ShopOrderResource.php
 * @path app/Apps/Shop/Http/Resources/ShopOrderResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Resource transformation for complete sales orders.
 * @note The author of the record for the admin (issue #82): WithAuthorship.
 */

namespace App\Apps\Shop\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

/**
 * @description Aggregates order data, including customer, payment, shipping, and item details.
 */
class ShopOrderResource extends JsonResource
{
    use WithAuthorship;

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                   => $this->id,
            'order_number'         => $this->order_number,
            'customer_id'          => $this->customer_id,
            'customer'             => new ShopCustomerResource($this->whenLoaded('customer')),
            'contact'              => $this->contact(),
            'status'               => $this->status,
            'status_label'         => $this->getStatusLabel(),
            'payment_status'       => $this->payment_status,
            'payment_status_label' => $this->getPaymentStatusLabel(),
            'total_amount'         => (float) $this->total_amount,
            'shipping_amount'      => (float) $this->shipping_amount,
            'tax_amount'           => (float) $this->tax_amount,
            'discount_amount'      => (float) $this->discount_amount,
            'final_amount'         => (float) $this->final_amount,
            'coupon_id'            => $this->coupon_id,
            'coupon'               => new ShopCouponResource($this->whenLoaded('coupon')),
            'payment_method_id'    => $this->payment_method_id,
            'payment_method'       => new ShopPaymentMethodResource($this->whenLoaded('paymentMethod')),
            'shipping_method_id'   => $this->shipping_method_id,
            'shipping_method'      => new ShopShippingMethodResource($this->whenLoaded('shippingMethod')),
            'shipping_address'     => $this->shipping_address,
            'shipping_city'        => $this->shipping_city,
            'shipping_postal_code' => $this->shipping_postal_code,
            'shipping_country'     => $this->shipping_country,
            'notes'                => $this->notes,
            // Consent with the terms and conditions (U-04): time and the accepted wording.
            'terms_accepted_at'    => $this->terms_accepted_at?->toIso8601String(),
            'terms_version'        => $this->terms_version,
            'terms_hash'           => $this->terms_hash,
            // Payment reminder of an unpaid bank transfer (B-04, UnpaidOrders).
            'payment_reminder_sent_at' => $this->payment_reminder_sent_at?->toIso8601String(),
            'items'                => ShopOrderItemResource::collection($this->whenLoaded('items')),
            'items_count'          => $this->whenLoaded('items', fn() => $this->items->count()),
            'paid_at'              => $this->paid_at?->toIso8601String(),
            'shipped_at'           => $this->shipped_at?->toIso8601String(),
            'delivered_at'         => $this->delivered_at?->toIso8601String(),
            'created_at'           => $this->created_at->toIso8601String(),
            'updated_at'           => $this->updated_at->toIso8601String(),
            'deleted_at'           => $this->deleted_at?->toIso8601String(),
        ] + $this->authorshipFields($request);
    }
}