<?php

/**
 * @file DemoWebDataCommandTest.php
 * @path api/tests/Apps/Web/Feature/DemoWebDataCommandTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of `php artisan demo:web` (DemoWebDataCommand): it refuses to run outside a local
 *   installation; a local run writes marked demo records over the period (inquiries, job applications, log rows) that the
 *   dashboard shows, repeats without doubling, and `--remove` deletes only the demo records.
 * @dependencies
 * - Tests\TestCase (InteractsWithAccounts), WebFixtures; the clock frozen at 2026-12-07 10:00 UTC.
 */

namespace Tests\Apps\Web\Feature;

use App\Apps\Web\Models\WebJobApplication;
use App\Apps\Web\Models\WebLog;
use App\Apps\Web\Models\WebRawRequestCommission;
use Tests\Apps\Web\Support\WebFixtures;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * @description php artisan demo:web [--days] [--remove].
 */
class DemoWebDataCommandTest extends TestCase
{
    use WebFixtures;

    /**
     * @description Freezes the clock.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 10:00:00');
    }

    /**
     * @description Unfreezes the clock.
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @description Outside APP_ENV=local nothing is written.
     * @input Environment testing; demo:web.
     * @output Exit 1 with the reason; no demo record.
     */
    public function test_refuses_outside_a_local_installation(): void
    {
        $this->artisan('demo:web')->expectsOutputToContain('local installation')->assertExitCode(1);
        $this->assertSame(0, WebRawRequestCommission::count() + WebLog::count());
    }

    /**
     * @description A local run writes marked records that the dashboard shows; a second run
     *   replaces them; a bad --days is refused; --remove deletes only the demo records.
     * @input Local; a real record; demo:web --days=30 twice; --days=3; --remove; the dashboard as
     *   the sysadmin.
     * @output inquiries / applications / log rows, all marked, none in the future, the demo inquiries with example.com addresses; new ones among the latest; the same counts after the second run; exit 1 for 3; the dashboard has inquiries, job_applications and errors > 0; after --remove only the real records.
     */
    public function test_writes_marked_records_and_removes_only_them(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $this->rawRequest(['thema' => 'Real inquiry']);
        $this->jobApplication(['position_name' => 'Real position']);
        WebLog::query()->insert(['origin' => '10.0.0.1', 'event_type' => 'update', 'module' => 'WebFaqItem', 'description' => 'Real row', 'created_at' => now()]);
        $this->artisan('demo:web --days=30')->assertExitCode(0);
        $this->assertGreaterThan(5, WebRawRequestCommission::where('thema', 'like', '[demo] %')->count());
        $this->assertGreaterThan(0, WebJobApplication::where('position_name', 'like', '[demo] %')->count());
        $this->assertSame(0, WebRawRequestCommission::where('thema', 'like', '[demo] %')->where('contact_email', 'not like', '%@example.com')->count());
        $this->assertGreaterThan(0, WebRawRequestCommission::where('thema', 'like', '[demo] %')->where('status', 'new')->count());
        $this->assertSame(0, WebLog::where('description', 'like', '[demo] %')->where('created_at', '>', now())->count());
        $first = $this->counts();
        $this->artisan('demo:web --days=30')->assertExitCode(0);
        $this->assertSame($first, $this->counts());
        $this->artisan('demo:web --days=3')->assertExitCode(1);

        $this->signIn($this->sysadmin());
        $metrics = collect($this->getJson('/api/core/dashboard/trends?module=web&range=1m')->assertOk()->json('data.metrics'))->keyBy('key');
        $this->assertGreaterThan(0, $metrics['inquiries']['current_sum']);
        $this->assertGreaterThan(0, $metrics['job_applications']['current_sum'] + $metrics['job_applications']['previous_sum']);
        $this->assertGreaterThan(0, $metrics['errors']['current_sum']);
        $this->artisan('demo:web --remove')->assertExitCode(0);
        $this->assertSame(['Real inquiry'], WebRawRequestCommission::pluck('thema')->all());
        $this->assertSame(['Real position'], WebJobApplication::pluck('position_name')->all());
        $this->assertSame(['Real row'], WebLog::pluck('description')->all());
    }

    /**
     * @description Numbers of the demo records (to compare two runs).
     * @return array<int, int>
     */
    private function counts(): array
    {
        return [WebRawRequestCommission::count(), WebJobApplication::count(), WebLog::count()];
    }
}
