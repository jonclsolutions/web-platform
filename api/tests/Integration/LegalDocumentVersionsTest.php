<?php

/**
 * @file LegalDocumentVersionsTest.php
 * @path api/tests/Integration/LegalDocumentVersionsTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Publishing of the legal documents: the state of a document and language (preview
 *   with the company profile filled in, placeholders without a value, draft changed, archive),
 *   publishing and its refusals, the archived wording, permissions, the completeness of a language,
 *   the menu dot and the migration of the existing texts to version 1.
 * @dependencies TestCase (SQLite), LegalDocuments, DocumentVersion, SiteSetting.
 */

namespace Tests\Integration;

use App\Models\Legal\DocumentSection;
use App\Models\Legal\DocumentType;
use App\Models\Legal\DocumentVersion;
use App\Models\Legal\SiteSetting;
use App\Support\I18n\LanguageCompleteness;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\LegalDocumentsMissing;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * @description /api/legal/documents/{type}/status|publish, /api/legal/document-versions/{id}.
 */
class LegalDocumentVersionsTest extends TestCase
{
    /** @var string[] Permissions to view and publish. */
    private const EDIT = ['core-legal-documents-view', 'core-legal-documents-update'];

    /**
     * @description A document type with Czech draft sections.
     * @param string $slug
     * @param list<array{0: string, 1: string}> $sections [heading, content]
     * @return DocumentType
     */
    private function document(string $slug, array $sections, string $lang = 'cz'): DocumentType
    {
        $type = DocumentType::firstOrCreate(['slug' => $slug], ['title' => strtoupper($slug)]);
        foreach ($sections as $i => [$heading, $content]) {
            DocumentSection::create(['document_type_id' => $type->id, 'position' => $i + 1, 'heading' => $heading, 'content' => $content, 'lang' => $lang]);
        }

        return $type;
    }

    /**
     * @description Status before publishing: the preview fills the placeholders of the company
     *   profile (a switched-off field and the ones the profile does not keep stay and are listed),
     *   nothing published, the draft changed. Publishing is refused while a placeholder has no
     *   value, then succeeds; status shows the current version and the archive; the same text for
     *   the same day is refused, a past day too; an empty draft too.
     * @input company Acme s.r.o., ICO 123, VAT ID hidden; gdpr cz: "[Company name], IČO [Company
     *   ID], DIČ [VAT ID], hosting [Hosting provider]", "[Effective date] [masked]".
     * @output preview "Acme s.r.o., IČO 123, DIČ [VAT ID], hosting [Hosting provider]"; unresolved
     *   [VAT ID, Hosting provider]; 422 placeholders; after the text fix 201 version 1 by the user,
     *   effective today, "[Effective date]" = today, "[masked]" kept; status current v1,
     *   draft_changed false, versions [1]; again 422 unchanged; yesterday 422 past; tos empty 422.
     */
    public function test_publish_fills_the_company_profile(): void
    {
        SiteSetting::forceCreate(['company_name' => 'Acme s.r.o.', 'contact_email' => 'a@acme.cz', 'ico' => '123', 'dic' => 'CZ123', 'hidden_fields' => ['dic']]);
        $gdpr = $this->document('gdpr', [['Controller', '[Company name], IČO [Company ID], DIČ [VAT ID], hosting [Hosting provider]'], ['Validity', '[Effective date] [masked]']]);
        DocumentType::create(['slug' => 'tos', 'title' => 'TOS']);
        $user = $this->userWith(self::EDIT);
        $this->signIn($user);

        $status = $this->getJson("/api/legal/documents/{$gdpr->id}/status?lang=cz")->assertOk();
        $status->assertJsonPath('data.preview.0.content', 'Acme s.r.o., IČO 123, DIČ [VAT ID], hosting [Hosting provider]')
            ->assertJsonPath('data.unresolved', ['VAT ID', 'Hosting provider'])
            ->assertJsonPath('data.current', null)->assertJsonPath('data.draft_changed', true)->assertJsonPath('data.versions', []);

        $today = now()->setTimezone(config('app.display_timezone'))->toDateString();
        $this->postJson("/api/legal/documents/{$gdpr->id}/publish", ['lang' => 'cz', 'effective_from' => $today])
            ->assertStatus(422)->assertJsonPath('code', 'placeholders')->assertJsonPath('placeholders', ['VAT ID', 'Hosting provider']);
        DocumentSection::where('heading', 'Controller')->first()->update(['content' => '[Company name], IČO [Company ID], hosting Example Cloud']);

        $this->postJson("/api/legal/documents/{$gdpr->id}/publish", ['lang' => 'cz', 'effective_from' => $today])->assertCreated()
            ->assertJsonPath('data.version', 1)->assertJsonPath('data.effective_from', $today)->assertJsonPath('data.published_by', $user->full_name);
        $version = DocumentVersion::firstOrFail();
        $this->assertSame([['heading' => 'Controller', 'content' => 'Acme s.r.o., IČO 123, hosting Example Cloud'], ['heading' => 'Validity', 'content' => now()->setTimezone(config('app.display_timezone'))->format('d.m.Y') . ' [masked]']], $version->sections);
        $this->assertSame(LegalDocuments::hash($version->sections), $version->hash);
        $this->assertCoreLog('create', "Published gdpr (cz) version 1, effective from {$today}");

        $this->getJson("/api/legal/documents/{$gdpr->id}/status?lang=cz")->assertJsonPath('data.current.version', 1)
            ->assertJsonPath('data.draft_changed', false)->assertJsonPath('data.versions.*.version', [1])->assertJsonPath('data.upcoming', null);
        $this->postJson("/api/legal/documents/{$gdpr->id}/publish", ['lang' => 'cz', 'effective_from' => $today])->assertStatus(422)->assertJsonPath('code', 'unchanged');
        $this->postJson("/api/legal/documents/{$gdpr->id}/publish", ['lang' => 'cz', 'effective_from' => now()->subDay()->setTimezone(config('app.display_timezone'))->toDateString()])->assertStatus(422)->assertJsonPath('code', 'past');
        $tos = DocumentType::where('slug', 'tos')->value('id');
        $this->postJson("/api/legal/documents/{$tos}/publish", ['lang' => 'cz', 'effective_from' => $today])->assertStatus(422)->assertJsonPath('code', 'empty');
        $this->postJson("/api/legal/documents/{$tos}/publish", ['lang' => 'czech', 'effective_from' => '29.11.2026'])->assertStatus(422)->assertJsonValidationErrors(['lang', 'effective_from']);
    }

    /**
     * @description A version for a later day: it is "upcoming", the current one stays for the
     *   visitors until that day; the archive keeps both and returns the full wording of each.
     *   Only a viewer may read, only an editor publish.
     * @input gdpr cz v1 today; draft changed, v2 for in 3 days; GET version 1; a viewer; nobody.
     * @output status current v1, upcoming v2, versions [2, 1], today of the installation; version 1 wording 'Old'; in 3 days
     *   current v2; the viewer: status 200, publish 403; no permission: 403.
     */
    public function test_upcoming_version_and_archive(): void
    {
        $gdpr = $this->document('gdpr', [['Intro', 'Old']]);
        $v1 = LegalDocuments::publish($gdpr->id, 'cz', now()->setTimezone(config('app.display_timezone'))->toDateString(), null);
        DocumentSection::first()->update(['content' => 'New']);
        $this->signIn($this->userWith(self::EDIT));
        $this->postJson("/api/legal/documents/{$gdpr->id}/publish", ['lang' => 'cz', 'effective_from' => now()->addDays(3)->setTimezone(config('app.display_timezone'))->toDateString()])->assertCreated();

        $this->getJson("/api/legal/documents/{$gdpr->id}/status?lang=cz")->assertJsonPath('data.current.version', 1)
            ->assertJsonPath('data.upcoming.version', 2)->assertJsonPath('data.versions.*.version', [2, 1])
            // the first day a version may apply from - the day of the installation (audit U8)
            ->assertJsonPath('data.today', now()->setTimezone(config('app.display_timezone'))->toDateString());
        $this->getJson("/api/legal/document-versions/{$v1->id}")->assertOk()->assertJsonPath('data.sections.0.content', 'Old')->assertJsonPath('data.version', 1);
        $this->travel(3)->days();
        $this->getJson("/api/legal/documents/{$gdpr->id}/status?lang=cz")->assertJsonPath('data.current.version', 2)->assertJsonPath('data.upcoming', null);

        $this->signIn($this->userWith(['core-legal-documents-view']));
        $this->getJson("/api/legal/documents/{$gdpr->id}/status?lang=cz")->assertOk();
        $this->postJson("/api/legal/documents/{$gdpr->id}/publish", ['lang' => 'cz', 'effective_from' => now()->setTimezone(config('app.display_timezone'))->toDateString()])->assertStatus(403);
        $this->signIn($this->userWith([]));
        $this->getJson("/api/legal/documents/{$gdpr->id}/status?lang=cz")->assertStatus(403);
        $this->getJson("/api/legal/document-versions/{$v1->id}")->assertStatus(403);
    }

    /**
     * @description A language lacks the legal documents without a version applying today: the
     *   completeness of a language (switching it on) lists them, the menu counts them for the
     *   switched-on languages.
     * @input gdpr + tos; gdpr published in en; tos only a draft in en.
     * @output en: legal_documents 1; de: 2; byLanguage(['en', 'de']) = {en: 1, de: 2}; after tos
     *   is published in en: en complete in this part.
     */
    public function test_language_completeness_counts_unpublished_documents(): void
    {
        $gdpr = $this->document('gdpr', [['A', 'a']], 'en');
        $tos = $this->document('tos', [['B', 'b']], 'en');
        LegalDocuments::publish($gdpr->id, 'en', now()->setTimezone(config('app.display_timezone'))->toDateString(), null);

        $this->assertSame(1, LanguageCompleteness::missing('web', 'en')['legal_documents'] ?? 0);
        $this->assertSame(2, LegalDocumentsMissing::forLanguage('de'));
        $this->assertSame(['en' => 1, 'de' => 2], LegalDocumentsMissing::byLanguage(['en', 'de']));
        LegalDocuments::publish($tos->id, 'en', now()->setTimezone(config('app.display_timezone'))->toDateString(), null);
        $this->assertArrayNotHasKey('legal_documents', LanguageCompleteness::missing('web', 'en'));
    }

    /**
     * @description The accessibility statement: nobody has to publish it, so it is never reported as missing; its template cannot be
     *   published until the operator writes how the e-shop was checked and what does not work.
     * @input The Czech template of the seeder; published; both placeholders replaced.
     * @output Nothing missing; 422 with the two placeholders; 201.
     */
    public function test_accessibility_statement(): void
    {
        SiteSetting::forceCreate(['company_name' => 'Acme s.r.o.', 'contact_email' => 'a@acme.cz', 'ico' => '123', 'address' => 'Main 1']);
        config(['app.frontend_url' => 'https://shop.example']);
        $statement = $this->document('accessibility', (require database_path('seeders/data/accessibility_sections.php'))['cz']);
        $this->signIn($this->userWith(self::EDIT));
        $publish = fn () => $this->postJson("/api/legal/documents/{$statement->id}/publish", ['lang' => 'cz', 'effective_from' => now()->setTimezone(config('app.display_timezone'))->toDateString()]);

        $this->assertSame([], LegalDocumentsMissing::byLanguage(['cz', 'en']));
        $publish()->assertStatus(422)->assertJsonPath('placeholders', ['Accessibility check', 'Known accessibility limitations']);
        DocumentSection::where('content', 'like', '%[Accessibility check]%')->sole()->update(['content' => 'Checked on 1. 12. 2026. No known limitations.']);
        $publish()->assertCreated();
    }

    /**
     * @description The migration of the existing texts: shared positions become distinct, every
     *   document and language becomes version 1 exactly as visitors saw it (numbered headings,
     *   auto_numbering false, from the day of the last change, the hash the e-shop orders keep),
     *   the drafts lose the numbers of their headings and positions become unique; a second run
     *   changes nothing.
     * @input the table and index dropped; gdpr cz "1. Intro" (pos 0, changed 2026-05-01),
     *   "2. Rights" (pos 0, changed 2026-06-15); gdpr en "Intro".
     * @output positions 1, 2; versions cz 1 (2026-06-15, sections with "1. Intro") and en 1;
     *   drafts "Intro", "Rights"; a duplicate position refused; second run: still 2 versions.
     */
    public function test_migration_publishes_the_existing_texts(): void
    {
        Schema::drop('document_versions');
        Schema::table('document_sections', fn (Blueprint $t) => $t->dropUnique('document_sections_type_lang_position_unique'));
        $type = DocumentType::create(['slug' => 'gdpr', 'title' => 'GDPR']);
        DB::table('document_sections')->insert([
            ['document_type_id' => $type->id, 'position' => 0, 'heading' => '1. Intro', 'content' => 'A', 'lang' => 'cz', 'created_at' => '2026-05-01 10:00:00', 'updated_at' => '2026-05-01 10:00:00'],
            ['document_type_id' => $type->id, 'position' => 0, 'heading' => '2. Rights', 'content' => 'B', 'lang' => 'cz', 'created_at' => '2026-06-15 10:00:00', 'updated_at' => '2026-06-15 10:00:00'],
            ['document_type_id' => $type->id, 'position' => 1, 'heading' => 'Intro', 'content' => 'C', 'lang' => 'en', 'created_at' => '2026-06-01 10:00:00', 'updated_at' => '2026-06-01 10:00:00'],
        ]);

        $migration = require base_path('database/migrations/2026_11_30_000004_legal_document_versions.php');
        $migration->up();

        $this->assertSame([1 => 'Intro', 2 => 'Rights'], DocumentSection::where('lang', 'cz')->orderBy('position')->pluck('heading', 'position')->all());
        $cz = DocumentVersion::where('lang', 'cz')->firstOrFail();
        $this->assertSame([1, '2026-06-15', false], [$cz->version, $cz->effective_from->toDateString(), $cz->auto_numbering]);
        $this->assertSame([['heading' => '1. Intro', 'content' => 'A'], ['heading' => '2. Rights', 'content' => 'B']], $cz->sections);
        $this->assertSame(hash('sha256', json_encode([['1. Intro', 'A'], ['2. Rights', 'B']], JSON_UNESCAPED_UNICODE)), $cz->hash);
        $this->assertTrue(LegalDocuments::draftChanged($type->id, 'cz'));
        $this->assertSame(1, DocumentVersion::where('lang', 'en')->count());

        $migration->up();
        $this->assertSame(2, DocumentVersion::count());
        $this->expectException(\Illuminate\Database\QueryException::class);
        DocumentSection::create(['document_type_id' => $type->id, 'position' => 1, 'heading' => 'X', 'content' => 'x', 'lang' => 'cz']);
    }
}
