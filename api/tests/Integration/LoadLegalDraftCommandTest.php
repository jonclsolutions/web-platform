<?php

/**
 * @file LoadLegalDraftCommandTest.php
 * @path api/tests/Integration/LoadLegalDraftCommandTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description `php artisan legal:load-draft`: the prepared privacy policy becomes a draft, an existing draft is
 *   replaced only on request, published versions stay, and the prepared texts can be published.
 * @dependencies TestCase (SQLite), LoadLegalDraftCommand, LegalDocuments.
 */

namespace Tests\Integration;

use App\Console\Commands\LoadLegalDraftCommand;
use App\Models\Legal\DocumentSection;
use App\Models\Legal\DocumentType;
use App\Models\Legal\DocumentVersion;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\LegalPlaceholders;
use Tests\TestCase;

/**
 * @description legal:load-draft {document} {--replace}.
 */
class LoadLegalDraftCommandTest extends TestCase
{
    /**
     * @description Loads both languages, then leaves an edited draft alone until --replace; never publishes.
     * @input gdpr with a German draft; run; the Czech heading 1 edited; run again; run with --replace.
     * @output the same number of sections cz and en, positions from 1; the edit kept; the edit replaced; the German
     *   draft kept; no published version.
     */
    public function test_loads_drafts_and_replaces_only_on_request(): void
    {
        $type = DocumentType::firstOrCreate(['slug' => 'gdpr'], ['title' => 'GDPR']);
        DocumentSection::where('document_type_id', $type->id)->delete();
        DocumentSection::create(['document_type_id' => $type->id, 'position' => 1, 'heading' => 'DE', 'content' => 'Text', 'lang' => 'de']);
        $draft = fn (string $lang) => DocumentSection::where('document_type_id', $type->id)->where('lang', $lang)->orderBy('position');

        $this->artisan('legal:load-draft')->assertSuccessful();
        $this->assertSame(15, $draft('cz')->count());
        $this->assertSame(range(1, 15), $draft('en')->pluck('position')->map(fn ($p) => (int) $p)->all());

        $draft('cz')->first()->update(['heading' => 'Upraveno']);
        $this->artisan('legal:load-draft gdpr')->expectsOutputToContain('left as it is')->assertSuccessful();
        $this->assertSame('Upraveno', $draft('cz')->first()->heading);

        $this->artisan('legal:load-draft gdpr --replace')->assertSuccessful();
        $this->assertSame('Kdo jsme a jak nás kontaktovat', $draft('cz')->first()->heading);
        $this->assertSame(15, $draft('cz')->count());
        $this->assertSame(1, $draft('de')->count());
        $this->assertSame(0, DocumentVersion::where('document_type_id', $type->id)->count());
    }

    /**
     * @description An unknown document or a path instead of a name loads nothing.
     * @input "unknown", "../gdpr".
     * @output exit code 1 both times.
     */
    public function test_unknown_document_is_refused(): void
    {
        $this->artisan('legal:load-draft unknown')->assertFailed();
        $this->artisan('legal:load-draft ../gdpr')->assertFailed();
    }

    /**
     * @description The prepared texts fit the editor of the administration and wait only for facts of the company.
     * @input every resources/legal/jonclsolutions/*.md.
     * @output headings up to 255 and contents up to 20,000 characters, none empty; no HTML and no ** marks; the only
     *   placeholders are the ones the company profile fills in, the entry in the commercial register among them.
     */
    public function test_prepared_texts_are_publishable(): void
    {
        $counts = [];
        foreach (glob(resource_path('legal/jonclsolutions/*.md')) as $file) {
            $sections = LoadLegalDraftCommand::sections(file_get_contents($file));
            $counts[explode('.', basename($file))[0]][] = count($sections);
            foreach ($sections as $section) {
                $this->assertNotSame('', $section['heading']);
                $this->assertLessThanOrEqual(255, mb_strlen($section['heading']));
                $this->assertNotSame('', $section['content']);
                $this->assertLessThanOrEqual(20000, mb_strlen($section['content']));
                $this->assertDoesNotMatchRegularExpression('/\*\*|<[a-z!\/]/i', $section['content']);
            }
            foreach (LegalDocuments::unresolved($sections) as $name) {
                $this->assertTrue(isset(LegalPlaceholders::PROFILE_FIELDS[$name]) || in_array($name, ['Website', 'Effective date'], true), $name);
            }
            $this->assertContains('Commercial register entry', LegalDocuments::unresolved($sections));
        }
        // Czech and English have the same sections, so the translations pair
        $this->assertSame(['cookies' => [11, 11], 'gdpr' => [15, 15], 'tos' => [18, 18]], $counts);
    }
}
