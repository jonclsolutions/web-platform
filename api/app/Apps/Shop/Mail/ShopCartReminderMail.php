<?php

/**
 * @file ShopCartReminderMail.php
 * @path app/Apps/Shop/Mail/ShopCartReminderMail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail reminding the customer of an unfinished purchase, in Czech or English.
 * @dependencies view shop::emails.cart-reminder, PublicUrl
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

class ShopCartReminderMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @var array<string, array<string, string>> Texts; other languages get the English ones. */
    private const TEXTS = [
        'cz' => [
            'subject' => 'Nedokončený nákup: %s (obchodní sdělení)', 'heading' => 'Nákup jste nedokončili', 'intro' => 'V pokladně jste si vyžádali připomínku. V košíku vám zůstalo:',
            'button' => 'Vrátit se ke košíku', 'note' => 'Zboží není rezervované, cena a dostupnost platí v okamžiku objednávky.', 'pieces' => 'ks',
            'why' => 'Obchodní sdělení. Posíláme ho jen jednou, protože jste o něj v pokladně požádali. Nechcete-li, abychom si vaši adresu dál pamatovali,', 'forget' => 'smažte ji tady',
        ],
        'en' => [
            'subject' => 'Your unfinished purchase: %s (commercial message)', 'heading' => 'You have not finished your purchase', 'intro' => 'You asked for a reminder in the checkout. This is left in your cart:',
            'button' => 'Back to the cart', 'note' => 'The goods are not reserved; the price and availability are those at the time of the order.', 'pieces' => 'pcs',
            'why' => 'Commercial message. We send it only once, because you asked for it in the checkout. If you do not want us to remember your address any longer,', 'forget' => 'delete it here',
        ],
    ];

    /**
     * @param array<int, array{name: string, quantity: int}> $goods Goods that can be bought.
     * @param string $token Secret of the links.
     * @param string $language Language of the customer.
     */
    public function __construct(public array $goods, public string $token, public string $language) {}

    /** @description Texts of the language. @return array<string, string> */
    private function texts(): array
    {
        return self::TEXTS[$this->language === ShopLanguage::PRIMARY ? 'cz' : 'en'];
    }

    /** @description The name of the shop and the mark of a commercial message. @return Envelope */
    public function envelope(): Envelope
    {
        return new Envelope(subject: sprintf($this->texts()['subject'], CompanyContactInfo::get()['companyName']));
    }

    /**
     * @description Goods, the way back and the way out. The secret is behind the # - it is never sent to a server by opening the link.
     * @return Content
     */
    public function content(): Content
    {
        $cart = PublicUrl::to('/shop/cart', $this->language);

        return new Content(view: 'shop::emails.cart-reminder', with: array_merge(CompanyContactInfo::get(), [
            'texts' => $this->texts(), 'htmlLang' => $this->language === ShopLanguage::PRIMARY ? 'cs' : 'en',
            'url' => "{$cart}#reminder={$this->token}", 'forgetUrl' => "{$cart}#forget={$this->token}",
        ]));
    }
}
