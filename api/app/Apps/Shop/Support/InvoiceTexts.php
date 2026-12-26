<?php

/**
 * @file InvoiceTexts.php
 * @path app/Apps/Shop/Support/InvoiceTexts.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Words printed on the invoices: Czech for Czech orders, English for all the others. They are not editable on purpose - the names of the documents
 *   and of their data come from the law.
 * @dependencies none
 */

namespace App\Apps\Shop\Support;

final class InvoiceTexts
{
    /** @var array<string, array<string, string>> */
    private const TEXTS = [
        'cz' => [
            'invoice' => 'Faktura', 'invoice_vat' => 'Faktura – daňový doklad', 'payment_vat' => 'Daňový doklad k přijaté platbě',
            'credit' => 'Opravný doklad', 'credit_vat' => 'Opravný daňový doklad',
            'order' => 'Objednávka', 'seller' => 'Dodavatel', 'buyer' => 'Odběratel', 'delivery' => 'Místo dodání', 'ico' => 'IČO', 'dic' => 'DIČ',
            'no_vat' => 'Nejsem plátce DPH.', 'issued_on' => 'Datum vystavení', 'supplied_on' => 'Datum uskutečnění plnění', 'received_on' => 'Datum přijetí platby',
            'corrected_on' => 'Datum opravy', 'due_on' => 'Datum splatnosti', 'payment' => 'Způsob platby',
            'item' => 'Položka', 'quantity' => 'Ks', 'unit_net' => 'Cena za ks bez DPH', 'unit' => 'Cena za ks', 'rate' => 'DPH', 'net' => 'Celkem bez DPH', 'total' => 'Celkem s DPH', 'total_no_vat' => 'Celkem',
            'regular' => 'Akční cena, před slevou {price} za ks, sleva {saved}', 'coupon' => 'Sleva – kupón {code}', 'discount' => 'Sleva', 'shipping' => 'Doprava', 'fee' => 'Poplatek za platbu',
            'rounding' => 'Zaokrouhlení', 'adjustment' => 'Sleva po vrácení části peněz', 'vat_recap' => 'Rekapitulace DPH', 'base' => 'Základ daně', 'vat' => 'DPH', 'with_vat' => 'S DPH',
            'goods_price' => 'Cena objednávky', 'deducted' => 'Odečteno dokladem', 'corrected' => 'Upraveno dokladem', 'grand_total' => 'Celkem', 'to_pay' => 'K úhradě', 'to_pay_handover' => 'K úhradě při převzetí',
            'paid' => 'Uhrazeno', 'difference' => 'Rozdíl celkem', 'received' => 'Přijatá platba za objednávku {order}', 'original' => 'Opravované doklady', 'reason' => 'Důvod opravy',
            'reason_canceled' => 'Zrušení objednávky', 'reason_returned' => 'Vrácení zboží', 'reason_refunded' => 'Vrácení peněz', 'reason_price' => 'Změna ceny objednávky', 'reason_data' => 'Chybné údaje, doklad je nahrazen novým',
            'account' => 'Číslo účtu', 'iban' => 'IBAN', 'swift' => 'SWIFT / BIC', 'variable_symbol' => 'Variabilní symbol',
            // rate_fixed: only for documents issued before the fixed rate was removed (patch 0644); they never change.
            'rate_cnb' => 'Přepočteno kurzem ČNB vyhlášeným {day}: {rate}', 'rate_fixed' => 'Přepočteno pevným kurzem: {rate}', 'rate_original' => 'Přepočteno kurzem opravovaného dokladu: {rate}', 'in_czk' => 'v Kč',
            'oss' => 'Zvláštní režim jednoho správního místa (OSS), DPH státu {country}.', 'issued_by' => 'Vystavil', 'page' => 'Strana',
        ],
        'en' => [
            'invoice' => 'Invoice', 'invoice_vat' => 'Invoice – tax document', 'payment_vat' => 'Tax document for a received payment',
            'credit' => 'Correction document', 'credit_vat' => 'Corrective tax document',
            'order' => 'Order', 'seller' => 'Seller', 'buyer' => 'Customer', 'delivery' => 'Delivery address', 'ico' => 'Company ID', 'dic' => 'VAT ID',
            'no_vat' => 'The seller is not a VAT payer.', 'issued_on' => 'Date of issue', 'supplied_on' => 'Date of supply', 'received_on' => 'Date of payment',
            'corrected_on' => 'Date of correction', 'due_on' => 'Due date', 'payment' => 'Payment',
            'item' => 'Item', 'quantity' => 'Qty', 'unit_net' => 'Unit price excl. VAT', 'unit' => 'Unit price', 'rate' => 'VAT', 'net' => 'Total excl. VAT', 'total' => 'Total incl. VAT', 'total_no_vat' => 'Total',
            'regular' => 'Sale price, {price} each before the discount, you save {saved}', 'coupon' => 'Discount – coupon {code}', 'discount' => 'Discount', 'shipping' => 'Shipping', 'fee' => 'Payment fee',
            'rounding' => 'Rounding', 'adjustment' => 'Discount after a partial refund', 'vat_recap' => 'VAT summary', 'base' => 'Tax base', 'vat' => 'VAT', 'with_vat' => 'Incl. VAT',
            'goods_price' => 'Price of the order', 'deducted' => 'Deducted by document', 'corrected' => 'Adjusted by document', 'grand_total' => 'Total', 'to_pay' => 'Amount due', 'to_pay_handover' => 'Amount due on receipt',
            'paid' => 'Paid', 'difference' => 'Total difference', 'received' => 'Payment received for order {order}', 'original' => 'Corrected documents', 'reason' => 'Reason',
            'reason_canceled' => 'Order cancelled', 'reason_returned' => 'Goods returned', 'reason_refunded' => 'Money returned', 'reason_price' => 'Price of the order changed', 'reason_data' => 'Incorrect data, replaced by a new document',
            'account' => 'Account number', 'iban' => 'IBAN', 'swift' => 'SWIFT / BIC', 'variable_symbol' => 'Payment reference',
            'rate_cnb' => 'Converted at the rate of the Czech National Bank published on {day}: {rate}', 'rate_fixed' => 'Converted at a fixed rate: {rate}', 'rate_original' => 'Converted at the rate of the corrected document: {rate}', 'in_czk' => 'in CZK',
            'oss' => 'One Stop Shop scheme (OSS), VAT of {country}.', 'issued_by' => 'Issued by', 'page' => 'Page',
        ],
    ];

    /**
     * @description The words for the language of an order.
     * @param string|null $lang Language.
     * @return array<string, string>
     */
    public static function in(?string $lang): array
    {
        return self::TEXTS[in_array($lang, [null, '', 'cz'], true) ? 'cz' : 'en'];
    }

    /**
     * @description Text of a line without its variant price notes.
     * @param array<string, mixed> $row Line of InvoiceContent::rows().
     * @param array<string, string> $texts Words of in().
     * @return string
     */
    public static function line(array $row, array $texts): string
    {
        return match ($row['type']) {
            'goods'    => $row['name'] . ($row['variant'] ? " – {$row['variant']}" : ''),
            'discount' => ($row['code'] ? str_replace('{code}', $row['code'], $texts['coupon']) : $texts['discount']) . ($row['percent'] ? ' (' . rtrim(rtrim(number_format($row['percent'], 2, $texts === self::TEXTS['cz'] ? ',' : '.', ''), '0'), ',.') . "\u{00A0}%)" : ''),
            'shipping', 'fee' => $texts[$row['type']] . ($row['name'] ? " – {$row['name']}" : ''),
            default    => $texts[$row['type']],
        };
    }

    /**
     * @description Name of a document.
     * @param string $kind Kind of ShopInvoice.
     * @param bool $withoutVat Of a seller who is no VAT payer.
     * @param string|null $lang Language.
     * @return string
     */
    public static function title(string $kind, bool $withoutVat, ?string $lang): string
    {
        return self::in($lang)[$kind . ($withoutVat ? '' : '_vat')];
    }
}
