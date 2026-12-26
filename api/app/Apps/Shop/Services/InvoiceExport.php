<?php

/**
 * @file InvoiceExport.php
 * @path app/Apps/Shop/Services/InvoiceExport.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Issued documents of a period for the accountant: a table (CSV) and a package (ZIP) with the table, ISDOC files and, if asked for, PDFs.
 * @dependencies ShopInvoice, InvoiceIsdoc, InvoicePdf, ext-zip
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Support\InvoiceIsdoc;
use App\Apps\Shop\Support\InvoicePdf;
use App\Apps\Shop\Support\InvoiceTexts;
use Illuminate\Support\Collection;
use RuntimeException;
use ZipArchive;

final class InvoiceExport
{
    /** @var string What is in the export. */
    public const TABLE = 'csv';
    public const ISDOC = 'isdoc';
    public const ALL = 'all';

    /** @var array<string, int> The most documents of an export: drawing a PDF takes time. */
    public const LIMITS = [self::TABLE => 5000, self::ISDOC => 2000, self::ALL => 150];

    /**
     * @description The table: a line for a document, the VAT in columns by rate. Amounts of a correction are negative, so the columns can be summed.
     * @param Collection<int, ShopInvoice> $invoices Documents.
     * @return string CSV for Excel (semicolon, decimal comma, UTF-8 with BOM).
     */
    public static function table(Collection $invoices): string
    {
        $rates = $invoices->flatMap(fn (ShopInvoice $invoice) => $invoice->data['without_vat'] ? [] : array_column($invoice->data['vat'], 'rate'))->map(fn ($rate) => (float) $rate)->unique()->sortDesc()->values();
        $number = fn (?float $value, int $places = 2) => $value === null ? '' : number_format($value, $places, ',', '');
        $percent = fn (float $rate) => rtrim(rtrim(number_format($rate, 2, ',', ''), '0'), ',') . ' %';
        $out = fopen('php://temp', 'r+');
        $write = fn (array $cells) => fputcsv($out, array_map([self::class, 'safe'], $cells), ';', '"', '');
        $write(['Číslo', 'Doklad', 'Vystaveno', 'Datum plnění', 'Splatnost', 'Objednávka', 'Variabilní symbol', 'Odběratel', 'IČO', 'DIČ', 'Země', 'Způsob platby', 'Měna',
            ...$rates->flatMap(fn (float $rate) => ["Základ {$percent($rate)}", "DPH {$percent($rate)}"]), 'Zaokrouhlení', 'Celkem', 'Kurz', 'Základ v Kč', 'DPH v Kč', 'Celkem v Kč', 'DPH státu (OSS)', 'Opravuje doklady', 'Vyúčtovává doklady']);
        foreach ($invoices as $invoice) {
            $d = $invoice->data;
            $rows = collect($d['vat'])->keyBy(fn (array $row) => (string) (float) $row['rate']);
            $isHome = $invoice->currency === 'CZK';
            $czk = $isHome ? $d['vat'] : ($d['czk']['vat'] ?? null);
            $rate = $isHome ? null : ($d['czk']['rate'] ?? null);
            $sum = fn (string $part) => $czk === null ? null : array_sum(array_column($czk, $part));
            $before = implode(', ', array_column($d['before'], 'number'));
            $isCredit = $invoice->kind === ShopInvoice::CREDIT;
            $write([
                $invoice->number, InvoiceTexts::title($invoice->kind, $d['without_vat'], 'cz'), $invoice->issued_on->format('d.m.Y'), $invoice->supplied_on->format('d.m.Y'), $invoice->due_on?->format('d.m.Y'),
                $invoice->order_number, substr(preg_replace('/\D/', '', $invoice->order_number), -10), $d['buyer']['name'] ?? '', $d['buyer']['ico'] ?? '', $d['buyer']['dic'] ?? '', $d['buyer']['country'] ?? '', $d['payment'] ?? '', $invoice->currency,
                ...$rates->flatMap(fn (float $r) => $d['without_vat'] ? ['', ''] : [$number($rows[(string) $r]['base'] ?? 0.0), $number($rows[(string) $r]['vat'] ?? 0.0)]),
                $number((float) $d['rounding']), $number((float) $invoice->total), $number($rate, 6), $number($sum('base')), $d['without_vat'] ? '' : $number($sum('vat')),
                $number($czk === null ? null : $sum('gross') + round((float) $d['rounding'] * ($rate ?? 1), 2)), $d['oss_country'] ?? '', $isCredit ? $before : '', $isCredit ? '' : $before,
            ]);
        }
        rewind($out);

        return "\u{FEFF}" . stream_get_contents($out);
    }

    /**
     * @description The package.
     * @param Collection<int, ShopInvoice> $invoices Documents.
     * @param bool $withPdf PDFs too.
     * @return string Path of a temporary file; who sends it deletes it.
     */
    public static function package(Collection $invoices, bool $withPdf): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'invoices');
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The package cannot be written.');
        }
        $zip->addFromString('prehled.csv', self::table($invoices));
        foreach ($invoices as $invoice) {
            if (($isdoc = InvoiceIsdoc::render($invoice)) !== null) {
                $zip->addFromString('isdoc/' . InvoiceIsdoc::fileName($invoice), $isdoc);
            }
            if ($withPdf) {
                $zip->addFromString('pdf/' . $invoice->fileName(), InvoicePdf::render($invoice));
            }
        }
        $zip->close();

        return $path;
    }

    /** @description A cell no spreadsheet runs as a formula: names come from the customers. */
    private static function safe(mixed $value): string
    {
        $text = (string) $value;

        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) && !preg_match('/^-\d+(,\d+)?$/', $text) ? "'" . $text : $text;
    }
}
