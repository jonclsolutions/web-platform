<?php

/**
 * @file ShopCartReminderConfirmMail.php
 * @path app/Apps/Shop/Mail/ShopCartReminderConfirmMail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail that asks the owner of the mailbox to confirm the wish of a reminder. It offers nothing: no goods, no link to the shop but the confirmation.
 * @dependencies view shop::emails.cart-reminder-confirm, PublicUrl
 */

namespace App\Apps\Shop\Mail;

use App\Apps\Shop\Support\ShopLanguage;
use App\Support\Mail\CompanyContactInfo;
use App\Support\Seo\PublicUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ShopCartReminderConfirmMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @var array<string, array<string, string>> Texts; other languages get the English ones. */
    private const TEXTS = [
        'cz' => [
            'subject' => 'Potvrďte připomínku nákupu: %s', 'heading' => 'Chcete připomenout nákup?',
            'intro' => 'Někdo u nás v pokladně zadal tuto adresu a požádal o e-mail s připomínkou, kdyby nákup nedokončil. Pokud jste to vy, potvrďte to.',
            'button' => 'Ano, připomeňte mi ho', 'ignore' => 'Pokud jste to nebyli vy, nemusíte nic dělat. Žádnou připomínku nepošleme a adresu do tří dnů smažeme.',
        ],
        'en' => [
            'subject' => 'Confirm the purchase reminder: %s', 'heading' => 'Shall we remind you of the purchase?',
            'intro' => 'Somebody entered this address in our checkout and asked for an e-mail with a reminder in case the purchase is not finished. If it was you, please confirm it.',
            'button' => 'Yes, remind me', 'ignore' => 'If it was not you, you do not have to do anything. We will send no reminder and delete the address within three days.',
        ],
    ];

    /**
     * @param string $token Secret of the link.
     * @param string $language Language of the customer.
     */
    public function __construct(public string $token, public string $language) {}

    /** @description Texts of the language. @return array<string, string> */
    private function texts(): array
    {
        return self::TEXTS[$this->language === ShopLanguage::PRIMARY ? 'cz' : 'en'];
    }

    /** @description What it is about and the name of the shop. @return Envelope */
    public function envelope(): Envelope
    {
        return new Envelope(subject: sprintf($this->texts()['subject'], CompanyContactInfo::get()['companyName']));
    }

    /**
     * @description The question and the link. The secret is behind the # - it is never sent to a server by opening the link.
     * @return Content
     */
    public function content(): Content
    {
        return new Content(view: 'shop::emails.cart-reminder-confirm', with: array_merge(CompanyContactInfo::get(), [
            'texts' => $this->texts(), 'htmlLang' => $this->language === ShopLanguage::PRIMARY ? 'cs' : 'en', 'url' => PublicUrl::to('/shop/cart', $this->language) . "#confirm={$this->token}",
        ]));
    }
}
