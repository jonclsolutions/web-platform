<?php
/**
 * @file SurveyAdminTest.php
 * @path api/tests/Apps/Surveys/Feature/SurveyAdminTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The surveys of the administration (SurveyController): permissions, create and save
 *   the structure (upsert by id, jumps only forward, ids of another survey refused), the lock of a
 *   published survey, publishing with the list of the problems, close / reopen, duplicate, the new
 *   link, delete, the preview, the texts of one language as JSON (export / import), the list filter
 *   by the effective state, the log.
 * @dependencies Tests\TestCase, SurveysFixtures.
 */

namespace Tests\Apps\Surveys\Feature;

use App\Apps\Surveys\Models\Survey;
use App\Apps\Surveys\Models\SurveyLog;
use App\Apps\Surveys\Models\SurveyOption;
use App\Apps\Surveys\Models\SurveySection;
use Illuminate\Support\Carbon;
use Tests\Apps\Surveys\Support\SurveysFixtures;
use Tests\TestCase;

/**
 * @description /api/surveys/surveys….
 */
class SurveyAdminTest extends TestCase
{
    use SurveysFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.frontend_url' => 'https://example.cz']);
    }

    /**
     * @description 401 signed out, 403 without a permission; results-view reads, but never writes
     *   nor sees the secret link; manage does everything.
     * @input The endpoints as a guest, an account without permissions, a viewer of the results.
     * @output 401 / 403; viewer 200 for list / detail / preview, 403 for writes; no link_url.
     */
    public function test_permissions(): void
    {
        $survey = $this->draft();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/surveys/surveys')->assertStatus(401);

        $this->signIn($this->user());
        $this->getJson('/api/surveys/surveys')->assertStatus(403);

        $this->signIn($this->userWith(['surveys-results-view']));
        $this->getJson('/api/surveys/surveys')->assertOk()->assertJsonMissingPath('data.0.link_url');
        $this->getJson("/api/surveys/surveys/{$survey->id}")->assertOk();
        $this->getJson("/api/surveys/surveys/{$survey->id}/preview")->assertOk();
        $this->postJson('/api/surveys/surveys', ['title_i18n' => ['cz' => 'X']])->assertStatus(403);
        $this->putJson("/api/surveys/surveys/{$survey->id}", ['visibility' => 'public'])->assertStatus(403);
        $this->postJson("/api/surveys/surveys/{$survey->id}/publish")->assertStatus(403);
        $this->deleteJson("/api/surveys/surveys/{$survey->id}")->assertStatus(403);

        $this->manager();
        $this->getJson("/api/surveys/surveys/{$survey->id}")->assertOk()
            ->assertJsonPath('data.link_url', "https://example.cz/survey/link/{$survey->link_token}");
    }

    /**
     * @description Create makes a draft with a free slug; the structure is saved with its jumps;
     *   a second save keeps the ids that were sent and deletes the missing rows.
     * @input Create twice with the same title; save the structure; save again without section B.
     * @output Slugs "spokojenost-zakazniku" and "…-2"; 2 sections / 7 questions; the jump of "Ne"
     *   is the end; after the second save 1 section with the same ids.
     */
    public function test_create_and_save_structure(): void
    {
        $survey = $this->draft();
        $this->assertSame('spokojenost-zakazniku', $survey->slug);
        $this->assertSame('draft', $survey->status);
        $this->assertSame('link', $survey->visibility);
        $this->assertSame('Spokojenost zákazníků', $survey->title);
        $this->assertCount(2, $survey->sections);
        $this->assertCount(7, $this->questionIds($survey));
        $no = SurveyOption::findOrFail($this->optionId($survey, 'Ne'));
        $this->assertTrue($no->go_to_end);
        $this->assertTrue($survey->sections[1]->next_is_end);

        $second = $this->postJson('/api/surveys/surveys', ['title_i18n' => ['cz' => 'Spokojenost zákazníků']])->assertCreated();
        $this->assertSame('spokojenost-zakazniku-2', $second->json('data.slug'));
        // an address of the public pages is never a survey
        $this->assertSame('dotaznik-preview', $this->postJson('/api/surveys/surveys', ['title_i18n' => ['cz' => 'Preview']])->json('data.slug'));
        $this->putJson("/api/surveys/surveys/{$survey->id}", ['slug' => 'embed'])->assertStatus(422)->assertJsonValidationErrors('slug');

        // the admin shape back without section B: ids kept, B deleted
        $sections = $this->getJson("/api/surveys/surveys/{$survey->id}")->json('data.sections');
        $this->assertSame((string) $sections[0]['id'], $sections[0]['key']);
        $this->assertSame('end', $sections[0]['questions'][0]['options'][1]['go_to']);
        $firstQuestion = $sections[0]['questions'][0]['id'];
        $this->putJson("/api/surveys/surveys/{$survey->id}", ['sections' => [$sections[0]]])->assertOk()
            ->assertJsonCount(1, 'data.sections')
            ->assertJsonPath('data.sections.0.questions.0.id', $firstQuestion)
            ->assertJsonPath('data.questions_count', 3);
        $this->assertSame(1, SurveySection::where('survey_id', $survey->id)->count());
    }

    /**
     * @description A jump goes only forward; an id of another survey refuses the save.
     * @input A choice of section B jumping back to A; section B continuing to A; a question id of
     *   another survey.
     * @output 422 for each; the stored structure unchanged.
     */
    public function test_jumps_forward_and_foreign_ids(): void
    {
        $survey = $this->draft();
        $back = $this->structure();
        $back[1]['questions'][0]['type'] = 'single';
        $back[1]['questions'][0]['options'][0]['go_to'] = 'a';
        $this->putJson("/api/surveys/surveys/{$survey->id}", ['sections' => $back])->assertStatus(422)
            ->assertJsonValidationErrors('sections.1.questions.0.options.0.go_to');
        $loop = $this->structure();
        $loop[1]['next'] = 'a';
        $this->putJson("/api/surveys/surveys/{$survey->id}", ['sections' => $loop])->assertStatus(422)
            ->assertJsonValidationErrors('sections.1.next');

        $other = $this->draft();
        $foreign = $this->structure();
        $foreign[0]['questions'][0]['id'] = $this->questionIds($other)[0];
        $this->putJson("/api/surveys/surveys/{$survey->id}", ['sections' => $foreign])->assertStatus(422)
            ->assertJsonValidationErrors('sections');
        $this->assertCount(7, $this->questionIds($survey->fresh(['sections.questions'])));
    }

    /**
     * @description Publishing lists what is missing; a published survey refuses a change of its
     *   texts and questions (409) but takes its closing date and visibility.
     * @input Publish a draft without questions; publish the full one; save the sections; save the
     *   closing date and the visibility.
     * @output 422 SURVEY_INCOMPLETE with no_questions; 200 published; 409 SURVEY_LOCKED; 200.
     */
    public function test_publish_and_lock(): void
    {
        $this->manager();
        $empty = $this->postJson('/api/surveys/surveys', ['title_i18n' => ['cz' => 'Prázdný']])->json('data.id');
        $this->postJson("/api/surveys/surveys/{$empty}/publish")->assertStatus(422)
            ->assertJsonPath('error_code', 'SURVEY_INCOMPLETE')->assertJsonPath('problems', ['no_questions']);

        $noLabel = $this->structure();
        $noLabel[1]['questions'][0]['options'][1]['label_i18n'] = ['cz' => ''];
        $noLabel[0]['questions'][1]['scale_min'] = 1;
        $noLabel[0]['questions'][1]['scale_max'] = 2;
        $this->putJson("/api/surveys/surveys/{$empty}", ['sections' => $noLabel])->assertOk();
        $this->postJson("/api/surveys/surveys/{$empty}/publish")->assertStatus(422)->assertJsonPath('problems', ['option_label:2.1']);

        $survey = $this->published();
        $this->assertSame('published', $survey->status);
        $this->assertNotNull($survey->published_at);
        $this->putJson("/api/surveys/surveys/{$survey->id}", ['sections' => $this->structure()])->assertStatus(409)
            ->assertJsonPath('error_code', 'SURVEY_LOCKED');
        $this->putJson("/api/surveys/surveys/{$survey->id}", ['title_i18n' => ['cz' => 'Jiný']])->assertStatus(409);
        $this->putJson("/api/surveys/surveys/{$survey->id}", ['closes_at' => '2020-01-01T00:00:00Z'])->assertStatus(422);
        $this->putJson("/api/surveys/surveys/{$survey->id}", ['closes_at' => Carbon::now()->addWeek()->toIso8601String(), 'visibility' => 'link'])
            ->assertOk()->assertJsonPath('data.visibility', 'link')->assertJsonPath('data.public_url', null);
        $this->postJson("/api/surveys/surveys/{$survey->id}/publish")->assertStatus(409);
        $this->assertTrue(SurveyLog::where('event_type', 'survey_published')->where('affected_entity_id', $survey->id)->exists());
    }

    /**
     * @description Close, the list by the effective state (past the closing date = closed), reopen.
     * @input Close one survey; another one past its closing date; filter the list; reopen.
     * @output closed / published lists; reopen with a past date 422, without 200.
     */
    public function test_close_reopen_and_effective_state(): void
    {
        $open = $this->published();
        $expired = $this->published(['slug' => 'stary']);
        $expired->forceFill(['closes_at' => Carbon::now()->subDay()])->save();
        $draft = $this->draft();

        $this->getJson('/api/surveys/surveys?status=published')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $open->id);
        $this->getJson('/api/surveys/surveys?status=closed')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.effective_status', 'closed')->assertJsonPath('data.0.status', 'published');
        $this->getJson('/api/surveys/surveys?status=draft')->assertJsonPath('data.0.id', $draft->id);
        // the same through the filter builder (equal / not equal)
        $closed = urlencode(json_encode([['f' => 'status', 'o' => 'eq', 'v' => 'closed']]));
        $this->getJson("/api/surveys/surveys?conditions={$closed}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $expired->id);
        $notDraft = urlencode(json_encode([['f' => 'status', 'o' => 'ne', 'v' => 'draft']]));
        $this->getJson("/api/surveys/surveys?conditions={$notDraft}")->assertJsonCount(2, 'data');

        $this->postJson("/api/surveys/surveys/{$open->id}/close")->assertOk()->assertJsonPath('data.status', 'closed');
        $this->postJson("/api/surveys/surveys/{$draft->id}/close")->assertStatus(409);
        $this->postJson("/api/surveys/surveys/{$expired->id}/reopen")->assertStatus(422);
        $this->postJson("/api/surveys/surveys/{$expired->id}/reopen", ['closes_at' => null])->assertOk()
            ->assertJsonPath('data.effective_status', 'published');
        $this->postJson("/api/surveys/surveys/{$open->id}/reopen")->assertOk()->assertJsonPath('data.status', 'published');
    }

    /**
     * @description Duplicate: a draft with the same questions and jumps pointing to its own sections.
     * @input Duplicate a published survey.
     * @output 201 draft "… (2)", 7 questions, the jump of section B's "next" = end, no responses.
     */
    public function test_duplicate(): void
    {
        $survey = $this->published();
        $copy = $this->postJson("/api/surveys/surveys/{$survey->id}/duplicate")->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.title', 'Spokojenost zákazníků (2)')
            ->assertJsonPath('data.slug', 'spokojenost-zakazniku-2')
            ->assertJsonPath('data.questions_count', 7)
            ->assertJsonPath('data.responses_count', 0);
        // a copy of the copy is (3), never "(2) (2)" (UX audit B3)
        $this->postJson('/api/surveys/surveys/' . $copy->json('data.id') . '/duplicate')->assertCreated()
            ->assertJsonPath('data.title', 'Spokojenost zákazníků (3)');
        $sections = $copy->json('data.sections');
        $this->assertNotContains($sections[0]['id'], $survey->sections->pluck('id')->all());
        $this->assertSame('end', $sections[1]['next']);
        $this->assertSame('end', $sections[0]['questions'][0]['options'][1]['go_to']);
    }

    /**
     * @description A new secret link; delete with the responses; several at once.
     * @input Regenerate; delete one; bulk-delete one known and one unknown id.
     * @output Another token; rows gone; {deleted_count: 1, skipped_count: 1}.
     */
    public function test_link_and_delete(): void
    {
        $survey = $this->published();
        $old = $survey->link_token;
        $this->postJson("/api/surveys/surveys/{$survey->id}/link")->assertOk();
        $this->assertNotSame($old, $survey->fresh()->link_token);

        $this->deleteJson("/api/surveys/surveys/{$survey->id}")->assertOk();
        $this->assertNull(Survey::find($survey->id));
        $this->assertSame(0, SurveySection::where('survey_id', $survey->id)->count());

        $other = $this->draft();
        $this->postJson('/api/surveys/surveys/bulk-delete', ['ids' => [$other->id, 99999]])->assertOk()
            ->assertJsonPath('data.deleted_count', 1)->assertJsonPath('data.skipped_count', 1);

        // an open survey with responses: close it first (UX audit B11)
        $open = $this->published(['slug' => 'otevreny']);
        \App\Apps\Surveys\Models\SurveyResponse::create(['survey_id' => $open->id, 'lang' => 'cz']);
        $this->deleteJson("/api/surveys/surveys/{$open->id}")->assertStatus(409)->assertJsonPath('error_code', 'SURVEY_OPEN_WITH_RESPONSES');
        $this->postJson('/api/surveys/surveys/bulk-delete', ['ids' => [$open->id]])->assertJsonPath('data.skipped_count', 1);
        $this->postJson("/api/surveys/surveys/{$open->id}/close")->assertOk();
        $this->deleteJson("/api/surveys/surveys/{$open->id}")->assertOk();
    }

    /**
     * @description The preview is the public shape of any state, in a language (Czech fallback).
     * @input Preview a draft in English without English texts.
     * @output preview true, Czech title, 2 sections, the jump of "Ne" = end.
     */
    public function test_preview(): void
    {
        $survey = $this->draft();
        $this->getJson("/api/surveys/surveys/{$survey->id}/preview?lang=en")->assertOk()
            ->assertJsonPath('data.preview', true)
            ->assertJsonPath('data.title', 'Spokojenost zákazníků')
            ->assertJsonCount(2, 'data.sections')
            ->assertJsonPath('data.sections.0.questions.0.options.1.go_to', 'end')
            ->assertJsonPath('data.sections.0.questions.1.scale.max', 5);
    }

    /**
     * @description The texts of one language as JSON: the Czech export, translated, imported as
     *   English; a file of another survey refused; a published survey refused.
     * @input Export cz; translate two texts; import as en; import a changed id; publish and import.
     * @output The English texts stored; 422 for the foreign id; 409 after publishing.
     */
    public function test_texts_export_import(): void
    {
        $survey = $this->draft();
        $file = $this->getJson("/api/surveys/surveys/{$survey->id}/texts?lang=cz")->assertOk()->json();
        $this->assertSame('js-survey-texts', $file['format']);
        $this->assertSame('Používáte web?', $file['sections'][0]['questions'][0]['title']);
        $this->assertSame('Ano', $file['sections'][0]['questions'][0]['options'][0]['label']);

        $file['title'] = 'Customer satisfaction';
        $file['sections'][0]['questions'][0]['title'] = 'Do you use the web?';
        $file['sections'][0]['questions'][0]['options'][0]['label'] = 'Yes';
        $this->postJson("/api/surveys/surveys/{$survey->id}/texts", ['lang' => 'en', 'texts' => $file])->assertOk();
        $survey->refresh();
        $this->assertSame('Customer satisfaction', $survey->title_i18n['en']);
        $this->assertSame('Spokojenost zákazníků', $survey->title_i18n['cz']);
        $this->getJson("/api/surveys/surveys/{$survey->id}/preview?lang=en")
            ->assertJsonPath('data.sections.0.questions.0.title', 'Do you use the web?')
            ->assertJsonPath('data.sections.0.questions.0.options.0.label', 'Yes')
            ->assertJsonPath('data.sections.0.questions.0.options.1.label', 'Ne');

        $file['sections'][0]['questions'][0]['id'] = 999999;
        $this->postJson("/api/surveys/surveys/{$survey->id}/texts", ['lang' => 'en', 'texts' => $file])->assertStatus(422);
        $this->postJson("/api/surveys/surveys/{$survey->id}/texts", ['lang' => 'xx', 'texts' => $file])->assertStatus(422);

        $this->postJson("/api/surveys/surveys/{$survey->id}/publish")->assertOk();
        $this->postJson("/api/surveys/surveys/{$survey->id}/texts", ['lang' => 'en', 'texts' => $file])->assertStatus(409);
    }

    /**
     * @description The search of the list finds a survey by its title in another language too (the
     *   list shows the titles in the language of the admin - re-audit 3 T4).
     * @input A draft with an English title "Customer happiness"; search "happiness".
     * @output The draft found.
     */
    public function test_search_finds_a_title_in_another_language(): void
    {
        $survey = $this->draft(['title_i18n' => ['cz' => 'Spokojenost zákazníků', 'en' => 'Customer happiness']]);
        $this->getJson('/api/surveys/surveys?search=happiness')->assertOk()->assertJsonPath('data.0.id', $survey->id);
        $this->getJson('/api/surveys/surveys?search=nothing-like-it')->assertOk()->assertJsonCount(0, 'data');
    }
}
