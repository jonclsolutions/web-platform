<?php
/**
 * @file DemoSurveysDataCommandTest.php
 * @path api/tests/Apps/Surveys/Feature/DemoSurveysDataCommandTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The demo data of JS Dotazníky (`php artisan demo:surveys`): refused outside a local
 *   installation; three marked link-only surveys (published / closed / draft) with valid responses
 *   that the results show; the same data on a second run; --remove deletes only the demo records.
 * @dependencies Tests\TestCase, SurveysFixtures.
 */

namespace Tests\Apps\Surveys\Feature;

use App\Apps\Surveys\Models\Survey;
use App\Apps\Surveys\Models\SurveyAnswer;
use App\Apps\Surveys\Models\SurveyLog;
use App\Apps\Surveys\Models\SurveyResponse;
use App\Apps\Surveys\SurveysApp;
use Illuminate\Support\Carbon;
use Tests\Apps\Surveys\Support\SurveysFixtures;
use Tests\TestCase;

/**
 * @description php artisan demo:surveys [--days] [--remove].
 */
class DemoSurveysDataCommandTest extends TestCase
{
    use SurveysFixtures;

    /** @description Freezes the clock. */
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 10:00:00');
    }

    /** @description Unfreezes the clock. */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @description Outside APP_ENV=local nothing is written.
     * @input Environment testing; demo:surveys.
     * @output Exit 1 with the reason; no survey.
     */
    public function test_refuses_outside_a_local_installation(): void
    {
        $this->artisan('demo:surveys')->expectsOutputToContain('local installation')->assertExitCode(1);
        $this->assertSame(0, Survey::count());
    }

    /**
     * @description A local run writes three marked link-only surveys with responses (no response
     *   after the closing of the closed one, none in the future), the summary of the results counts
     *   them; a second run gives the same counts; --remove deletes only the demo records.
     * @input A real survey and a real log row; demo:surveys --days=30 twice; the summary as a viewer
     *   of the results; --remove.
     * @output published / closed / draft; all link-only; responses > 0 except the draft; the summary
     *   equal to the stored count; the same counts on the second run; only the real data stay.
     */
    public function test_writes_marked_records_and_removes_only_them(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $real = $this->draft();
        SurveyLog::query()->insert(['origin' => '10.0.0.1', 'event_type' => 'survey_updated', 'module' => 'Survey', 'description' => 'Real row', 'created_at' => now()]);
        $this->artisan('demo:surveys --days=30')->assertExitCode(0);

        $demo = Survey::query()->where('title', 'like', '[demo] %')->orderBy('id')->get();
        $this->assertSame(['published', 'closed', 'draft'], $demo->pluck('status')->all());
        $this->assertSame(['link'], $demo->pluck('visibility')->unique()->values()->all());
        [$open, $closed, $draft] = $demo->all();
        $this->assertGreaterThan(20, $open->responses()->count());
        $this->assertGreaterThan(0, $closed->responses()->count());
        $this->assertSame(0, $draft->responses()->count());
        $this->assertSame(0, $closed->responses()->where('created_at', '>=', $closed->closed_at)->count());
        $this->assertSame(0, SurveyResponse::where('created_at', '>', now())->count() + SurveyLog::where('created_at', '>', now())->count());
        $this->assertSame(['/survey', '/survey/privacy-policy'], (new SurveysApp())->sitemapPaths());

        $this->signIn($this->userWith(['surveys-results-view']));
        $this->getJson("/api/surveys/surveys/{$open->id}/results/summary")->assertOk()
            ->assertJsonPath('data.responses', $open->responses()->count());

        $first = $this->counts();
        $this->artisan('demo:surveys --days=30')->assertExitCode(0);
        $this->assertSame($first, $this->counts());

        $this->artisan('demo:surveys --remove')->assertExitCode(0);
        $this->assertSame([$real->id], Survey::pluck('id')->all());
        $this->assertSame(0, SurveyResponse::count() + SurveyAnswer::count());
        $this->assertSame(0, SurveyLog::where('description', 'like', '[demo] %')->count());
        $this->assertTrue(SurveyLog::where('description', 'Real row')->exists());
    }

    /**
     * @description Numbers of the records (to compare two runs).
     * @return array<int, int>
     */
    private function counts(): array
    {
        return [Survey::count(), SurveyResponse::count(), SurveyAnswer::count(), SurveyLog::count()];
    }
}
