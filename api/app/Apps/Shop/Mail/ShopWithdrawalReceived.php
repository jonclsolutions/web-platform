<?php

/**
 * @file ShopWithdrawalReceived.php
 * @path app/Apps/Shop/Mail/ShopWithdrawalReceived.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Confirmation of a withdrawal from the contract for the consumer: that it was
 *   received, a copy of what was sent and the date and time of sending (Directive 2011/83/EU
 *   Art. 11a(4), § 1830a(5) of the Czech Civil Code). Queued by ShopWithdrawalController right
 *   after the form is sent.
 * @dependencies ShopWithdrawal, ShopOrderEmailTemplate (texts, edited with the e-mails of an
 *   order), CompanyContactInfo, view shop::emails.withdrawal-received.
 */

namespace App\Apps\Shop\Mail;

use App\Apps\Shop\Models\ShopWithdrawal;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use App\Support\Mail\CompanyContactInfo;
use App\Support\Time\AppTime;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * @description E-mail in the language of the storefront the withdrawal was sent from.
 */
class ShopWithdrawalReceived extends Mailable
{
    use Queueable, SerializesModels;

    /** @var array<string, mixed>|null Memoized texts - envelope and content need them. */
    private ?array $resolvedTemplate = null;

    /**
     * @param ShopWithdrawal $withdrawal The received withdrawal.
     */
    public function __construct(
        public ShopWithdrawal $withdrawal
    ) {}

    /**
     * @description Subject of the language. The number typed by the visitor is only in the body.
     * @return Envelope
     */
    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->template()['labels']['withdrawal_subject']);
    }

    /**
     * @description The view with the texts and the copy of the withdrawal.
     * @return Content
     */
    public function content(): Content
    {
        return new Content(
            view: 'shop::emails.withdrawal-received',
            with: array_merge(CompanyContactInfo::get(), [
                'tpl'        => $this->template(),
                'withdrawal' => $this->withdrawal,
                'sentAt'     => AppTime::display($this->withdrawal->created_at, 'd.m.Y H:i:s T'),
            ]),
        );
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
        return $this->resolvedTemplate ??= ShopOrderEmailTemplate::forLang($this->withdrawal->lang);
    }
}
