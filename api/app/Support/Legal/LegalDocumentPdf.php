<?php

/**
 * @file LegalDocumentPdf.php
 * @path app/Support/Legal/LegalDocumentPdf.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A published version of a legal document as a PDF - for the annex of a contract or for the visitor to keep.
 *   It is drawn from the archived wording, so it never differs from what the web shows; a draft has no PDF.
 * @note Nothing is loaded from outside: no remote files, no scripts. All texts are escaped by the view.
 * @dependencies dompdf/dompdf, view pdf.legal-document, LegalText, PublicUrl, SiteSetting.
 */

namespace App\Support\Legal;

use App\Models\Legal\DocumentVersion;
use App\Models\Legal\SiteSetting;
use App\Support\Seo\PublicUrl;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

final class LegalDocumentPdf
{
    /** @description Documents a visitor may download; the others are read on the web. */
    public const PUBLIC_SLUGS = ['tos'];

    /** @description Words of the PDF; any other language uses the English ones. */
    private const TEXTS = [
        'cz' => [
            'gdpr' => 'Zásady ochrany osobních údajů', 'tos' => 'Obchodní podmínky', 'cookies' => 'Zásady používání cookies',
            'accessibility' => 'Prohlášení o přístupnosti', 'version' => 'Verze', 'effective' => 'platí od', 'page' => 'strana', 'day' => 'j. n. Y',
        ],
        'en' => [
            'gdpr' => 'Privacy Policy', 'tos' => 'Terms and Conditions', 'cookies' => 'Cookie Policy',
            'accessibility' => 'Accessibility statement', 'version' => 'Version', 'effective' => 'effective from', 'page' => 'page', 'day' => 'd/m/Y',
        ],
    ];

    /**
     * @description The version as a file to download.
     * @param DocumentVersion $version
     * @return Response application/pdf, e.g. "obchodni-podminky-v2-cz.pdf".
     */
    public static function download(DocumentVersion $version): Response
    {
        return response(self::render($version), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="' . self::fileName($version) . '"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @description Name of the file - ASCII only, without the characters a system refuses.
     * @param DocumentVersion $version
     * @return string
     */
    public static function fileName(DocumentVersion $version): string
    {
        return (Str::slug(self::title($version)) ?: 'document') . "-v{$version->version}-{$version->lang}.pdf";
    }

    /**
     * @description Content of the PDF.
     * @param DocumentVersion $version
     * @return string
     */
    public static function render(DocumentVersion $version): string
    {
        $texts = self::texts($version->lang);
        $title = self::title($version);
        $state = "{$texts['version']} {$version->version}, {$texts['effective']} {$version->effective_from->format($texts['day'])}";
        File::ensureDirectoryExists($cache = storage_path('framework/cache/pdf'));
        $pdf = new Dompdf(new Options([
            'isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'isFontSubsettingEnabled' => true,
            'chroot' => base_path('vendor/dompdf/dompdf'), 'fontCache' => $cache, 'tempDir' => sys_get_temp_dir(), 'defaultPaperSize' => 'a4',
        ]));
        $pdf->loadHtml(view('pdf.legal-document', [
            'title' => $title, 'state' => $state, 'company' => self::company($version), 'numbered' => $version->auto_numbering,
            'htmlLang' => $version->lang === 'cz' ? 'cs' : $version->lang,
            'sections' => array_map(fn (array $s) => ['heading' => (string) ($s['heading'] ?? ''), 'blocks' => LegalText::blocks((string) ($s['content'] ?? ''))], array_values($version->sections ?? [])),
            'inline' => self::inline(...),
        ])->render(), 'UTF-8');
        $pdf->addInfo('Title', $title);
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $canvas->page_text(48, $canvas->get_height() - 32, "{$title}   {$state}   {$texts['page']} {PAGE_NUM} / {PAGE_COUNT}",
            $pdf->getFontMetrics()->getFont('DejaVu Sans'), 7, [0.4, 0.4, 0.4]);

        return (string) $pdf->output();
    }

    /**
     * @description Lines of a block as HTML: the texts escaped, the links with a full address.
     * @param list<list<array{text: string, href: string|null}>> $lines
     * @return HtmlString
     */
    private static function inline(array $lines): HtmlString
    {
        $part = fn (array $p) => $p['href'] === null ? e($p['text'])
            : '<a href="' . e(str_starts_with($p['href'], '/') ? PublicUrl::to($p['href'], null) : $p['href']) . '">' . e($p['text']) . '</a>';

        return new HtmlString(implode('<br>', array_map(fn (array $line) => implode('', array_map($part, $line)), $lines)));
    }

    /**
     * @description Name of the document in the language of the version (else the title of its type).
     * @param DocumentVersion $version
     * @return string
     */
    private static function title(DocumentVersion $version): string
    {
        $type = $version->documentType;

        return self::texts($version->lang)[$type?->slug] ?? (string) $type?->title;
    }

    /**
     * @description Company for the head: only when the archived wording names it - after a change of the profile an old
     *   version must not carry a company that did not publish it.
     * @param DocumentVersion $version
     * @return string|null
     */
    private static function company(DocumentVersion $version): ?string
    {
        $name = trim((string) SiteSetting::query()->value('company_name'));
        $wording = implode("\n", array_map(fn (array $s) => (string) ($s['content'] ?? ''), $version->sections ?? []));

        return $name !== '' && str_contains($wording, $name) ? $name : null;
    }

    /**
     * @description Words for a language.
     * @param string $lang
     * @return array<string, string>
     */
    private static function texts(string $lang): array
    {
        return self::TEXTS[$lang] ?? self::TEXTS['en'];
    }
}
