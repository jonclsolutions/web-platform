<?php

/**
 * @file ShopInvoiceMail.php
 * @path app/Apps/Shop/Mail/ShopInvoiceMail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail with the documents of an order (invoice, received payment, correction) when they do not go with another e-mail about it.
 * @dependencies ShopOrderEmailTemplate (texts), InvoiceDelivery (attachments), CompanyContactInfo (footer), view shop::emails.order-progress
 */

namespace App\Apps\Shop\Mail;

use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Services\InvoiceDelivery;
use App\Apps\Shop\Support\InvoiceTexts;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use App\Support\Mail\CompanyContactInfo;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ShopInvoiceMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param ShopOrder $order The order.
     * @param array<int, int> $invoices Ids of the documents.
     */
    public function __construct(public ShopOrder $order, public array $invoices) {}

    /**
     * @description Subject of the language + the order number.
     * @return Envelope
     */
    public function envelope(): Envelope
    {
        return new Envelope(subject: trim(ShopOrderEmailTemplate::forOrder($this->order)['labels']['invoice_subject'] . ' ' . $this->order->order_number));
    }

    /**
     * @description The intro, the order and the names of the documents.
     * @return Content
     */
    public function content(): Content
    {
        $template = ShopOrderEmailTemplate::forOrder($this->order);
        $rows = [$template['labels']['label_order_number'] => $this->order->order_number];
        foreach (ShopInvoice::whereKey($this->invoices)->orderBy('id')->get()->groupBy(fn (ShopInvoice $invoice) => InvoiceTexts::title($invoice->kind, $invoice->data['without_vat'], $invoice->data['lang'])) as $title => $documents) {
            $rows[$title] = $documents->pluck('number')->implode(', ');
        }

        return new Content(view: 'shop::emails.order-progress', with: array_merge(CompanyContactInfo::get(), [
            'tpl' => $template, 'kind' => 'invoice', 'contact' => $this->order->contact(), 'rows' => $rows, 'orderUrl' => $this->order->publicUrl(), 'trackingUrl' => null,
        ]));
    }

    /**
     * @description The documents as PDF.
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return InvoiceDelivery::attachments($this->invoices);
    }
}
