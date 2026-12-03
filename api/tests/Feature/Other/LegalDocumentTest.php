<?php

/**
 * @file LegalDocumentTest.php
 * @path api/tests/Feature/Other/LegalDocumentTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the legal documents (DocumentTypeController,
 *   DocumentSectionController): document types, section administration per type and
 *   language, the public document with language fallback.
 * @dependencies
 * - Tests\TestCase.
 */

namespace Tests\Feature\Other;

use App\Models\Legal\DocumentSection;
use App\Models\Legal\DocumentType;
use App\Support\Legal\LegalDocuments;
use Tests\TestCase;

/**
 * @description /api/legal/document-types, /api/legal/document-sections, GET /api/public/legal/{slug}.
 */
class LegalDocumentTest extends TestCase
{
    /** @var string[] All legal document permissions. */
    private const ALL = ['core-legal-documents-view', 'core-legal-documents-create', 'core-legal-documents-update', 'core-legal-documents-delete'];

    /**
     * @description Creates a document type.
     * @param string $slug Slug (gdpr, tos, cookies).
     * @return DocumentType
     */
    private function type(string $slug = 'gdpr'): DocumentType
    {
        return DocumentType::create(['slug' => $slug, 'title' => strtoupper($slug) . ' policy']);
    }

    /**
     * @description Creates a section.
     * @param DocumentType $type Owner type.
     * @param array<string, mixed> $attributes Column overrides.
     * @return DocumentSection
     */
    private function section(DocumentType $type, array $attributes = []): DocumentSection
    {
        return DocumentSection::create(array_merge(['document_type_id' => $type->id, 'position' => 1, 'heading' => 'Intro', 'content' => 'Text', 'lang' => 'cz'], $attributes));
    }

    /**
     * @description Document types (permission, by id) and the section list filtered by type
     *   and language, ordered by position.
     * @input Types gdpr, tos; gdpr sections cz pos 2 / cz pos 1 / en; tos section.
     * @output 403; types [gdpr, tos] with id/slug/title; gdpr+cz → positions [1, 2]; all 4 unfiltered.
     */
    public function test_types_and_section_list(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/legal/document-types')->assertStatus(403);
        $this->getJson('/api/legal/document-sections')->assertStatus(403);

        $this->signIn($this->userWith(['core-legal-documents-view']));
        $gdpr = $this->type();
        $tos = $this->type('tos');
        $second = $this->section($gdpr, ['position' => 2]);
        $first = $this->section($gdpr, ['position' => 1]);
        $this->section($gdpr, ['lang' => 'en']);
        $this->section($tos);

        $this->getJson('/api/legal/document-types')->assertOk()->assertExactJson(['data' => [
            ['id' => $gdpr->id, 'slug' => 'gdpr', 'title' => 'GDPR policy'],
            ['id' => $tos->id, 'slug' => 'tos', 'title' => 'TOS policy'],
        ]]);
        $this->getJson("/api/legal/document-sections?document_type_id={$gdpr->id}&lang=cz")->assertOk()->assertJsonPath('data.*.id', [$first->id, $second->id]);
        $this->getJson('/api/legal/document-sections')->assertJsonCount(4, 'data');
    }

    /**
     * @description Section CRUD of the draft: a new section goes to the end unless a free position
     *   is given (a taken one is refused), the heading is required, a change cannot move the
     *   section to another language / position, a change of a section changed meanwhile by
     *   somebody else is refused (409) unless overwritten, deleting removes the position in every
     *   language and closes the gap; database errors answer 500 and are logged.
     * @input gdpr: en section at 3; another without a position; position 3 again; update with a
     *   stale / the current / no version; cz + en sections at 1-3, delete 2.
     * @output positions 3, 4; 422 position; 422 heading/content; 409 with the current section,
     *   200; positions 1, 2 in both languages (old 3 → 2); 500 answers and error log.
     */
    public function test_section_crud(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $type = $this->type();

        $id = $this->postJson('/api/legal/document-sections', ['document_type_id' => $type->id, 'heading' => 'Cookies', 'content' => 'We use…', 'lang' => 'en', 'position' => 3])
            ->assertCreated()->assertJsonPath('data.heading', 'Cookies')->assertJsonPath('data.position', 3)->json('data.id');
        $this->assertCoreLog('create', 'Created section 3: Cookies (en)');
        $this->postJson('/api/legal/document-sections', ['document_type_id' => $type->id, 'heading' => 'End', 'content' => 'x', 'lang' => 'en'])
            ->assertCreated()->assertJsonPath('data.position', 4);
        $this->postJson('/api/legal/document-sections', ['document_type_id' => $type->id, 'heading' => 'Taken', 'content' => 'x', 'lang' => 'en', 'position' => 3])
            ->assertStatus(422)->assertJsonValidationErrors(['position']);
        $this->postJson('/api/legal/document-sections', ['document_type_id' => 999, 'lang' => 'cz'])->assertStatus(422)->assertJsonValidationErrors(['document_type_id', 'content', 'heading']);

        $this->getJson("/api/legal/document-sections/{$id}")->assertOk()->assertJsonPath('data.content', 'We use…');
        $this->getJson('/api/legal/document-sections/999')->assertStatus(404);
        $version = $this->getJson("/api/legal/document-sections/{$id}")->json('data.updated_at');
        $this->travel(5)->seconds();
        $this->putJson("/api/legal/document-sections/{$id}", ['heading' => 'Cookie policy', 'lang' => 'cz', 'position' => 9, 'expected_updated_at' => $version])
            ->assertOk()->assertJsonPath('data.heading', 'Cookie policy')->assertJsonPath('data.position', 3)->assertJsonPath('data.lang', 'en');
        $this->assertCoreLog('update', 'Updated section 3: Cookie policy (en)');
        $this->putJson("/api/legal/document-sections/{$id}", ['content' => 'Stale', 'expected_updated_at' => $version])
            ->assertStatus(409)->assertJsonPath('data.content', 'We use…');
        $this->putJson("/api/legal/document-sections/{$id}", ['content' => 'Overwrite'])->assertOk()->assertJsonPath('data.content', 'Overwrite');
        $this->putJson("/api/legal/document-sections/{$id}", ['heading' => ''])->assertStatus(422);
        $this->putJson('/api/legal/document-sections/999', ['heading' => 'x'])->assertStatus(404);
        $this->deleteJson('/api/legal/document-sections/999')->assertStatus(404);

        $tos = $this->type('tos');
        foreach (['cz', 'en'] as $lang) {
            foreach ([1, 2, 3] as $pos) {
                $this->section($tos, ['lang' => $lang, 'position' => $pos, 'heading' => "{$lang}{$pos}"]);
            }
        }
        $second = DocumentSection::where('document_type_id', $tos->id)->where('lang', 'cz')->where('position', 2)->value('id');
        $this->deleteJson("/api/legal/document-sections/{$second}")->assertNoContent();
        foreach (['cz', 'en'] as $lang) {
            $this->assertSame([1 => "{$lang}1", 2 => "{$lang}3"], DocumentSection::where('document_type_id', $tos->id)->where('lang', $lang)->orderBy('position')->pluck('heading', 'position')->all());
        }
        $this->assertCoreLog('delete', 'Deleted section 2: cz2 (2 language(s))');

        $other = $this->section($type, ['position' => 1]);
        $this->failOn('document_sections', 'UPDATE');
        $this->putJson("/api/legal/document-sections/{$other->id}", ['heading' => 'Boom'])->assertStatus(500)->assertExactJson(['message' => 'Update failed.']);
        $this->failOn('document_sections', 'DELETE');
        $this->deleteJson("/api/legal/document-sections/{$other->id}")->assertStatus(500)->assertExactJson(['message' => 'Error deleting section.']);
        $this->failOn('document_sections', 'INSERT');
        $this->postJson('/api/legal/document-sections', ['document_type_id' => $type->id, 'heading' => 'x', 'content' => 'x', 'lang' => 'cz'])->assertStatus(500)->assertExactJson(['message' => 'Error creating section.']);
        $this->assertCoreLog('error', 'Error creating section');
    }

    /**
     * @description Moving a section swaps it with the neighbouring position of the document in
     *   every language (a language missing the neighbour just moves); the edges are refused.
     * @input gdpr cz 1, 2, 3; en 1, 3 (2 not translated); move cz 3 up; move cz 1 up.
     * @output cz [1, 3, 2] by heading; en 3 → 2; 422 at the top; log "Moved section 3 to 2".
     */
    public function test_move_keeps_the_languages_paired(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $type = $this->type();
        foreach ([1, 2, 3] as $pos) {
            $this->section($type, ['position' => $pos, 'heading' => "cz{$pos}"]);
        }
        $this->section($type, ['position' => 1, 'heading' => 'en1', 'lang' => 'en']);
        $third = $this->section($type, ['position' => 3, 'heading' => 'en3', 'lang' => 'en']);
        $cz3 = DocumentSection::where('heading', 'cz3')->value('id');

        $this->postJson("/api/legal/document-sections/{$cz3}/move", ['direction' => 'up'])->assertOk()
            ->assertJsonPath('data.*.heading', ['cz1', 'cz3', 'cz2']);
        $this->assertSame(2, $third->fresh()->position);
        $this->assertCoreLog('update', 'Moved section 3 to 2: cz3 (all languages)');
        $first = DocumentSection::where('heading', 'cz1')->value('id');
        $this->postJson("/api/legal/document-sections/{$first}/move", ['direction' => 'up'])->assertStatus(422);
        $this->postJson("/api/legal/document-sections/{$first}/move", ['direction' => 'left'])->assertStatus(422);
        $this->signIn($this->userWith(['core-legal-documents-view']));
        $this->postJson("/api/legal/document-sections/{$first}/move", ['direction' => 'down'])->assertStatus(403);
    }

    /**
     * @description The public document is the published version that applies today: of the
     *   requested language, else Czech, else any language (`fallback_lang` says which), with its
     *   day as the last update and the sections numbered by the page (auto_numbering); a draft
     *   change is not visible before publishing, a version for a later day only from that day;
     *   nothing published / unknown slug 404.
     * @input gdpr: cz draft published (today), then changed; en published for tomorrow; tos only a
     *   draft.
     * @output cz → the published wording, last_update today, fallback null; en → cz wording with
     *   fallback_lang cz (tomorrow: the en one); tos 404 "not published"; nope 404.
     */
    public function test_public_document(): void
    {
        $gdpr = $this->type();
        $tos = $this->type('tos');
        $intro = $this->section($gdpr, ['heading' => 'Intro', 'content' => 'Published', 'position' => 1]);
        LegalDocuments::publish($gdpr->id, 'cz', now()->setTimezone(config('app.display_timezone'))->toDateString(), null);
        $intro->update(['content' => 'Draft only']);
        $this->section($gdpr, ['heading' => 'English', 'lang' => 'en', 'position' => 1]);
        LegalDocuments::publish($gdpr->id, 'en', now()->addDay()->setTimezone(config('app.display_timezone'))->toDateString(), null);
        $this->section($tos, ['position' => 1]);

        $this->getJson('/api/public/legal/gdpr?lang=cz')->assertOk()
            ->assertJsonPath('data.header_main', 'GDPR policy')->assertJsonPath('data.last_update_date', now()->setTimezone(config('app.display_timezone'))->format('d.m.Y'))
            ->assertJsonPath('data.footer_effective', 'This policy is effective from ' . now()->setTimezone(config('app.display_timezone'))->format('d.m.Y') . '.')
            ->assertJsonPath('data.sections.0.content', 'Published')->assertJsonPath('data.sections.0.position', 1)
            ->assertJsonPath('data.fallback_lang', null)->assertJsonPath('data.auto_numbering', true)->assertJsonPath('data.version', 1);
        $this->getJson('/api/public/legal/gdpr?lang=en')->assertOk()->assertJsonPath('data.fallback_lang', 'cz')->assertJsonPath('data.sections.0.heading', 'Intro');
        $this->getJson('/api/public/legal/gdpr')->assertJsonPath('data.lang', 'cz');
        $this->travel(1)->days();
        $this->getJson('/api/public/legal/gdpr?lang=en')->assertJsonPath('data.fallback_lang', null)->assertJsonPath('data.sections.0.heading', 'English');
        $this->getJson('/api/public/legal/tos')->assertStatus(404)->assertExactJson(['message' => 'Document not published.']);
        $this->getJson('/api/public/legal/nope')->assertStatus(404)->assertExactJson(['message' => 'Document not found.']);
    }

    /**
     * @description A document published only in another language than the requested one and
     *   Czech (e.g. the English templates published first) is shown in that language.
     * @input cookies: only en published; ?lang=cz; ?lang=xx (invalid → cz).
     * @output both: the en sections, fallback_lang en.
     */
    public function test_public_document_falls_back_to_any_language(): void
    {
        $cookies = $this->type('cookies');
        $this->section($cookies, ['heading' => 'Second', 'position' => 2, 'lang' => 'en']);
        $this->section($cookies, ['heading' => 'First', 'position' => 1, 'lang' => 'en']);
        LegalDocuments::publish($cookies->id, 'en', now()->setTimezone(config('app.display_timezone'))->toDateString(), null);

        $this->getJson('/api/public/legal/cookies?lang=cz')->assertOk()->assertJsonPath('data.sections.*.heading', ['First', 'Second'])->assertJsonPath('data.fallback_lang', 'en');
        $this->getJson('/api/public/legal/cookies?lang=xxx')->assertOk()->assertJsonPath('data.fallback_lang', 'en');
    }
}
