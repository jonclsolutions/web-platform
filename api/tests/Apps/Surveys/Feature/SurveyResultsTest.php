<?php
/**
 * @file SurveyResultsTest.php
 * @path api/tests/Apps/Surveys/Feature/SurveyResultsTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The results of a survey (SurveyResultController) and its place in the core: the
 *   summary for the charts, the rows of the responses with the filters, the CSV export (no formula
 *   injection), deleting responses, the permissions; the retention of the responses, the embeds,
 *   the sitemap and robots, the texts missing in a language and a deleted language.
 * @dependencies Tests\TestCase, SurveysFixtures, CommonFixtures.
 */

namespace Tests\Apps\Surveys\Feature;

use App\Apps\Surveys\Models\Survey;
use App\Apps\Surveys\Models\SurveyLog;
use App\Apps\Surveys\Models\SurveyResponse;
use App\Apps\Surveys\Services\SurveysRetentionSource;
use App\Apps\Surveys\SurveysApp;
use App\Models\Core\CoreRetentionSetting;
use App\Services\Retention\RetentionPurgeService;
use Illuminate\Support\Carbon;
use Tests\Apps\Surveys\Support\SurveysFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description /api/surveys/surveys/{id}/results… and the manifest.
 */
class SurveyResultsTest extends TestCase
{
    use CommonFixtures, SurveysFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeCaptcha();
    }

    /**
     * @description A published survey with three responses: "Ne"; "Ano" + scale 5 + text "=1+1" +
     *   E-shop + Other "=SUM(1)"; "Ano" + scale 3 + E-shop + number 10 (English).
     * @return Survey
     */
    private function answered(): Survey
    {
        $survey = $this->published(['slug' => 'verejny']);
        [$choice, $scale, $short, $multi, $number] = $this->questionIds($survey);
        $yes = $this->optionId($survey, 'Ano');
        $shop = $this->optionId($survey, 'E-shop');
        $send = fn (array $body) => $this->postJson('/api/surveys/public/verejny/responses', $body + $this->captcha())->assertCreated();
        $send(['answers' => [$choice => $this->optionId($survey, 'Ne'), $short => 'A']]);
        $send(['answers' => [$choice => $yes, $scale => 5, $short => '=1+1', $multi => [$shop, 'other']], 'other' => [$multi => '=SUM(1)']]);
        $send(['lang' => 'en', 'answers' => [$choice => $yes, $scale => 3, $short => 'C', $multi => [$shop], $number => 10]]);

        return $survey;
    }

    /**
     * @description Only surveys-results-view reads the results; only surveys-results-delete deletes.
     * @input The endpoints as a manager without the results, a viewer, a deleter.
     * @output 403 / 200 / 403 delete / 200 delete.
     */
    public function test_permissions(): void
    {
        $survey = $this->answered();
        $this->manager();
        $this->getJson("/api/surveys/surveys/{$survey->id}/results/summary")->assertStatus(403);
        $this->signIn($this->userWith(['surveys-results-view']));
        $this->getJson("/api/surveys/surveys/{$survey->id}/results/summary")->assertOk();
        $this->postJson("/api/surveys/surveys/{$survey->id}/results/delete", ['all' => true])->assertStatus(403);
        $this->signIn($this->userWith(['surveys-results-delete']));
        $this->postJson("/api/surveys/surveys/{$survey->id}/results/delete", ['all' => true])->assertOk();
    }

    /**
     * @description The summary: the counts of the choices and of "Other…", the spread and average
     *   of the scale, the number; with a filter of one choice only those responses.
     * @input Summary; summary of the responses that picked "Ano".
     * @output 3 responses, Ano 2 / Ne 1, scale avg 4 with counts at 3 and 5, other 1 with its text;
     *   filtered: 2 responses and Ne 0.
     */
    public function test_summary(): void
    {
        $survey = $this->answered();
        [$choice, $scale, , $multi, $number] = $this->questionIds($survey);
        $this->signIn($this->userWith(['surveys-results-view']));
        $data = $this->getJson("/api/surveys/surveys/{$survey->id}/results/summary")->assertOk()->json('data');
        $this->assertSame(3, $data['responses']);
        $questions = collect($data['questions'])->keyBy('id');
        $this->assertSame([2, 1], array_column($questions[$choice]['options'], 'count'));
        $this->assertSame(4, $questions[$scale]['scale']['average']);
        $this->assertSame([0, 0, 1, 0, 1], array_column($questions[$scale]['scale']['counts'], 'count'));
        $this->assertSame([2, 0], array_column($questions[$multi]['options'], 'count'));
        $this->assertSame(['count' => 1, 'latest' => [['text' => '=SUM(1)', 'count' => 1]]], $questions[$multi]['other']);
        $this->assertEquals(['average' => 10, 'min' => 10, 'max' => 10], $questions[$number]['number']);

        $yes = $this->optionId($survey, 'Ano');
        $this->getJson("/api/surveys/surveys/{$survey->id}/results/summary?question={$choice}&option={$yes}")->assertOk()
            ->assertJsonPath('data.responses', 2)->assertJsonPath('data.questions.0.options.1.count', 0);
        $this->getJson("/api/surveys/surveys/{$survey->id}/results/summary?question={$scale}&option=1")->assertStatus(422);
    }

    /**
     * @description The rows of the shared table (newest first, one readable cell per question,
     *   the filter builder by language) and the CSV export with an apostrophe before a formula.
     * @input Responses page; responses of English respondents; export.
     * @output 3 rows, first C; cells "E-shop; Jiné: =SUM(1)"; 1 English row; CSV with BOM, the
     *   column titles and the answer "=1+1" as "'=1+1"; the export logged.
     */
    public function test_rows_and_export(): void
    {
        $survey = $this->answered();
        [, , $short, $multi] = $this->questionIds($survey);
        $this->signIn($this->userWith(['surveys-results-view']));
        $rows = $this->getJson("/api/surveys/surveys/{$survey->id}/responses")->assertOk()
            ->assertJsonPath('meta.total', 3)->json('data');
        $this->assertSame('C', $rows[0]["a_{$short}"]);
        $this->assertSame('E-shop; Jiné: =SUM(1)', $rows[1]["a_{$multi}"]);
        $this->assertSame('', $rows[2]["a_{$multi}"]);
        $conditions = urlencode(json_encode([['f' => 'lang', 'o' => 'eq', 'v' => 'en']]));
        $this->getJson("/api/surveys/surveys/{$survey->id}/responses?conditions={$conditions}&lang=en")
            ->assertJsonPath('meta.total', 1)->assertJsonPath("data.0.a_{$multi}", 'E-shop');
        $this->getJson("/api/surveys/surveys/{$survey->id}/results/summary?conditions={$conditions}")
            ->assertJsonPath('data.responses', 1);
        $this->getJson("/api/surveys/surveys/{$survey->id}/responses?sort_by=id&sort_direction=asc")
            ->assertJsonPath("data.0.a_{$short}", 'A');
        // the export of the table (all rows) and the data of the graph report (chosen columns)
        $this->getJson("/api/surveys/surveys/{$survey->id}/responses?no_pagination=true&export=json")
            ->assertJsonCount(3, 'data')->assertJsonMissingPath('meta.total');
        $report = $this->getJson("/api/surveys/surveys/{$survey->id}/responses?export=report&fields=a_{$multi}")->assertOk()->json('data');
        $this->assertSame(['created_at', "a_{$multi}"], array_keys($report[0]));
        $this->assertTrue(SurveyLog::where('event_type', 'generate_report')->exists());

        $csv = $this->get("/api/surveys/surveys/{$survey->id}/results/export")->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Používáte web?', $csv);
        $this->assertStringContainsString(",'=1+1,", $csv);
        $this->assertStringContainsString('"E-shop; Jiné: =SUM(1)"', $csv);
        $this->assertStringNotContainsString(',=1+1', $csv);
        $this->assertTrue(SurveyLog::where('event_type', 'responses_exported')->exists());

        // a checkbox question as a 1 / 0 column per choice (+ "Other…")
        $split = $this->get("/api/surveys/surveys/{$survey->id}/results/export?split=1")->assertOk()->streamedContent();
        $this->assertStringContainsString('"Co používáte?: E-shop","Co používáte?: Rezervace","Co používáte?: Jiné"', $split);
        $this->assertStringContainsString(",1,0,'=SUM(1),", $split);
    }

    /**
     * @description The texts of the answers are grouped with their counts, the most frequent first.
     * @input Short answers "A", "b", "a", "B", "a".
     * @output [{a ×3}, {b ×2}] (case ignored, the newest spelling kept for the first group).
     */
    public function test_texts_are_grouped(): void
    {
        $survey = $this->published(['slug' => 'verejny']);
        [$choice, , $short] = $this->questionIds($survey);
        foreach (['A', 'b', 'a', 'B', 'a'] as $text) {
            $this->postJson('/api/surveys/public/verejny/responses', ['answers' => [$choice => $this->optionId($survey, 'Ne'), $short => $text]] + $this->captcha())->assertCreated();
        }
        $this->signIn($this->userWith(['surveys-results-view']));
        $latest = collect($this->getJson("/api/surveys/surveys/{$survey->id}/results/summary")->json('data.questions'))->firstWhere('id', $short)['latest'];
        $this->assertSame([['text' => 'a', 'count' => 3], ['text' => 'B', 'count' => 2]], $latest);
    }

    /**
     * @description Delete one response (not through another survey), the selected ones and all of
     *   them (logged with the count).
     * @input Delete one through another survey and its own; bulk-delete a known and an unknown id;
     *   delete all.
     * @output 404 / 200; 1 deleted + 1 skipped; 1; nothing left; three log rows.
     */
    public function test_delete_responses(): void
    {
        $survey = $this->answered();
        $other = $this->published(['slug' => 'jiny']);
        $this->signIn($this->userWith(['surveys-results-delete']));
        [$first, $second] = SurveyResponse::orderBy('id')->pluck('id')->all();
        $this->deleteJson("/api/surveys/surveys/{$other->id}/responses/{$first}")->assertNotFound();
        $this->deleteJson("/api/surveys/surveys/{$survey->id}/responses/{$first}")->assertOk();
        $this->postJson("/api/surveys/surveys/{$survey->id}/responses/bulk-delete", ['ids' => [$second, 99999]])->assertOk()
            ->assertJsonPath('data.deleted_count', 1)->assertJsonPath('data.skipped_count', 1);
        $this->postJson("/api/surveys/surveys/{$survey->id}/results/delete", ['all' => true])->assertOk()->assertJsonPath('data.deleted_count', 1);
        $this->assertSame(0, SurveyResponse::count());
        $this->assertSame(3, SurveyLog::where('event_type', 'responses_deleted')->count());
    }

    /**
     * @description Retention: the responses older than the period are deleted by the core purge.
     * @input Responses 400 and 10 days old; purgeAll().
     * @output survey_responses 365 days; 1 deleted, 1 kept.
     */
    public function test_retention(): void
    {
        $survey = $this->answered();
        SurveyResponse::query()->orderBy('id')->first()->forceFill(['created_at' => Carbon::now()->subDays(400)])->save();
        $this->assertSame(['survey_responses' => 365], (new SurveysRetentionSource())->defaults());
        $result = app(RetentionPurgeService::class)->purgeAll();
        $this->assertSame(365, CoreRetentionSetting::where('data_key', 'survey_responses')->value('retention_days'));
        $this->assertSame(1, $result['survey_responses']);
        $this->assertSame(2, $survey->responses()->count());
    }

    /**
     * @description The manifest: embeds of every published / closed survey (slug or secret link),
     *   sitemap of the open public ones, robots, texts missing in English, a deleted language.
     * @input A public open survey, a link-only one, a draft.
     * @output 2 embeds with their paths; sitemap the public one; robots the link and embed;
     *   missing English texts counted, 0 after the English texts are removed from the language.
     */
    public function test_manifest(): void
    {
        config(['app.frontend_url' => 'https://example.cz']);
        $public = $this->published(['slug' => 'verejny']);
        $link = $this->draft(['slug' => 'tajny']);
        $this->postJson("/api/surveys/surveys/{$link->id}/publish")->assertOk();
        $this->draft(['slug' => 'koncept']);
        $link->refresh();
        $app = new SurveysApp();

        $embeds = $app->embeds();
        $this->assertSame(["surveys.survey.{$public->id}", "surveys.survey.{$link->id}"], array_column($embeds, 'key'));
        $this->assertSame(['/survey/embed/verejny', "/survey/embed/link/{$link->link_token}"], array_column($embeds, 'path'));
        $this->assertSame('Dotazník – Spokojenost zákazníků', $embeds[0]['label_i18n']['cz']);
        $this->assertSame(['/survey', '/survey/privacy-policy', '/survey/verejny'], $app->sitemapPaths());
        $this->assertSame(['/*/survey/link/', '/*/survey/embed', '/*/survey/preview'], $app->robotsDisallowed());

        $this->assertGreaterThan(0, $app->contentMissing('en')['surveys_questions']);
        $this->assertSame([], $app->contentMissing('cz'));
        $public->forceFill(['title_i18n' => ['cz' => 'Spokojenost zákazníků', 'en' => 'Satisfaction']])->save();
        $app->languageDeleted('en');
        $this->assertSame(['cz' => 'Spokojenost zákazníků'], $public->fresh()->title_i18n);
    }

    /**
     * @description The search of the table finds the responses of one person - an e-mail, a word
     *   with diacritics, an own text of "Other…" - also in the summary (security audit 2026-12-22
     *   S5: the way to a GDPR request of access / erasure; the search was ignored before).
     * @input Three responses: e-mail jana@example.com, the text "Příliš drahé", "Other…" Wiki;
     *   searches "jana@example.com", "příliš", "wiki", "nic".
     * @output 1, 1, 1 and 0 rows; the summary of the e-mail search counts 1 response.
     */
    public function test_search_in_the_answers(): void
    {
        $survey = $this->published(['slug' => 'verejny']);
        [$choice, , $short, $multi, , , $email] = $this->questionIds($survey);
        $yes = $this->optionId($survey, 'Ano');
        $send = fn (array $answers, array $other = []) => $this->postJson('/api/surveys/public/verejny/responses', ['answers' => $answers, 'other' => $other] + $this->captcha())->assertCreated();
        $send([$choice => $yes, $short => 'A', $email => 'jana@example.com']);
        $send([$choice => $yes, $short => 'Příliš drahé']);
        $send([$choice => $yes, $short => 'B', $multi => ['other']], [$multi => 'Wiki']);
        $this->signIn($this->userWith(['surveys-results-view']));
        foreach (['jana@example.com' => 1, 'příliš' => 1, 'wiki' => 1, 'nic' => 0] as $text => $count) {
            $this->getJson("/api/surveys/surveys/{$survey->id}/responses?search=" . urlencode($text))->assertOk()->assertJsonCount($count, 'data');
        }
        $this->getJson("/api/surveys/surveys/{$survey->id}/results/summary?search=jana%40example.com")->assertOk()->assertJsonPath('data.responses', 1);
    }
}
