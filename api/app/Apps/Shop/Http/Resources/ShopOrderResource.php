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

use App\Apps\Shop\Models\ShopShipment;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Models\ShopWithdrawal;
use App\Apps\Shop\Services\OrderSources;
use App\Apps\Shop\Support\BillingAddress;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Apps\Shop\Services\Invoicing;
use App\Apps\Shop\Services\OrderProgress;
use App\Http\Resources\Concerns\WithAuthorship;
use App\Models\User;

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
            'pays_on_handover'     => $this->whenLoaded('paymentMethod', fn () => $this->resource->isPaidOnHandover()),
            'currency'             => $this->currency,
            'vat_country'          => $this->vat_country,
            'without_vat'          => (bool) $this->without_vat,
            'total_amount'         => (float) $this->total_amount,
            'shipping_amount'      => (float) $this->shipping_amount,
            'payment_fee'          => (float) $this->payment_fee,
            'rounding_amount'      => (float) $this->rounding_amount,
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
            // Money received and returned; what a change of a paid order left to settle (positive = the buyer pays, negative = the shop returns).
            'paid_amount'          => $this->paid_amount === null ? null : (float) $this->paid_amount,
            'refunded_amount'      => (float) $this->refunded_amount,
            'amount_due'           => (float) $this->amount_due,
            // Money returned while the price stayed: it covers a price lowered later.
            'refund_beyond_price'  => $this->refundsBeyondPrice(),
            'money_settled_at'     => AppTime::api($this->money_settled_at),
            'coupon_id'            => $this->coupon_id,
            'coupon'               => new ShopCouponResource($this->whenLoaded('coupon')),
            'payment_method_id'    => $this->payment_method_id,
            'payment_method'       => new ShopPaymentMethodResource($this->whenLoaded('paymentMethod')),
            'shipping_method_id'   => $this->shipping_method_id,
            // Language of the e-mails to the customer.
            'lang'                 => $this->lang ?? 'cz',
            'shipping_method'      => new ShopShippingMethodResource($this->whenLoaded('shippingMethod')),
            'shipping_address'     => $this->shipping_address,
            'shipping_city'        => $this->shipping_city,
            'shipping_postal_code' => $this->shipping_postal_code,
            'shipping_country'     => $this->shipping_country,
            // Address of the document when it is not the delivery one.
            ...$this->resource->only(BillingAddress::FIELDS),
            'pickup_point'         => $this->pickup_point,
            'pickup_warehouse_id'  => $this->pickup_warehouse_id,
            'tracking_number'      => $this->tracking_number,
            'tracking_url'         => $this->whenLoaded('shippingMethod', fn () => $this->shippingMethod?->trackingLink($this->tracking_number)),
            // Parcels of an order sent in more parts (detail only) and whether the rest still waits.
            'partly_sent'          => $this->when($this->shipments_exists !== null || $this->relationLoaded('shipments'), fn () => $this->isPartlySent()),
            'shipments'            => $this->whenLoaded('shipments', fn () => $this->shipments->map(fn (ShopShipment $shipment) => [
                'id'              => $shipment->id,
                'tracking_number' => $shipment->tracking_number,
                'tracking_url'    => $this->shippingMethod?->trackingLink($shipment->tracking_number),
                'sent_at'         => AppTime::api($shipment->created_at),
                // Only for the administration.
                ...($request->user() instanceof User ? ['warehouse' => ShopWarehouse::named($shipment->warehouse_id)] : []),
                'items'           => $shipment->items->map->only(['order_item_id', 'quantity'])->all(),
            ])->all()),
            'customer_note'        => $this->customer_note,
            'cancel_reason'        => $this->cancel_reason,
            'canceled_by_buyer_at' => AppTime::api($this->canceled_by_buyer_at),
            // Only for the administration - the checkout answers the buyer with this resource as well.
            $this->mergeWhen($request->user() instanceof User, fn () => [
                'notes'              => $this->notes,
                // What waits in which warehouse (detail only, [] = the e-shop has one).
                'sources'            => $this->when($this->relationLoaded('items') && $this->relationLoaded('shipments'), fn () => OrderSources::overview($this->resource)),
                'steps'              => $this->when($this->relationLoaded('shippingMethod'), fn () => OrderProgress::possible($this->resource)),
                'store_pickup'       => $this->when($this->relationLoaded('shippingMethod'), fn () => OrderProgress::isStorePickup($this->resource)),
                'paid_at_handover'   => $this->when($this->relationLoaded('paymentMethod'), fn () => OrderProgress::isPaidAtHandover($this->resource)),
                'must_be_kept'       => $this->mustBeKept(),
                // Issued documents and what issuing by hand would add (only in the detail).
                'invoices'           => $this->whenLoaded('invoices', fn () => ShopInvoiceResource::collection($this->invoices)),
                'invoice_missing'    => $this->when($this->relationLoaded('invoices') && $this->relationLoaded('items') && !$this->anonymized_at, fn () => Invoicing::missingFor($this->resource)),
                // Online payments of the order (only in its detail), newest first.
                'payments'           => $this->whenLoaded('payments', fn () => ShopPaymentResource::collection($this->payments->reverse()->values())),
            ]),
            // Consent with the terms and conditions (U-04): time and the accepted wording.
            'terms_accepted_at'    => AppTime::api($this->terms_accepted_at),
            'terms_version'        => $this->terms_version,
            'terms_hash'           => $this->terms_hash,
            // Payment reminder of an unpaid bank transfer (B-04, UnpaidOrders).
            'payment_reminder_sent_at' => AppTime::api($this->payment_reminder_sent_at),
            // When the buyer withdrew from the contract online (null = not, only in the detail).
            'complaints'           => $this->whenLoaded('complaints', fn () => $this->complaints->map->only(['id', 'number', 'status'])),
            'withdrawal_at'        => $this->whenLoaded('withdrawals', fn () => AppTime::api($this->withdrawals->first()?->created_at)),
            'withdrawal_open'      => $this->whenLoaded('withdrawals', fn () => $this->withdrawals->contains('status', ShopWithdrawal::STATUS_NEW)),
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
