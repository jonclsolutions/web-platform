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

use App\Support\Time\AppTime;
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
            'currency'             => $this->currency,
            'vat_country'          => $this->vat_country,
            'total_amount'         => (float) $this->total_amount,
            'shipping_amount'      => (float) $this->shipping_amount,
            'payment_fee'          => (float) $this->payment_fee,
            'tax_amount'           => (float) $this->tax_amount,
            // VAT by rate, shipping and fee included (only with the lines of the order).
            'vat'                  => $this->whenLoaded('items', fn () => $this->vatByRate()),
            'discount_amount'      => (float) $this->discount_amount,
            // Rule of the discount at the time of the sale (null = none / not stored).
            'discount_type'        => $this->discount_type,
            'discount_value'       => $this->discount_value === null ? null : (float) $this->discount_value,
            // Goods of the discount at the time of the sale (null = all).
            'discount_scope'       => $this->discount_scope,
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
            'pickup_point'         => $this->pickup_point,
            'notes'                => $this->notes,
            // Consent with the terms and conditions (U-04): time and the accepted wording.
            'terms_accepted_at'    => AppTime::api($this->terms_accepted_at),
            'terms_version'        => $this->terms_version,
            'terms_hash'           => $this->terms_hash,
            // Payment reminder of an unpaid bank transfer (B-04, UnpaidOrders).
            'payment_reminder_sent_at' => AppTime::api($this->payment_reminder_sent_at),
            // When the buyer withdrew from the contract online (null = not, only in the detail).
            'withdrawal_at'        => $this->whenLoaded('withdrawals', fn () => AppTime::api($this->withdrawals->first()?->created_at)),
            'items'                => ShopOrderItemResource::collection($this->whenLoaded('items')),
            'items_count'          => $this->whenLoaded('items', fn() => $this->items->count()),
            'paid_at'              => AppTime::api($this->paid_at),
            'shipped_at'           => AppTime::api($this->shipped_at),
            'delivered_at'         => AppTime::api($this->delivered_at),
            'created_at'           => AppTime::api($this->created_at),
            'updated_at'           => AppTime::api($this->updated_at),
            'deleted_at'           => AppTime::api($this->deleted_at),
        ] + $this->authorshipFields($request);
    }
}
