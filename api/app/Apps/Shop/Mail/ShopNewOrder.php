<?php

/**
 * @file ShopNewOrder.php
 * @path app/Apps/Shop/Mail/ShopNewOrder.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail to the shop about a new order of the e-shop - only when the administrator filled the address in (opt-in). It has no
 *   personal data of the buyer: the number, the amount and the link to the order, which needs the account of the administration.
 * @dependencies emails/new-order.blade.php
 */

namespace App\Apps\Shop\Mail;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use App\Support\Mail\CompanyContactInfo;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ShopNewOrder extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param ShopOrder $order The order.
     * @param bool $canceled The buyer has canceled it (false = it is a new one).
     * @param bool $expired The system has canceled it, nobody paid in time.
     */
    public function __construct(public ShopOrder $order, public bool $canceled = false, public bool $expired = false) {}

    /** @var array<string, string> States of the payment, Czech and English like the rest of the e-mail. */
    private const PAYMENT_STATES = [
        'pending'  => 'čeká na platbu / awaiting payment',
        'unpaid'   => 'nezaplaceno / not paid',
        'failed'   => 'platba selhala / payment failed',
        'cod'      => 'platí při převzetí / paid on delivery',
        'paid'     => 'zaplaceno / paid',
        'refunded' => 'peníze vráceny / refunded',
    ];

    /** @description Subject and heading without the number of the order. */
    private function heading(): array
    {
        return match (true) {
            $this->expired  => ['Nezaplacená objednávka %s zrušena', 'Canceled, not paid in time'],
            $this->canceled => ['Zákazník zrušil objednávku %s', 'Canceled by the customer'],
            default         => ['Nová objednávka %s', 'New order'],
        };
    }

    /**
     * @description The number of the order in the subject.
     * @return Envelope
     */
    public function envelope(): Envelope
    {
        return new Envelope(subject: sprintf(implode(' / ', $this->heading()), $this->order->order_number));
    }

    /**
     * @description The amount, the payment, the shipping and the link; Czech with English below (nobody knows the language of a shared mailbox).
     * @return Content
     */
    public function content(): Content
    {
        $order = $this->order->loadMissing(['paymentMethod', 'shippingMethod', 'items']);

        return new Content(view: 'shop::emails.new-order', with: array_merge(CompanyContactInfo::get(), [
            'order' => $order,
            'heading' => str_replace(' %s', '', implode(' / ', $this->heading())),
            'paymentState' => self::PAYMENT_STATES[$order->payment_status] ?? $order->payment_status,
            'total' => ShopOrderEmailTemplate::money($order->final_amount, 'cz', $order->currency),
            'url'   => rtrim((string) config('app.frontend_url'), '/') . '/admin/shop/orders?record=' . $order->id,
        ]));
    }
}
