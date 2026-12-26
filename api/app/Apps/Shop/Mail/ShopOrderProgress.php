<?php

/**
 * @file ShopOrderProgress.php
 * @path app/Apps/Shop/Mail/ShopOrderProgress.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail about the course of an order in its language: payment received, sent (with the tracking), ready to be picked
 *   up in the store, canceled by the shop (with the reason), money returned.
 * @dependencies ShopOrderEmailTemplate (texts, amounts), CompanyContactInfo (footer), view shop::emails.order-progress
 */

namespace App\Apps\Shop\Mail;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopShipment;
use App\Apps\Shop\Models\ShopShipmentItem;
use App\Apps\Shop\Services\InvoiceDelivery;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use App\Support\Mail\CompanyContactInfo;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ShopOrderProgress extends Mailable
{
    use Queueable, SerializesModels;

    /** @var array|null Memoized result of ShopOrderEmailTemplate::forLang(). */
    private ?array $resolvedTemplate = null;

    /**
     * @param ShopOrder $order The order after the step.
     * @param string $kind Prefix of the texts: paid, shipped, shipped_part, ready, cancellation, refunded.
     * @param float|null $refund Returned amount (refunded), null = the whole order.
     * @param ShopShipment|null $parcel Parcel of an order sent in more parts, null = the whole order.
     * @param array<int, int> $invoices Ids of the documents that go with it.
     */
    public function __construct(
        public ShopOrder $order,
        public string $kind,
        public ?float $refund = null,
        public ?ShopShipment $parcel = null,
        public array $invoices = []
    ) {}

    /**
     * @description Subject of the language + the order number.
     * @return Envelope
     */
    public function envelope(): Envelope
    {
        return new Envelope(subject: trim($this->template()['labels'][$this->kind . '_subject'] . ' ' . $this->order->order_number));
    }

    /**
     * @description The view with the texts and the rows that belong to the kind.
     * @return Content
     */
    public function content(): Content
    {
        $order = $this->order->loadMissing(['shippingMethod', 'paymentMethod']);
        $labels = $this->template()['labels'];
        $total = ShopOrderEmailTemplate::money($order->final_amount, $order->lang, $order->currency);
        $address = trim("{$order->shipping_address}, {$order->shipping_postal_code} {$order->shipping_city}", ', ');

        $number = $this->parcel ? $this->parcel->tracking_number : $order->tracking_number;
        $goods = $this->parcel?->items()->with('orderItem')->get()->map(fn (ShopShipmentItem $line) => "{$line->quantity} × " . implode(' – ', array_filter([$line->orderItem->buyerName(), $line->orderItem->buyerVariant()])))->implode("\n");

        $rows = match ($this->kind) {
            'shipped', 'shipped_part' => [
                $labels['label_shipping']     => $order->shippingMethod?->textIn('name', $order->lang),
                $labels['label_parcel_goods'] => $goods,
                $labels['label_tracking']     => $number,
                $labels[$order->pickup_point ? 'label_pickup_point' : 'label_delivery'] => $order->pickup_point ?: $address,
            ],
            'ready'        => [$labels['label_shipping'] => $order->shippingMethod?->textIn('name', $order->lang), $labels['label_pickup_point'] => $order->pickupText(), $labels['label_payment'] => $order->paymentMethod?->textIn('name', $order->lang), $labels['label_total'] => $total],
            'cancellation' => [$labels['label_reason'] => $order->cancel_reason],
            'refunded'     => [$labels['label_refund'] => $this->refund === null ? $total : ShopOrderEmailTemplate::money($this->refund, $order->lang, $order->currency)],
            default        => [$labels['label_payment'] => $order->paymentMethod?->textIn('name', $order->lang), $labels['label_total'] => $total],
        };

        return new Content(
            view: 'shop::emails.order-progress',
            with: array_merge(CompanyContactInfo::get(), [
                'tpl'         => $this->template(),
                'kind'        => $this->kind,
                'contact'     => $order->contact(),
                'rows'        => array_filter([$labels['label_order_number'] => $order->order_number] + $rows),
                'orderUrl'    => $order->publicUrl(),
                'trackingUrl' => in_array($this->kind, ['shipped', 'shipped_part'], true) ? $order->shippingMethod?->trackingLink($number) : null,
            ]),
        );
    }

    /**
     * @description The documents of the order as PDF.
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return InvoiceDelivery::attachments($this->invoices);
    }

    /**
     * @description Template texts of the order's language (computed once).
     * @return array
     */
    private function template(): array
    {
        return $this->resolvedTemplate ??= ShopOrderEmailTemplate::forOrder($this->order);
    }
}
