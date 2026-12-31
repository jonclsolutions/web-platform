<?php

/**
 * @file LegalDocumentPdfTest.php
 * @path api/tests/Integration/LegalDocumentPdfTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description PDF of the published legal documents: the administration gets any version, a visitor only the terms in
 *   force; the light formatting of the texts and the company in the head.
 * @dependencies TestCase (SQLite), LegalDocumentPdf, LegalText, LegalDocuments.
 */

namespace Tests\Integration;

use App\Models\Legal\DocumentSection;
use App\Models\Legal\DocumentType;
use App\Models\Legal\DocumentVersion;
use App\Models\Legal\SiteSetting;
use App\Support\Legal\LegalDocumentPdf;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\LegalText;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * @description /api/legal/document-versions/{id}/pdf, /api/public/legal/{slug}/pdf.
 */
class LegalDocumentPdfTest extends TestCase
{
    /**
     * @description Own storage - the fonts of the PDF never land in the real one.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $storage = sys_get_temp_dir() . '/jsw-legal-pdf-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($storage . '/framework/views');
        $this->app->useStoragePath($storage);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($storage));
    }

    /**
     * @description Publishes a one-section document valid from today.
     * @param string $slug
     * @param string $content
     * @param string $lang
     * @return DocumentVersion
     */
    private function published(string $slug, string $content, string $lang = 'cz'): DocumentVersion
    {
        $type = DocumentType::firstOrCreate(['slug' => $slug], ['title' => strtoupper($slug)]);
        DocumentSection::updateOrCreate(['document_type_id' => $type->id, 'position' => 1, 'lang' => $lang], ['heading' => 'Kdo jsme', 'content' => $content]);

        return LegalDocuments::publish($type->id, $lang, now()->toDateString(), null);
    }

    /**
     * @description The administration saves any published version with the permission to view.
     * @input terms cz version 1 and 2; a user without / with core-legal-documents-view; an unknown version.
     * @output 403; both versions as application/pdf named by document, version and language; 404.
     */
    public function test_administration_downloads_every_version(): void
    {
        $first = $this->published('tos', 'První znění');
        $second = $this->published('tos', 'Druhé znění');
        $this->signIn($this->userWith([]));
        $this->getJson("/api/legal/document-versions/{$first->id}/pdf")->assertForbidden();

        $this->signIn($this->userWith(['core-legal-documents-view']));
        foreach ([[$first, 'obchodni-podminky-v1-cz.pdf'], [$second, 'obchodni-podminky-v2-cz.pdf']] as [$version, $name]) {
            $response = $this->get("/api/legal/document-versions/{$version->id}/pdf")->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', "attachment; filename=\"{$name}\"");
            $this->assertStringStartsWith('%PDF-', $response->getContent());
        }
        $this->getJson('/api/legal/document-versions/999999/pdf')->assertNotFound();
    }

    /**
     * @description A visitor gets the terms he sees on the web (his language, else Czech), no other document.
     * @input terms cz only, privacy policy cz; languages cz, en, a wrong one; before anything is published.
     * @output 404 before; the Czech file for all three; 404 for gdpr.
     */
    public function test_visitor_downloads_only_the_terms(): void
    {
        $this->getJson('/api/public/legal/tos/pdf')->assertNotFound();
        $this->published('tos', 'Znění');
        $this->published('gdpr', 'Znění');
        foreach (['cz', 'en', '../x'] as $lang) {
            $this->get('/api/public/legal/tos/pdf?lang=' . urlencode($lang))->assertOk()
                ->assertHeader('Content-Disposition', 'attachment; filename="obchodni-podminky-v1-cz.pdf"');
        }
        $this->getJson('/api/public/legal/gdpr/pdf')->assertNotFound();
    }

    /**
     * @description The page: escaped texts, lists and links; the company only when the wording names it.
     * @input company Acme; a wording with Acme, an ampersand, a list and links; a wording of another company.
     * @output the head with Acme, `&` escaped, li and a with an absolute address; no Acme in the other one.
     */
    public function test_page_of_the_pdf(): void
    {
        SiteSetting::forceCreate(['company_name' => 'Acme s.r.o.', 'contact_email' => 'a@acme.cz']);
        config(['app.frontend_url' => 'https://example.com']);
        $html = '';
        view()->composer('pdf.legal-document', function ($view) use (&$html) {
            static $drawing = false;
            if (!$drawing) {
                $drawing = true;
                $html = view('pdf.legal-document', $view->getData())->render();
                $drawing = false;
            }
        });

        LegalDocumentPdf::render($this->published('tos', "Acme s.r.o. Novák & syn\n\n- [Soukromí](/privacy-policy)\n- další"));
        $this->assertStringContainsString('Acme s.r.o.<br>', $html);
        $this->assertStringContainsString('Novák &amp; syn', $html);
        $this->assertStringContainsString('<li><a href="https://example.com/privacy-policy">Soukromí</a></li>', $html);
        $this->assertStringContainsString('1. Kdo jsme', $html);

        LegalDocumentPdf::render($this->published('tos', 'Jiná firma a.s.'));
        $this->assertStringNotContainsString('Acme', $html);
    }

    /**
     * @description The same formatting as the web page (legal-text.ts).
     * @input a paragraph of two lines, a list, a bare address with a full stop, a javascript: link.
     * @output p with 2 lines, ul with 2 items, the address without the full stop, the script as text.
     */
    public function test_light_formatting(): void
    {
        $blocks = LegalText::blocks("Řádek jedna\r\nřádek dva\n\n- položka\n• https://coi.gov.cz.\n\n[x](javascript:alert(1))");
        $this->assertSame(['p', 'ul', 'p'], array_column($blocks, 'kind'));
        $this->assertCount(2, $blocks[0]['lines']);
        $this->assertSame([['text' => 'https://coi.gov.cz', 'href' => 'https://coi.gov.cz'], ['text' => '.', 'href' => null]], $blocks[1]['lines'][1]);
        $this->assertSame([['text' => '[x](javascript:alert(1))', 'href' => null]], $blocks[2]['lines'][0]);
    }
}
