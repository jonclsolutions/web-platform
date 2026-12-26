<?php
/**
 * @file ShopOrderConfirmation.php
 * @path app/Apps/Shop/Mail/ShopOrderConfirmation.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Confirmation e-mail of an e-shop order sent to the buyer right after the checkout,
 * in the language of the storefront (`ShopOrder::lang`): the order number and date, the items,
 * the prices (goods, discount, shipping, total incl. VAT), shipping / payment method, delivery
 * address and contact, the information on the right of withdrawal and the link to the terms and
 * conditions - the confirmation of the concluded contract on a durable medium (Directive
 * 2011/83/EU, Art. 8(7)) - and, for a bank transfer, the payment details (account, IBAN, variable
 * symbol). Texts from ShopOrderEmailTemplate.
 * @dependencies
 * - ShopOrderEmailTemplate: texts of the language and the amount format; CompanyContactInfo: footer;
 *   PublicUrl: link to the terms in the language of the order.
 */

namespace App\Apps\Shop\Mail;

use App\Apps\Shop\Models\ShopOrder;
use App\Support\Mail\CompanyContactInfo;
use App\Support\Seo\PublicUrl;
use App\Apps\Shop\Support\OrderDocuments;
use App\Apps\Shop\Support\PaymentQr;
use App\Models\Legal\SiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ShopOrderConfirmation extends Mailable
{
    use Queueable, SerializesModels;

    /** @var array|null Memoized result of ShopOrderEmailTemplate::forLang() - envelope and content need it. */
    private ?array $resolvedTemplate = null;

    /**
     * @param ShopOrder $order The placed order (items, methods and coupon loaded when sent).
     */
    public function __construct(
        public ShopOrder $order,
        public bool $updated = false
    ) {}

    /**
     * @description Subject of the language + the order number (e.g. "Order confirmation 2026000123").
     * @return Envelope
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: trim(($this->updated ? $this->template()['labels']['updated_subject'] : $this->template()['subject']) . ' ' . $this->order->order_number),
        );
    }

    /**
     * @description The view with the texts, the order and its formatted amounts.
     * @return Content
     */
    public function content(): Content
    {
        $order = $this->order->loadMissing(['items', 'paymentMethod', 'shippingMethod', 'coupon']);
        $lang = $order->lang;
        $money = fn ($amount) => ShopOrderEmailTemplate::money($amount, $lang, $order->currency);
        $contact = $order->contact();
        // Terms in the language of the order (`/cs/tos`, `/en/tos`).
        $tosUrl = PublicUrl::to('/tos', $lang ?: null);

        return new Content(
            view: 'shop::emails.order-confirmation',
            with: array_merge(CompanyContactInfo::get(), [
                'tpl'     => $this->template(),
                'heading' => $this->updated ? $this->template()['labels']['updated_subject'] : $this->template()['title'],
                'intro'   => $this->updated ? $this->template()['labels']['updated_intro'] : $this->template()['intro'],
                'order'   => $order,
                'orderUrl' => $order->publicUrl(),
                'contact' => $contact,
                'tosUrl'  => $tosUrl,
                // The whole accepted wording and the model form - the e-mail is the durable medium of the contract.
                'terms'   => OrderDocuments::acceptedTerms($order),
                // A company has no right of withdrawal of a consumer.
                'isConsumer' => !$contact['ico'],
                'seller'  => SiteSetting::first(),
                // The online withdrawal with the number filled in (no personal data in the address).
                'withdrawalUrl' => PublicUrl::to('/shop/withdrawal', $lang ?: null) . '?order=' . rawurlencode((string) $order->order_number),
                // Where to pay a bank transfer (empty for other methods / without an account).
                'paymentDetails' => $details = $order->paymentMethod && $order->amountToPay() > 0 ? $order->paymentMethod->paymentDetails($order) : [],
                'paymentQr' => $details ? PaymentQr::png($order) : null,
                'items'   => $order->items->map(fn ($item) => [
                    'name'      => trim($item->buyerName() . ($item->buyerVariant() ? ' – ' . $item->buyerVariant() : '')),
                    'quantity'  => (int) $item->quantity,
                    'unit'      => $money($item->unit_price),
                    'total'     => $money($item->total_price),
                ])->all(),
                'amounts' => [
                    'subtotal' => $money($order->total_amount),
                    'discount' => (float) $order->discount_amount > 0 ? '−' . $money($order->discount_amount) : null,
                    'shipping' => $money($order->shipping_amount),
                    'fee'      => (float) $order->payment_fee > 0 ? $money($order->payment_fee) : null,
                    'rounding' => (float) $order->rounding_amount !== 0.0 ? ((float) $order->rounding_amount < 0 ? '−' : '') . $money(abs((float) $order->rounding_amount)) : null,
                    'total'    => $money($order->final_amount),
                    'due'      => $order->payment_status === 'paid' && (float) $order->amount_due > 0 ? $money($order->amount_due) : null,
                    // One row per VAT rate ("21 %" => amount); without VAT the single 0 % row.
                    'vat'      => collect($order->vatByRate())->mapWithKeys(fn (array $row) => [
                        str_replace('.', $lang === null || $lang === 'cz' ? ',' : '.', (string) $row['rate']) . "\u{00A0}%" => $money($row['vat']),
                    ])->all(),
                ],
            ]),
        );
    }

    /**
     * @description No attachments.
     * @return array
     */
    public function attachments(): array
    {
        return [];
    }

    /**
     * @description Template texts of the order's language (computed once).
     * @return array
     */
    private function template(): array
    {
        return $this->resolvedTemplate ??= ShopOrderEmailTemplate::forLang($this->order->lang);
    }
}
