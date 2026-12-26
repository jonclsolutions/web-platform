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
        'cancellation_intro', 'refunded_intro', 'complaint_received_intro', 'complaint_resolved_intro', 'form_note', 'form_statement', 'form_signature',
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
