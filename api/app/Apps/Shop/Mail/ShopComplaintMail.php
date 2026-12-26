<?php

/**
 * @file ShopComplaintMail.php
 * @path app/Apps/Shop/Mail/ShopComplaintMail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Confirmation of the receipt / of the settlement of a complaint for the customer - what the law asks for: the day, the
 *   description, the requested settlement and the contact; the day and the way of the settlement, the duration of a repair, the reasons of a
 *   rejection.
 * @dependencies ShopComplaint, ShopOrderEmailTemplate, CompanyContactInfo, view shop::emails.complaint
 */

namespace App\Apps\Shop\Mail;

use App\Apps\Shop\Models\ShopComplaint;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use App\Support\Mail\CompanyContactInfo;
use App\Support\Time\AppTime;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * @description E-mail in the language of the order.
 */
class ShopComplaintMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @var array<string, mixed>|null Memoized texts - envelope and content need them. */
    private ?array $resolvedTemplate = null;

    /**
     * @param ShopComplaint $complaint The complaint.
     * @param bool $resolved True = its settlement, false = its receipt.
     */
    public function __construct(
        public ShopComplaint $complaint,
        public bool $resolved
    ) {}

    /** @description Subject with the number of the complaint. */
    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->heading());
    }

    /** @description The view with the texts and the rows of the confirmation. */
    public function content(): Content
    {
        return new Content(
            view: 'shop::emails.complaint',
            with: array_merge(CompanyContactInfo::get(), [
                'tpl'     => $this->template(),
                'heading' => $this->heading(),
                'intro'   => $this->template()['labels'][$this->resolved ? 'complaint_resolved_intro' : 'complaint_received_intro'],
                'rows'    => $this->rows(),
            ]),
        );
    }

    /**
     * @description Label => value of the confirmation; empty values are left out.
     * @return array<string, string>
     */
    private function rows(): array
    {
        [$c, $l] = [$this->complaint, $this->template()['labels']];
        $rows = [
            $l['label_complaint_number']   => $c->number,
            $l['label_order_number']       => $c->order_number,
            $l['label_product']            => $this->goods() . ($c->quantity > 1 ? " ({$c->quantity}×)" : ''),
            $l['label_withdrawal_name']    => $c->name,
            $l['label_contact']            => implode(', ', array_filter([$c->email, $c->phone])),
            $l['label_complaint_received'] => $c->received_on->format('d.m.Y'),
            $l['label_complaint_description'] => $c->description,
            $l['label_complaint_demand']   => $l["complaint_{$c->demand}"],
        ];
        $rows += $this->resolved ? [
            $l['label_complaint_resolved']    => AppTime::display($c->resolved_at, 'd.m.Y'),
            $l['label_complaint_resolution']  => $l["complaint_{$c->resolution}"],
            $l['label_complaint_repair_days'] => (string) $c->repair_days,
            $l[$c->resolution === ShopComplaint::REJECTED ? 'label_complaint_reason' : 'label_complaint_statement'] => $c->statement,
        ] : [$l['label_complaint_due'] => $c->due_on->format('d.m.Y')];

        return array_filter($rows, fn ($value) => $value !== null && $value !== '');
    }

    /** @description Name of the goods in the language of the order, else as the shop wrote it. */
    private function goods(): string
    {
        $c = $this->complaint;
        $item = $c->product_id === null ? null : $c->order?->items->first(fn (ShopOrderItem $item) => (int) $item->product_id === (int) $c->product_id && (int) $item->product_variant_id === (int) $c->variant_id);

        return $item?->buyer_product_name || $item?->buyer_variant_name
            ? $item->buyerName() . ($item->buyerVariant() ? " – {$item->buyerVariant()}" : '')
            : $c->product_name;
    }

    /** @description Heading with the number. */
    private function heading(): string
    {
        return $this->template()['labels'][$this->resolved ? 'complaint_resolved_subject' : 'complaint_received_subject'] . ' ' . $this->complaint->number;
    }

    /** @return array<int, mixed> No attachments. */
    public function attachments(): array
    {
        return [];
    }

    /**
     * @description Texts of the language (computed once).
     * @return array<string, mixed>
     */
    private function template(): array
    {
        return $this->resolvedTemplate ??= ShopOrderEmailTemplate::forLang($this->complaint->lang);
    }
}
