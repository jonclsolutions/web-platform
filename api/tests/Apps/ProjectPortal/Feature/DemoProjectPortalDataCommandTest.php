<?php

/**
 * @file DemoProjectPortalDataCommandTest.php
 * @path api/tests/Apps/ProjectPortal/Feature/DemoProjectPortalDataCommandTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of `php artisan demo:project-portal` (DemoProjectPortalDataCommand): it refuses to run outside a local
 *   installation; a local run writes marked demo records over the period (leads, orders, private projects with steps and threads, log rows) that the
 *   dashboard shows, repeats without doubling, and `--remove` deletes only the demo records.
 * @dependencies
 * - Tests\TestCase (InteractsWithAccounts), ProjectFixtures; the clock frozen at 2026-12-07 10:00 UTC.
 */

namespace Tests\Apps\ProjectPortal\Feature;

use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Models\ProjectCheckpoint;
use App\Apps\ProjectPortal\Models\ProjectPortalLog;
use App\Apps\ProjectPortal\Models\ProjectThreadMessage;
use App\Apps\ProjectPortal\Models\SalesLead;
use App\Apps\ProjectPortal\Models\SalesOrder;
use Tests\Apps\ProjectPortal\Support\ProjectFixtures;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * @description php artisan demo:project-portal [--days] [--remove].
 */
class DemoProjectPortalDataCommandTest extends TestCase
{
    use ProjectFixtures;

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
     * @input Environment testing; demo:project-portal.
     * @output Exit 1 with the reason; no demo record.
     */
    public function test_refuses_outside_a_local_installation(): void
    {
        $this->artisan('demo:project-portal')->expectsOutputToContain('local installation')->assertExitCode(1);
        $this->assertSame(0, SalesLead::count() + ProjectPortalLog::count());
    }

    /**
     * @description A local run writes marked records that the dashboard shows; a second run
     *   replaces them; a bad --days is refused; --remove deletes only the demo records.
     * @input Local; a real record; demo:project-portal --days=30 twice; --days=3; --remove; the dashboard as
     *   the sysadmin.
     * @output marked leads, orders and private projects with steps and messages; the same counts after the second run; exit 1 for 3; the dashboard has leads, projects, checkpoints_done, client_messages and portal_logins > 0; after --remove only the real lead, order, project (with its account) and log row.
     */
    public function test_writes_marked_records_and_removes_only_them(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $this->lead(['subject_name' => 'Real lead']);
        $this->salesOrder(['client_name' => 'Real client']);
        $this->project(['name' => 'Real project']);
        ProjectPortalLog::query()->insert(['origin' => '10.0.0.1', 'event_type' => 'update', 'module' => 'Project', 'description' => 'Real row', 'created_at' => now()]);
        $this->artisan('demo:project-portal --days=30')->assertExitCode(0);
        $this->assertGreaterThan(5, SalesLead::where('subject_name', 'like', '[demo] %')->count());
        $this->assertGreaterThan(0, Project::where('name', 'like', '[demo] %')->where('visibility', 'private')->count());
        $this->assertSame(0, Project::where('name', 'like', '[demo] %')->where('visibility', '!=', 'private')->count());
        $this->assertGreaterThan(0, ProjectCheckpoint::where('status', 'done')->count());
        $first = $this->counts();
        $this->artisan('demo:project-portal --days=30')->assertExitCode(0);
        $this->assertSame($first, $this->counts());
        $this->artisan('demo:project-portal --days=3')->assertExitCode(1);

        $this->signIn($this->sysadmin());
        $metrics = collect($this->getJson('/api/core/dashboard/trends?module=project-portal&range=1m')->assertOk()->json('data.metrics'))->keyBy('key');
        foreach (['leads', 'projects', 'checkpoints_done', 'client_messages', 'portal_logins'] as $key) {
            $this->assertGreaterThan(0, $metrics[$key]['current_sum'] + $metrics[$key]['previous_sum'], $key);
        }
        $this->artisan('demo:project-portal --remove')->assertExitCode(0);
        $this->assertSame(['Real lead'], SalesLead::pluck('subject_name')->all());
        $this->assertSame(['Real client'], SalesOrder::pluck('client_name')->all());
        $this->assertSame(['Real project'], Project::pluck('name')->all());
        $this->assertSame(0, ProjectThreadMessage::count() + ProjectCheckpoint::count());
        $this->assertSame(['Real row'], ProjectPortalLog::pluck('description')->all());
    }

    /**
     * @description Numbers of the demo records (to compare two runs).
     * @return array<int, int>
     */
    private function counts(): array
    {
        return [SalesLead::count(), SalesOrder::count(), Project::count(), ProjectCheckpoint::count(), ProjectThreadMessage::count(), ProjectPortalLog::count()];
    }
}
