<?php
/**
 * @file SurveyPublicTest.php
 * @path api/tests/Apps/Surveys/Feature/SurveyPublicTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The public surveys (SurveyPublicController): a public survey by its slug and any by
 *   its secret link, a draft / link-only survey hidden, a closed survey, the language, a response
 *   along the jumps (answers of skipped sections dropped, required only on the path), every type
 *   of answer checked, "Other…" with its text, honeypot and captcha, the maintenance (503), and
 *   nothing about the respondent stored or logged.
 * @dependencies Tests\TestCase, SurveysFixtures, CommonFixtures.
 */

namespace Tests\Apps\Surveys\Feature;

use App\Apps\Surveys\Models\SurveyAnswer;
use App\Apps\Surveys\Models\SurveyLog;
use App\Apps\Surveys\Models\SurveyResponse;
use App\Apps\Surveys\Models\SurveySetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Apps\Surveys\Support\SurveysFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description /api/surveys/public/….
 */
class SurveyPublicTest extends TestCase
{
    use CommonFixtures, SurveysFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeCaptcha();
    }

    /**
     * @description Submits answers as a guest (with the captcha).
     * @param string $path survey slug or `link/<token>`
     * @param array<string, mixed> $body
     * @return \Illuminate\Testing\TestResponse
     */
    private function send(string $path, array $body): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson("/api/surveys/public/{$path}/responses", $body + $this->captcha());
    }

    /**
     * @description The list offers only the open public surveys.
     * @input An open public survey, a link-only one, a draft and a public one past its closing.
     * @output Only the open public one, with its texts and the number of its questions.
     */
    public function test_list_of_the_open_public_surveys(): void
    {
        $this->published(['slug' => 'verejny']);
        $hidden = $this->draft(['slug' => 'skryty']);
        $this->postJson("/api/surveys/surveys/{$hidden->id}/publish")->assertOk();
        $this->draft(['slug' => 'koncept', 'visibility' => 'public']);
        $this->published(['slug' => 'stary'])->forceFill(['closes_at' => Carbon::now()->subMinute()])->save();
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/surveys/public/surveys?lang=en')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'verejny')
            ->assertJsonPath('data.0.title', 'Spokojenost zákazníků')
            ->assertJsonPath('data.0.questions', 7);
    }

    /**
     * @description Slug for a public survey, the secret link for any; a draft and a link-only
     *   survey by slug 404; a closed one answers closed with its title only.
     * @input The addresses of a draft, a public, a link-only and a closed survey.
     * @output 404 / 200 with sections (an unknown language = Czech) / 404 by slug, 200 by link / closed true without sections.
     */
    public function test_show(): void
    {
        $draft = $this->draft(['visibility' => 'public']);
        $public = $this->published(['slug' => 'verejny']);
        $hidden = $this->draft(['slug' => 'skryty']);
        $this->postJson("/api/surveys/surveys/{$hidden->id}/publish")->assertOk();
        $this->app['auth']->forgetGuards();

        $this->getJson("/api/surveys/public/{$draft->slug}")->assertNotFound();
        $this->getJson("/api/surveys/public/link/{$draft->link_token}")->assertNotFound();
        $this->getJson('/api/surveys/public/verejny?lang=en')->assertOk()
            ->assertJsonPath('data.closed', false)
            ->assertJsonPath('data.lang', 'en')
            ->assertJsonPath('data.title', 'Spokojenost zákazníků')
            ->assertJsonPath('data.sections.0.questions.0.options.1.go_to', 'end')
            ->assertJsonMissingPath('data.link_token');
        $this->getJson('/api/surveys/public/verejny?lang=xx')->assertOk()->assertJsonPath('data.lang', 'cz');
        $this->getJson('/api/surveys/public/skryty')->assertNotFound();
        $this->getJson("/api/surveys/public/link/{$hidden->fresh()->link_token}")->assertOk()->assertJsonPath('data.title', 'Spokojenost zákazníků');
        $this->getJson('/api/surveys/public/link/short')->assertNotFound();

        $public->forceFill(['closes_at' => Carbon::now()->subHour()])->save();
        $this->getJson('/api/surveys/public/verejny')->assertOk()
            ->assertJsonPath('data.closed', true)->assertJsonMissingPath('data.sections');
        $this->send('verejny', ['answers' => []])->assertStatus(409)->assertJsonPath('error_code', 'SURVEY_CLOSED');
    }

    /**
     * @description A respondent answering "Ne" jumps to the end: section B is not required and its
     *   answers are dropped; "Ano" goes through section B with every type of answer.
     * @input "Ne" with an answer of section B sent anyway; "Ano" with all answers and "Other…".
     * @output 201 + thank you; first response 3 answers max (no section B); second 7 stored values
     *   in their shapes; nothing about the respondent stored or logged.
     */
    public function test_submit_along_the_jumps(): void
    {
        $survey = $this->published(['slug' => 'verejny']);
        [$choice, $scale, $short, $multi, $number, $date, $email] = $this->questionIds($survey);
        $yes = $this->optionId($survey, 'Ano');
        $no = $this->optionId($survey, 'Ne');
        $shop = $this->optionId($survey, 'E-shop');

        $this->send('verejny', ['lang' => 'cz', 'duration' => 42, 'answers' => [$choice => $no, $short => 'Firma s.r.o.', $number => '12']])
            ->assertCreated()->assertJsonPath('data.thank_you', 'Děkujeme!');
        $first = SurveyResponse::with('answers')->latest('id')->firstOrFail();
        $this->assertSame(42, $first->duration_seconds);
        $this->assertSame([$choice, $short], $first->answers->pluck('question_id')->sort()->values()->all());

        $this->send('verejny', ['answers' => [
            $choice => (string) $yes, $scale => 4, $short => "  Firma\n a.s. ", $multi => [$shop, 'other'],
            $number => '1 250,5', $date => '2026-01-31', $email => 'jana@example.com',
        ], 'other' => [$multi => 'Portál']])->assertCreated();
        $answers = SurveyAnswer::where('response_id', SurveyResponse::max('id'))->get()->keyBy('question_id');
        $this->assertSame([$yes], $answers[$choice]->value);
        $this->assertSame(4, $answers[$scale]->value);
        $this->assertSame('Firma a.s.', $answers[$short]->value);
        $this->assertSame([$shop, 'other'], $answers[$multi]->value);
        $this->assertSame('Portál', $answers[$multi]->other_text);
        $this->assertSame(1250.5, $answers[$number]->value);
        $this->assertSame('2026-01-31', $answers[$date]->value);
        $this->assertSame('jana@example.com', $answers[$email]->value);

        $columns = array_keys(SurveyResponse::firstOrFail()->getAttributes());
        $this->assertEqualsCanonicalizing(['id', 'survey_id', 'lang', 'duration_seconds', 'created_at', 'updated_at'], $columns);
        $this->assertSame(0, SurveyLog::where('description', 'like', '%jana@%')->count());
    }

    /**
     * @description A form opened before the closing date is still taken for 30 minutes after it
     *   (UX audit A2); a survey closed by hand takes nothing.
     * @input closes_at 10 minutes ago; then 40 minutes ago; then closed by hand.
     * @output 201; 409; 409.
     */
    public function test_grace_after_the_closing_date(): void
    {
        $survey = $this->published(['slug' => 'verejny']);
        [$choice, , $short] = $this->questionIds($survey);
        $body = ['answers' => [$choice => $this->optionId($survey, 'Ne'), $short => 'X']];
        $survey->forceFill(['closes_at' => Carbon::now()->subMinutes(10)])->save();
        $this->send('verejny', $body)->assertCreated();
        $survey->forceFill(['closes_at' => Carbon::now()->subMinutes(40)])->save();
        $this->send('verejny', $body)->assertStatus(409);
        $survey->forceFill(['closes_at' => null, 'status' => 'closed'])->save();
        $this->send('verejny', $body)->assertStatus(409);
    }

    /**
     * @description The range of a number and a date question (UX audit B10).
     * @input A number 1-50 and a date from 2020-01-01; 60 / 2019-12-31; 12 / 2024-05-01.
     * @output 422 out_of_range for both; then 201.
     */
    public function test_range_of_number_and_date(): void
    {
        $structure = $this->structure();
        $structure[1]['questions'][1] += ['range_min' => '1', 'range_max' => '50'];
        $structure[1]['questions'][2] += ['range_min' => '2020-01-01'];
        $survey = $this->published(['slug' => 'verejny', 'sections' => $structure]);
        [$choice, , $short, , $number, $date] = $this->questionIds($survey);
        $yes = $this->optionId($survey, 'Ano');
        $this->getJson('/api/surveys/public/verejny')->assertJsonPath('data.sections.1.questions.1.range', ['min' => '1', 'max' => '50']);
        $errors = $this->send('verejny', ['answers' => [$choice => $yes, $short => 'X', $number => 60, $date => '2019-12-31']])->assertStatus(422)->json('errors');
        $this->assertSame(['out_of_range'], $errors["answers.{$number}"]);
        $this->assertSame(['out_of_range'], $errors["answers.{$date}"]);
        $this->send('verejny', ['answers' => [$choice => $yes, $short => 'X', $number => 12, $date => '2024-05-01']])->assertCreated();
    }

    /**
     * @description The answers are checked by their type and whether they are required.
     * @input A missing required answer, a choice of another question, a scale out of range, a bad
     *   number / date / e-mail, "Other…" without its text, an "other" of a question without it.
     * @output 422 with each question key.
     */
    public function test_invalid_answers(): void
    {
        $survey = $this->published(['slug' => 'verejny']);
        [$choice, $scale, $short, $multi, $number, $date, $email] = $this->questionIds($survey);
        $yes = $this->optionId($survey, 'Ano');
        $shop = $this->optionId($survey, 'E-shop');

        $this->send('verejny', ['answers' => []])->assertStatus(422)->assertJsonValidationErrors(["answers.{$choice}", "answers.{$short}"]);
        $this->send('verejny', ['answers' => [
            $choice => $shop, $scale => 6, $short => str_repeat('x', 501), $multi => ['other'],
            $number => 'deset', $date => '2026-02-30', $email => 'ne-email',
        ]])->assertStatus(422)->assertJsonValidationErrors([
            "answers.{$choice}", "answers.{$short}",
        ]);
        $this->send('verejny', ['answers' => [
            $choice => $yes, $scale => 6, $short => 'Ok', $multi => ['other'],
            $number => 'deset', $date => '2026-02-30', $email => 'ne-email',
        ]])->assertStatus(422)->assertJsonValidationErrors([
            "answers.{$scale}", "answers.{$multi}", "answers.{$number}", "answers.{$date}", "answers.{$email}",
        ]);
        $this->send('verejny', ['answers' => [$choice => 'other', $short => 'Ok']])->assertStatus(422)
            ->assertJsonValidationErrors("answers.{$choice}");
        $this->send('verejny', ['answers' => 'x'])->assertStatus(422);
        $this->assertSame(0, SurveyResponse::count());
    }

    /**
     * @description Honeypot drops the response silently; a failed captcha refuses it.
     * @input The hidden field filled; an invalid captcha.
     * @output 204 and nothing stored; 422 captcha_required.
     */
    public function test_honeypot_and_captcha(): void
    {
        $survey = $this->published(['slug' => 'verejny']);
        [$choice, , $short] = $this->questionIds($survey);
        $body = ['answers' => [$choice => $this->optionId($survey, 'Ne'), $short => 'X']];
        $this->send('verejny', $body + ['jsw_hp' => 'bot'])->assertNoContent();
        $this->fakeCaptcha(false);
        $this->send('verejny', $body)->assertStatus(422);
        $this->assertSame(0, SurveyResponse::count());
    }

    /**
     * @description The maintenance switch closes the public part (the status still answers).
     * @input Switch off through the settings row.
     * @output status 200 false; survey 503 SURVEYS_MAINTENANCE.
     */
    public function test_maintenance(): void
    {
        $this->published(['slug' => 'verejny']);
        SurveySetting::current()->forceFill(['is_surveys_active' => false, 'maintenance_message' => 'Údržba'])->save();
        Cache::forget(SurveySetting::ACTIVE_CACHE_KEY);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/surveys/public/status')->assertOk()
            ->assertJsonPath('data.is_surveys_active', false)->assertJsonPath('data.maintenance_message', 'Údržba');
        $this->getJson('/api/surveys/public/verejny')->assertStatus(503)->assertJsonPath('error_code', 'SURVEYS_MAINTENANCE');
    }
}
