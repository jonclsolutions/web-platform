<?php

/**
 * @file InvoicePdf.php
 * @path app/Apps/Shop/Support/InvoicePdf.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Draws an issued document as a PDF from the copy of its data, so it looks the same whenever it is opened.
 * @note Nothing is loaded from outside: no remote files, no scripts; the logo of the company is put in as data. All texts are escaped by the view.
 * @dependencies dompdf/dompdf, view shop::pdf.invoice
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopInvoice;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

final class InvoicePdf
{
    /** @var array<string, string> Logos the PDF can show. */
    private const LOGO_TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'];

    /**
     * @description The document as a PDF.
     * @param ShopInvoice $invoice Document (also one that is not stored - a sample).
     * @param bool $sample Mark it as a sample.
     * @return string Content of the file.
     */
    public static function render(ShopInvoice $invoice, bool $sample = false): string
    {
        $data = $invoice->data;
        $texts = InvoiceTexts::in($data['lang']);
        $options = new Options([
            'isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'isFontSubsettingEnabled' => true,
            'chroot' => base_path('vendor/dompdf/dompdf'), 'fontCache' => self::cache(), 'tempDir' => sys_get_temp_dir(), 'defaultPaperSize' => 'a4',
        ]);
        $pdf = new Dompdf($options);
        $title = InvoiceTexts::title($invoice->kind, $data['without_vat'], $data['lang']);
        $pdf->loadHtml(view('shop::pdf.invoice', [
            'invoice' => $invoice, 'd' => $data, 'l' => $texts, 'title' => $title, 'sample' => $sample, 'logo' => self::logo($data['logo'] ?? null),
            'money'  => fn (float|int|string|null $amount) => ((float) $amount < 0 ? '−' : '') . ShopOrderEmailTemplate::money(abs((float) $amount), $data['lang'], $invoice->currency),
            'inCzk'  => fn (float $amount) => ($amount < 0 ? '−' : '') . ShopOrderEmailTemplate::money(abs($amount), $data['lang'], ExchangeRates::HOME),
            'rateText' => fn (array $czk) => self::rateText($czk, $invoice->currency, $data['lang']),
            'day'    => fn ($date) => $date?->format(in_array($data['lang'], ['', 'cz'], true) ? 'j. n. Y' : 'd/m/Y'),
            'number' => fn (float $value) => rtrim(rtrim(number_format($value, 2, in_array($data['lang'], ['', 'cz'], true) ? ',' : '.', ''), '0'), ',.'),
        ])->render(), 'UTF-8');
        $pdf->addInfo('Title', "{$title} {$invoice->number}");
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text(36, $canvas->get_height() - 28, "{$invoice->number}   {$texts['page']} {PAGE_NUM} / {PAGE_COUNT}", $font, 7, [0.45, 0.45, 0.45]);

        return (string) $pdf->output();
    }

    /**
     * @description "1 EUR = 24.470 CZK" and where the rate comes from; weak currencies by a hundred, like the bank does.
     * @param array<string, mixed> $czk Amounts of InvoiceMoney.
     * @param string $currency Currency of the document.
     * @param string $lang Language of the document.
     * @return string
     */
    private static function rateText(array $czk, string $currency, string $lang): string
    {
        $isCzech = in_array($lang, ['', 'cz'], true);
        $units = $czk['rate'] < 1 ? 100 : 1;

        return str_replace(['{day}', '{rate}'], [
            $czk['published'] ? Carbon::parse($czk['published'])->format($isCzech ? 'j. n. Y' : 'd/m/Y') : '',
            "{$units} {$currency} = " . number_format($czk['rate'] * $units, 3, $isCzech ? ',' : '.', '') . ' CZK',
        ], InvoiceTexts::in($lang)['rate_' . $czk['source']]);
    }

    /**
     * @description Folder for the prepared fonts.
     * @return string
     */
    private static function cache(): string
    {
        File::ensureDirectoryExists($folder = storage_path('framework/cache/pdf'));

        return $folder;
    }

    /**
     * @description The logo as data for the page.
     * @param string|null $path File on the public disk.
     * @return string|null Null = none, or of a type a PDF cannot show.
     */
    private static function logo(?string $path): ?string
    {
        $type = self::LOGO_TYPES[strtolower(pathinfo((string) $path, PATHINFO_EXTENSION))] ?? null;
        if ($path && !$type && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'webp' && Storage::disk('public')->exists($path) && ($image = @imagecreatefromstring((string) Storage::disk('public')->get($path)))) {
            imagesavealpha($image, true);
            ob_start();
            imagepng($image);

            return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
        }

        return $type && Storage::disk('public')->exists($path) ? "data:{$type};base64," . base64_encode((string) Storage::disk('public')->get($path)) : null;
    }
}
