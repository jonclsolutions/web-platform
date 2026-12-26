<?php

/**
 * @file PublicOrderResource.php
 * @path app/Apps/Shop/Http/Resources/PublicOrderResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description JSON of an order for its buyer: only what the buyer knows or needs - never internal notes, stock or purchase data.
 * @dependencies ShopOrder, OrderProgress, UnpaidOrders::payBy(), ShopPaymentMethod::paymentDetails(), PaymentQr
 */

namespace App\Apps\Shop\Http\Resources;

use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopShipment;
use App\Apps\Shop\Models\ShopShipmentItem;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopPayment;
use App\Apps\Shop\Services\BuyerOrder;
use App\Apps\Shop\Services\OnlinePayments;
use App\Apps\Shop\Services\OrderProgress;
use App\Apps\Shop\Services\OrderStock;
use App\Apps\Shop\Services\PickupStores;
use App\Apps\Shop\Services\Reviews;
use App\Apps\Shop\Services\UnpaidOrders;
use App\Apps\Shop\Support\InvoiceTexts;
use App\Apps\Shop\Support\PaymentQr;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Apps\Shop\Models\ShopOrder
 */
class PublicOrderResource extends JsonResource
{
    /**
     * @param Request $request Request.
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $contact = $this->contact();
        $addresses = $this->resource->addresses();
        // Where to send the money - only while it is waited for.
        $toPay = $this->resource->amountToPay() > 0;
        $details = $toPay ? ($this->paymentMethod?->paymentDetails($this->resource) ?? []) : [];

        return [
            'order_number'    => $this->order_number,
            'created_at'      => AppTime::api($this->created_at),
            'status'          => $this->status,
            'payment_status'  => $this->payment_status,
            'pays_on_handover' => $this->resource->isPaidOnHandover(),
            'store_pickup'    => OrderProgress::isStorePickup($this->resource),
            'cancel_reason'   => $this->cancel_reason,
            'paid_at'         => AppTime::api($this->paid_at),
            'shipped_at'      => AppTime::api($this->shipped_at),
            'delivered_at'    => AppTime::api($this->delivered_at),
            'currency'        => $this->currency,
            'items'           => $this->items->map(fn (ShopOrderItem $item) => [
                'name'        => $item->buyerName(),
                'variant'     => $item->buyerVariant(),
                'quantity'    => (int) $item->quantity,
                'unit_price'  => (float) $item->unit_price,
                'total_price' => (float) $item->total_price,
            ])->all(),
            'total_amount'    => (float) $this->total_amount,
            'discount_amount' => (float) $this->discount_amount,
            'shipping_amount' => (float) $this->shipping_amount,
            'payment_fee'     => (float) $this->payment_fee,
            'rounding_amount' => (float) $this->rounding_amount,
            'final_amount'    => (float) $this->final_amount,
            // What a change of the paid order left to settle (positive = the buyer pays extra).
            'amount_due'      => (float) $this->amount_due,
            'amount_to_pay'   => $this->resource->amountToPay(),
            'vat'             => $this->vatByRate(),
            'without_vat'     => (bool) $this->without_vat,
            'shipping_method' => $this->shippingMethod?->textIn('name', $this->lang),
            'tracking_number' => $this->tracking_number,
            'tracking_url'    => $this->shippingMethod?->trackingLink($this->tracking_number),
            // Parcels of an order sent in more parts and whether the rest still waits.
            'partly_sent'     => $this->isPartlySent(),
            'parcels'         => $this->shipments()->with('items.orderItem')->get()->map(fn (ShopShipment $shipment) => [
                'sent_at'         => AppTime::api($shipment->created_at),
                'tracking_number' => $shipment->tracking_number,
                'tracking_url'    => $this->shippingMethod?->trackingLink($shipment->tracking_number),
                'items'           => $shipment->items->map(fn (ShopShipmentItem $line) => [
                    'name' => $line->orderItem->buyerName(), 'variant' => $line->orderItem->buyerVariant(), 'quantity' => $line->quantity,
                ])->all(),
            ])->all(),
            'payment_method'  => $this->paymentMethod?->textIn('name', $this->lang),
            // Bank transfer: account, IBAN, SWIFT, variable symbol (keys without "label_"), the day to pay by.
            'payment_details' => collect($details)->mapWithKeys(fn (string $value, string $key) => [substr($key, strlen('label_')) => $value])->all() ?: null,
            // Card: whether it can be paid now; the bank still confirms a finished payment.
            'can_pay_online'  => $online = OnlinePayments::canPay($this->resource),
            'pay_online_by'   => $online && $this->payment_status !== 'paid' ? AppTime::api(UnpaidOrders::payOnlineBy($this->resource)) : null,
            // What the buyer can do with the order himself: another payment [{id, name, fee, total}], cancel it.
            'payment_choices' => BuyerOrder::paymentChoices($this->resource),
            'can_cancel'      => BuyerOrder::canCancel($this->resource),
            'canceled_by_buyer_at' => AppTime::api($this->canceled_by_buyer_at),
            // Money of a canceled order that goes back (not a free order, not one the shop has closed).
            'refund_expected' => $this->status === 'canceled' && $this->payment_status === 'paid' && !$this->money_settled_at && (float) $this->final_amount > 0,
            'refund_on_cancel' => $this->payment_status === 'paid' && (float) $this->final_amount > 0,
            'payment_processing' => $toPay && $this->payments()->where('status', ShopPayment::PROCESSING)->exists(),
            // The same payment as a code for the application of the bank.
            'payment_qr'      => $details && ($png = PaymentQr::png($this->resource)) ? 'data:image/png;base64,' . base64_encode($png) : null,
            'pay_by'          => $details && $this->payment_status !== 'paid' && ($day = UnpaidOrders::payBy($this->resource)) ? AppTime::api($day) : null,
            'name'            => $contact['full_name'],
            'company'         => $contact['company'],
            // {address, city, postal_code, country}: where the goods go (null = picked up in the shop), and the address of the document when it is another one.
            // Issued documents; the PDF is at orders/{number}/invoices/{id}.
            'invoices'        => $this->invoices->map(fn (ShopInvoice $invoice) => [
                'id' => $invoice->id, 'number' => $invoice->number, 'title' => InvoiceTexts::title($invoice->kind, $invoice->data['without_vat'], $this->lang), 'issued_on' => $invoice->issued_on->toDateString(),
            ])->all(),
            'delivery'        => $addresses['delivery'],
            'billing'         => $addresses['billing'],
            'pickup_point'    => $this->pickup_point,
            // Store of the shop as it is now: opening hours and phone.
            'pickup_store'    => $this->pickupWarehouse ? PickupStores::card($this->pickupWarehouse) : null,
            'customer_note'   => $this->customer_note,
            // Goods the buyer can review now, with what he has written; [] = not yet, or the e-shop has no reviews.
            'reviews'         => Reviews::ofOrder($this->resource),
            'withdrawal_at'   => AppTime::api($this->withdrawals->first()?->created_at),
        ];
    }
}
