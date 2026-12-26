<?php

/**
 * @file ShopOrderEmailTemplate.php
 * @path app/Apps/Shop/Support/ShopOrderEmailTemplate.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Texts of the e-shop order confirmation e-mail (ShopOrderConfirmation) in the
 * language of the storefront the order was placed from (`ShopOrder::lang`) - the shared mechanism of
 * the confirmation e-mails (I18nEmailTemplate). The texts are edited in the admin
 * (E-shop orders → Edit confirmation e-mail, `shop_site_settings.order_email_*_i18n`); a language
 * without text uses the Czech one, then the built-in default (I18nEmailTemplate).
 * @note The same texts serve the payment reminder and the cancellation of an unpaid order
 * (ShopPaymentReminder, ShopOrderCanceled: `reminder_*`, `canceled_*`, `label_pay_by`) - one place
 * in the admin for all e-mails of an order.
 * @note The e-mail is the confirmation of the concluded contract on a durable medium (Directive
 * 2011/83/EU, Art. 8(7)): besides the order it carries the information on the right of withdrawal
 * (`withdrawal_info`) and the link to the terms and conditions (`terms_link`).
 * @dependencies
 * - App\Apps\Shop\Models\ShopSiteSetting: singleton row with the editable texts.
 * - I18nEmailTemplate: the shared language fallback.
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Support\Mail\I18nEmailTemplate;

class ShopOrderEmailTemplate extends I18nEmailTemplate
{
    /**
     * @description Labels that are texts of their own: more lines, the higher limit (the fields with `multiline` of the editor).
     */
    public const MULTILINE = [
        'withdrawal_info', 'reminder_intro', 'canceled_intro', 'updated_intro', 'withdrawal_intro', 'withdrawal_statement', 'paid_intro', 'shipped_intro', 'shipped_part_intro', 'ready_intro',
        'cancellation_intro', 'refunded_intro', 'invoice_intro', 'complaint_received_intro', 'complaint_resolved_intro', 'form_note', 'form_statement', 'form_signature',
    ];

    /** @description Template fields of shop_site_settings (admin API, language purge). */
    public const FIELDS = ['order_email_subject_i18n', 'order_email_title_i18n', 'order_email_intro_i18n', 'order_email_outro_i18n', 'order_email_labels_i18n'];

    /** @description Column prefix of the template (shop_site_settings `order_email_*_i18n`). */
    public const PREFIX = 'order_email';

    /**
     * @description Built-in Czech texts (Czech = the default language): the last resort of a text
     *   the admin could not fill in yet - the Czech template must be complete to be saved, and the
     *   migration of 2026-11 filled the empty Czech texts with these (the same as the seed,
     *   data/shop_order_email.php).
     */
    public const DEFAULTS = [
        'subject'               => 'Potvrzení objednávky',
        'title'                 => 'Děkujeme za Vaši objednávku',
        'intro'                 => 'potvrzujeme přijetí Vaší objednávky. Její rekapitulaci najdete níže; jakmile ji odešleme, dáme Vám vědět.',
        'outro'                 => 'V případě dotazů nás neváhejte kontaktovat.',
        'greeting'              => 'Dobrý den',
        'summary_header'        => 'Rekapitulace objednávky',
        'label_order_number'    => 'Číslo objednávky',
        'label_date'            => 'Datum objednávky',
        'label_product'         => 'Zboží',
        'label_quantity'        => 'Ks',
        'label_unit_price'      => 'Cena / ks',
        'label_line_total'      => 'Celkem',
        'label_subtotal'        => 'Zboží celkem',
        'label_discount'        => 'Sleva',
        'label_shipping'        => 'Doprava',
        'label_delivery_days'   => 'Doba doručení ve dnech',
        'label_payment'         => 'Platba',
        'label_payment_fee'     => 'Poplatek za platbu',
        'label_rounding'        => 'Zaokrouhlení hotovosti',
        'label_total'           => 'Celkem k úhradě vč. DPH',
        // A seller who is no VAT payer says no "incl. VAT" (forOrder()).
        'label_total_no_vat'    => 'Celkem k úhradě',
        'label_vat'             => 'z toho DPH',
        'label_delivery'        => 'Doručovací adresa',
        'label_billing'         => 'Fakturační adresa',
        'label_pickup_point'    => 'Výdejní místo',
        'label_contact'         => 'Kontakt',
        'label_company_ids'     => 'IČO / DIČ',
        'label_notes'           => 'Poznámka',
        // Payment details of a bank transfer (confirmation and reminder).
        'payment_details_header' => 'Platební údaje',
        'label_account'         => 'Číslo účtu',
        'label_iban'            => 'IBAN',
        'label_swift'           => 'SWIFT / BIC',
        'label_variable_symbol' => 'Variabilní symbol',
        'qr_text' => 'Zaplatit můžete také naskenováním QR kódu v aplikaci své banky.',
        'qr_alt' => 'QR platba',
        // Payment reminder / automatic cancellation of an unpaid order (UnpaidOrders, audit B-04).
        'label_pay_by'          => 'Uhradit do',
        'reminder_subject'      => 'Připomínka platby objednávky',
        'reminder_intro'        => 'zatím jsme neobdrželi platbu za Vaši objednávku. Uhraďte ji prosím do níže uvedeného data, jinak objednávku zrušíme. Pokud jste již zaplatili, tento e-mail prosím ignorujte.',
        'canceled_subject'      => 'Zrušení objednávky',
        'canceled_intro'        => 'Vaši objednávku jsme zrušili, protože jsme za ni ve stanovené lhůtě neobdrželi platbu. Pokud o zboží stále máte zájem, objednejte ho prosím znovu.',
        // The buyer chose another payment or the shop changed the order (ShopOrderConfirmation, updated).
        'updated_subject'       => 'Změna objednávky',
        'updated_intro'         => 'Vaše objednávka se změnila. Její aktuální podobu najdete níže.',
        'label_amount_due'      => 'Zbývá doplatit',
        'withdrawal_info'       => 'Jako spotřebitel máte právo od smlouvy odstoupit bez udání důvodu do 14 dnů od převzetí zboží. Podmínky odstoupení jsou součástí našich obchodních podmínek.',
        'terms_link'            => 'Obchodní podmínky',
        // Online withdrawal from the contract: the link in the confirmation and its own e-mail (ShopWithdrawalReceived).
        'withdrawal_link' => 'Odstoupit od smlouvy online',
        'withdrawal_subject' => 'Potvrzení o přijetí odstoupení od smlouvy',
        'withdrawal_intro' => 'potvrzujeme, že jsme přijali Vaše odstoupení od smlouvy. Jeho znění a čas odeslání najdete níže, e-mail si prosím uschovejte. O dalším postupu Vás budeme informovat.',
        'withdrawal_statement' => 'Oznamuji, že odstupuji od kupní smlouvy na zboží z této objednávky.',
        'withdrawal_scope_all' => 'Celá objednávka',
        'label_withdrawal_scope' => 'Čeho se odstoupení týká',
        'label_withdrawal_name' => 'Jméno a příjmení',
        'label_withdrawal_sent_at' => 'Datum a čas odeslání',
        // Course of the order (ShopOrderProgress).
        'paid_subject' => 'Přijali jsme platbu objednávky',
        'paid_intro' => 'Vaše platba dorazila, děkujeme. Objednávku teď připravíme.',
        'shipped_subject' => 'Odeslali jsme objednávku',
        'shipped_intro' => 'Vaše objednávka je na cestě. Podrobnosti o doručení najdete níže.',
        'shipped_part_subject' => 'Odeslali jsme část objednávky',
        'shipped_part_intro' => 'část Vaší objednávky je na cestě. Zbytek pošleme samostatně a dáme Vám vědět. Dopravu platíte jen jednou.',
        'label_parcel_goods' => 'V zásilce',
        'ready_subject' => 'Objednávka je připravená k vyzvednutí',
        'ready_intro' => 'Vaše objednávka je připravená, můžete si ji u nás vyzvednout. Vezměte si s sebou prosím její číslo.',
        'cancellation_subject' => 'Zrušili jsme objednávku',
        'cancellation_intro' => 'Vaši objednávku jsme zrušili. Pokud jste ji už zaplatili, peníze Vám vrátíme.',
        'refunded_subject' => 'Vrátili jsme peníze za objednávku',
        'refunded_intro' => 'peníze za Vaši objednávku jsme odeslali zpět. Připsání na účet může trvat několik pracovních dnů.',
        // Documents that go in an e-mail of their own (ShopInvoiceMail).
        'invoice_subject' => 'Doklady k objednávce',
        'invoice_intro' => 'v příloze Vám posíláme doklady k Vaší objednávce. Najdete je také na stránce objednávky.',
        'label_tracking' => 'Číslo zásilky',
        'tracking_link' => 'Sledovat zásilku',
        'label_reason' => 'Důvod',
        'label_refund' => 'Vrácená částka',
        'order_page_link' => 'Zobrazit objednávku',
        // Confirmations of a complaint (ShopComplaintMail; § 19 of the Consumer Protection Act).
        'complaint_received_subject' => 'Potvrzení o přijetí reklamace',
        'complaint_received_intro' => 'potvrzujeme, že jsme přijali Vaši reklamaci. Vyřídíme ji nejpozději do data uvedeného níže a dáme Vám vědět. E-mail si prosím uschovejte.',
        'complaint_resolved_subject' => 'Potvrzení o vyřízení reklamace',
        'complaint_resolved_intro' => 'Vaši reklamaci jsme vyřídili. Způsob vyřízení najdete níže, e-mail si prosím uschovejte.',
        'label_complaint_number' => 'Číslo reklamace',
        'label_complaint_received' => 'Reklamace uplatněna dne',
        'label_complaint_description' => 'Popis vady',
        'label_complaint_demand' => 'Požadovaný způsob vyřízení',
        'label_complaint_due' => 'Vyřídíme nejpozději',
        'label_complaint_resolved' => 'Reklamace vyřízena dne',
        'label_complaint_resolution' => 'Způsob vyřízení',
        'label_complaint_repair_days' => 'Doba trvání opravy ve dnech',
        'label_complaint_statement' => 'Vyjádření',
        'label_complaint_reason' => 'Odůvodnění zamítnutí',
        'complaint_repair' => 'Oprava',
        'complaint_replacement' => 'Výměna zboží',
        'complaint_discount' => 'Sleva z ceny',
        'complaint_refund' => 'Vrácení peněz',
        'complaint_rejected' => 'Zamítnutí reklamace',
        // Model withdrawal form (Government Regulation No. 29/2023 Coll., as amended) and the full terms in the confirmation.
        'form_heading' => 'Vzorový formulář pro odstoupení od smlouvy',
        'form_note' => 'Vyplňte tento formulář a pošlete ho zpět pouze v případě, že chcete odstoupit od smlouvy.',
        'form_addressee' => 'Adresát',
        'form_statement' => 'Oznamuji/oznamujeme (*), že tímto odstupuji/odstupujeme (*) od smlouvy o nákupu tohoto zboží (*)/o poskytnutí těchto služeb (*)',
        'form_dates' => 'Datum objednání (*)/datum obdržení (*)',
        'form_name' => 'Jméno a příjmení spotřebitele/spotřebitelů',
        'form_address' => 'Adresa spotřebitele/spotřebitelů',
        'form_date' => 'Datum',
        'form_signature' => 'Podpis spotřebitele/spotřebitelů (pouze pokud je tento formulář zasílán v listinné podobě)',
        'form_footnote' => '(*) Nehodící se škrtněte nebo údaje doplňte.',
        'terms_full_heading' => 'Obchodní podmínky, se kterými jste souhlasili',
        'terms_effective' => 'Znění účinné od',
    ];

    /** @description English texts of the release for the same keys; the administrator may change them like the Czech ones. */
    public const ENGLISH = [
        'subject' => 'Order confirmation',
        'title' => 'Thank you for your order',
        'intro' => 'we confirm that we have received your order. You will find its summary below; we will let you know as soon as we send it.',
        'outro' => 'If you have any questions, please contact us.',
        'greeting' => 'Hello',
        'summary_header' => 'Order summary',
        'label_order_number' => 'Order number',
        'label_date' => 'Order date',
        'label_product' => 'Product',
        'label_quantity' => 'Pcs',
        'label_unit_price' => 'Price / pc',
        'label_line_total' => 'Total',
        'label_subtotal' => 'Products total',
        'label_discount' => 'Discount',
        'label_shipping' => 'Shipping',
        'label_delivery_days' => 'Delivery time in days',
        'label_payment' => 'Payment',
        'label_payment_fee' => 'Payment fee',
        'label_rounding' => 'Cash rounding',
        'label_total' => 'Total to pay incl. VAT',
        'label_total_no_vat' => 'Total to pay',
        'label_vat' => 'of which VAT',
        'label_delivery' => 'Delivery address',
        'label_billing' => 'Billing address',
        'label_pickup_point' => 'Pickup point',
        'label_contact' => 'Contact',
        'label_company_ids' => 'Company ID / VAT ID',
        'label_notes' => 'Note',
        'payment_details_header' => 'Payment details',
        'label_account' => 'Account number',
        'label_iban' => 'IBAN',
        'label_swift' => 'SWIFT / BIC',
        'label_variable_symbol' => 'Payment reference (variable symbol)',
        'qr_text' => 'You can also pay by scanning the QR code in your banking app.',
        'qr_alt' => 'QR payment',
        'label_pay_by' => 'Pay by',
        'reminder_subject' => 'Order payment reminder',
        'reminder_intro' => 'we have not received the payment for your order yet. Please pay by the date below, otherwise we will cancel the order. If you have already paid, please ignore this e-mail.',
        'canceled_subject' => 'Order cancelled',
        'canceled_intro' => 'we have cancelled your order because we did not receive the payment in time. If you are still interested in the products, please order them again.',
        'updated_subject' => 'Your order has changed',
        'updated_intro' => 'your order has changed. You will find its current form below.',
        'label_amount_due' => 'Left to pay',
        'withdrawal_info' => 'As a consumer you have the right to withdraw from the contract without giving a reason within 14 days of receiving the products. The conditions of the withdrawal are part of our terms and conditions.',
        'terms_link' => 'Terms and conditions',
        'withdrawal_link' => 'Withdraw from contract here',
        'withdrawal_subject' => 'We have received your withdrawal from the contract',
        'withdrawal_intro' => 'we confirm that we have received your withdrawal from the contract. You will find its text and the time of sending below, please keep this e-mail. We will let you know what happens next.',
        'withdrawal_statement' => 'I hereby give notice that I withdraw from the contract of sale of the products from this order.',
        'withdrawal_scope_all' => 'The whole order',
        'label_withdrawal_scope' => 'What the withdrawal concerns',
        'label_withdrawal_name' => 'First and last name',
        'label_withdrawal_sent_at' => 'Date and time of sending',
        'paid_subject' => 'We have received your payment',
        'paid_intro' => 'your payment has arrived, thank you. We will now prepare the order.',
        'shipped_subject' => 'We have sent your order',
        'shipped_intro' => 'your order is on the way. You will find the details of the delivery below.',
        'shipped_part_subject' => 'We have sent a part of your order',
        'shipped_part_intro' => 'a part of your order is on the way. We will send the rest separately and let you know. You pay for the shipping only once.',
        'label_parcel_goods' => 'In the parcel',
        'ready_subject' => 'Your order is ready for pickup',
        'ready_intro' => 'your order is ready, you can pick it up at our store. Please bring its number with you.',
        'cancellation_subject' => 'We have cancelled your order',
        'cancellation_intro' => 'we have cancelled your order. If you have already paid for it, we will return the money.',
        'refunded_subject' => 'We have returned the money for your order',
        'refunded_intro' => 'we have sent the money for your order back. It can take a few working days before it reaches your account.',
        'invoice_subject' => 'Documents to your order',
        'invoice_intro' => 'attached are the documents to your order. You will also find them on the order page.',
        'label_tracking' => 'Tracking number',
        'tracking_link' => 'Track the parcel',
        'label_reason' => 'Reason',
        'label_refund' => 'Returned amount',
        'order_page_link' => 'Show the order',
        'complaint_received_subject' => 'We have received your complaint',
        'complaint_received_intro' => 'we confirm that we have received your complaint. We will settle it by the date below at the latest and let you know. Please keep this e-mail.',
        'complaint_resolved_subject' => 'Your complaint has been settled',
        'complaint_resolved_intro' => 'we have settled your complaint. You will find how below, please keep this e-mail.',
        'label_complaint_number' => 'Complaint number',
        'label_complaint_received' => 'Complaint made on',
        'label_complaint_description' => 'Description of the defect',
        'label_complaint_demand' => 'Requested solution',
        'label_complaint_due' => 'We will settle it by',
        'label_complaint_resolved' => 'Complaint settled on',
        'label_complaint_resolution' => 'Solution',
        'label_complaint_repair_days' => 'Length of the repair in days',
        'label_complaint_statement' => 'Statement',
        'label_complaint_reason' => 'Reason for the rejection',
        'complaint_repair' => 'Repair',
        'complaint_replacement' => 'Replacement of the product',
        'complaint_discount' => 'Discount from the price',
        'complaint_refund' => 'Money back',
        'complaint_rejected' => 'Complaint rejected',
        'form_heading' => 'Model withdrawal form',
        'form_note' => 'Complete and return this form only if you wish to withdraw from the contract.',
        'form_addressee' => 'To',
        'form_statement' => 'I/We (*) hereby give notice that I/We (*) withdraw from my/our (*) contract of sale of the following goods (*)/for the provision of the following service (*)',
        'form_dates' => 'Ordered on (*)/received on (*)',
        'form_name' => 'Name of consumer(s)',
        'form_address' => 'Address of consumer(s)',
        'form_date' => 'Date',
        'form_signature' => 'Signature of consumer(s) (only if this form is notified on paper)',
        'form_footnote' => '(*) Delete as appropriate.',
        'terms_full_heading' => 'Terms and conditions you agreed to',
        'terms_effective' => 'Version effective from',
    ];

    /**
     * @description Returns the `Content::with()` array of texts for the language. Priority:
     * (1) the text filled in for `$lang`, (2) the text for 'cz' (the default language), (3) the
     * built-in Czech text.
     * @param string|null $lang Language of the order - null / empty behaves like 'cz'.
     * @return array{subject: string, title: string, intro: string, outro: string, htmlLang: string,
     *   labels: array<string, string>}
     */
    public static function forLang(?string $lang): array
    {
        $lang = $lang ?: 'cz';
        $settings = ShopSiteSetting::first();
        $labels = self::textMap($settings?->order_email_labels_i18n);

        $texts = [
            'subject'  => self::resolve(self::textMap($settings?->order_email_subject_i18n), $lang, self::DEFAULTS['subject']),
            'title'    => self::resolve(self::textMap($settings?->order_email_title_i18n), $lang, self::DEFAULTS['title']),
            'intro'    => self::resolve(self::textMap($settings?->order_email_intro_i18n), $lang, self::DEFAULTS['intro']),
            'outro'    => self::resolve(self::textMap($settings?->order_email_outro_i18n), $lang, self::DEFAULTS['outro']),
            'htmlLang' => self::htmlLang($lang),
            'labels'   => [],
        ];
        foreach (array_keys(self::DEFAULTS) as $key) {
            if (!in_array($key, self::FLAT, true)) {
                $texts['labels'][$key] = self::resolveLabel(self::textMap($labels[$lang] ?? null), self::textMap($labels['cz'] ?? null), $key, self::DEFAULTS[$key]);
            }
        }

        return $texts;
    }

    /**
     * @description forLang() for an order: the total of an order sold without VAT does not say it includes any.
     * @param ShopOrder $order The order.
     * @return array<string, mixed> As forLang().
     */
    public static function forOrder(ShopOrder $order): array
    {
        $texts = self::forLang($order->lang);
        if ($order->without_vat) {
            $texts['labels']['label_total'] = $texts['labels']['label_total_no_vat'];
        }

        return $texts;
    }

    /**
     * @description Removes the texts of a deleted language of the e-shop (nothing of it stays on
     * the server).
     * @param string $code Language code.
     * @return void
     */
    public static function forget(string $code): void
    {
        $settings = ShopSiteSetting::first();
        if (!$settings) {
            return;
        }
        foreach (self::FIELDS as $field) {
            $texts = $settings->{$field};
            if (is_array($texts) && array_key_exists($code, $texts)) {
                unset($texts[$code]);
                $settings->{$field} = $texts;
            }
        }
        $settings->save();
    }

    /**
     * @description Amount of the e-mail in the currency of the order: Czech style "1 234,50 €" for Czech,
     * "1,234.50 €" otherwise.
     * @param float|string|null $amount Amount.
     * @param string|null $lang Language of the order.
     * @param string $currency Currency of the order.
     * @return string
     */
    public static function money(float|string|null $amount, ?string $lang, string $currency = Currencies::BASE): string
    {
        $value = (float) ($amount ?? 0);

        return (($lang ?: 'cz') === 'cz'
            ? number_format($value, 2, ',', "\u{00A0}")
            : number_format($value, 2, '.', ',')) . "\u{00A0}" . (['EUR' => '€', 'CZK' => 'Kč'][$currency] ?? $currency);
    }
}
