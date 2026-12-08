<?php

/**
 * @file WebDashboardTest.php
 * @path api/tests/Apps/Web/Feature/WebDashboardTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the dashboard of the web (WebDashboardSource through the shared
 *   endpoints core/dashboard/trends|attention, module=web): the metrics of the inbox and of the
 *   log in their sections, their counts by day, the permissions (every metric / item needs its
 *   page, the whole answer the permission of the dashboard page) and the attention items with
 *   their list presets.
 * @dependencies
 * - Tests\TestCase, WebFixtures; the clock frozen at 2026-12-07 10:00 UTC.
 */

namespace Tests\Apps\Web\Feature;

use App\Apps\Web\Models\WebLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Apps\Web\Support\WebFixtures;
use Tests\TestCase;

/**
 * @description GET /api/core/dashboard/trends?module=web, GET /api/core/dashboard/attention?module=web.
 */
class WebDashboardTest extends TestCase
{
    use WebFixtures;

    /** @description Permissions of a manager of the web who sees the whole dashboard. */
    private const MANAGER = ['view-web', 'web-view-dashboard', 'web-user-requests-view', 'web-job-applications-view', 'web-view-web-logs'];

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
     * @description Moves a record to a moment (created_at is set by the model).
     * @param string $table Table.
     * @param int $id Record.
     * @param string $at "Y-m-d H:i:s" UTC.
     * @return void
     */
    private function createdAt(string $table, int $id, string $at): void
    {
        DB::table($table)->where('id', $id)->update(['created_at' => $at]);
    }

    /**
     * @description One row of the web log at a moment.
     * @param string $type Event type.
     * @param string $at Moment (UTC).
     * @param string $module Area of the row.
     * @return void
     */
    private function logRow(string $type, string $at, string $module = 'WebFaq'): void
    {
        WebLog::query()->insert(['origin' => '10.0.0.1', 'event_type' => $type, 'module' => $module, 'description' => "{$type} row", 'created_at' => $at]);
    }

    /**
     * @description The metrics of the web in their sections with their counts by day; the log
     *   metrics offer the areas of their own rows.
     * @input A manager; inquiries 6. 12. and 20. 10. (previous period), a job application 1. 12.,
     *   log rows: update (WebFaq) 5. 12., create (WebJob) 4. 12., error 3. 12.; range 1m, UTC.
     * @output inquiries, job_applications (inbox), changes, log_entries, errors (operation);
     *   inquiries current_sum 1 / previous_sum 1, up_good, unit count; changes 2 with the areas
     *   [WebFaq, WebJob]; errors 1, up_bad.
     */
    public function test_metrics_of_the_web(): void
    {
        $this->signIn($this->userWith(self::MANAGER));
        $this->createdAt('web_raw_request_commissions', $this->rawRequest()->id, '2026-12-06 12:00:00');
        $this->createdAt('web_raw_request_commissions', $this->rawRequest()->id, '2026-10-20 12:00:00');
        $this->createdAt('web_job_applications', $this->jobApplication()->id, '2026-12-01 12:00:00');
        $this->logRow('update', '2026-12-05 12:00:00');
        $this->logRow('create', '2026-12-04 12:00:00', 'WebJob');
        $this->logRow('error', '2026-12-03 12:00:00', 'Application');

        $data = $this->getJson('/api/core/dashboard/trends?module=web&range=1m', ['X-Timezone' => 'UTC'])->assertOk()->json('data');
        $metrics = collect($data['metrics'])->keyBy('key');

        $this->assertSame(['inquiries', 'job_applications', 'changes', 'log_entries', 'errors'], array_column($data['metrics'], 'key'));
        $this->assertSame(['inbox', 'inbox', 'operation', 'operation', 'operation'], array_column($data['metrics'], 'group'));
        $this->assertSame([1, 1, 'up_good', 'count', null], [$metrics['inquiries']['current_sum'], $metrics['inquiries']['previous_sum'], $metrics['inquiries']['tone'], $metrics['inquiries']['unit'], $metrics['inquiries']['currency']]);
        $this->assertSame(1, $metrics['inquiries']['current'][28]);
        $this->assertSame(1, $metrics['job_applications']['current_sum']);
        $this->assertSame([2, ['WebFaq', 'WebJob']], [$metrics['changes']['current_sum'], $metrics['changes']['filter']['options']]);
        $this->assertSame([3, 'log_module'], [$metrics['log_entries']['current_sum'], $metrics['log_entries']['filter']['key']]);
        $this->assertSame([1, 'up_bad'], [$metrics['errors']['current_sum'], $metrics['errors']['tone']]);
    }

    /**
     * @description Every metric needs the page it comes from; without the permission of the
     *   dashboard page (or of the tab) the web answers nothing at all.
     * @input Accounts: tab + dashboard + inquiries only; tab + all pages without the dashboard;
     *   dashboard + pages without the tab.
     * @output [inquiries]; nothing; nothing (metrics and attention).
     */
    public function test_permissions(): void
    {
        $this->signIn($this->userWith(['view-web', 'web-view-dashboard', 'web-user-requests-view']));
        $this->assertSame(['inquiries'], array_column($this->getJson('/api/core/dashboard/trends?module=web')->assertOk()->json('data.metrics'), 'key'));

        $this->signIn($this->userWith(['view-web', 'web-user-requests-view', 'web-job-applications-view', 'web-view-web-logs']));
        $this->getJson('/api/core/dashboard/trends?module=web')->assertOk()->assertJsonPath('data.metrics', []);
        $this->getJson('/api/core/dashboard/attention?module=web')->assertOk()->assertJsonPath('data.items', []);

        $this->signIn($this->userWith(['web-view-dashboard', 'web-user-requests-view']));
        $this->getJson('/api/core/dashboard/trends?module=web')->assertOk()->assertJsonPath('data.metrics', []);
    }

    /**
     * @description Attention of the web: new inquiries and job applications (the presets `new`),
     *   errors of the log of the last 24 hours (an older one does not count).
     * @input A manager; an inquiry new + one done, a job application new + one rejected, an error
     *   2 hours ago and one 2 days ago.
     * @output inquiries_new 1 (warning, /admin/web/user-request?preset=new), job_applications_new 1
     *   (/admin/web/job-applications?preset=new), errors_recent 1 (danger, the errors of the log).
     */
    public function test_attention(): void
    {
        $this->signIn($this->userWith(self::MANAGER));
        $this->getJson('/api/core/dashboard/attention?module=web')->assertOk()->assertJsonPath('data.items', []);

        $this->rawRequest();
        $this->rawRequest(['status' => 'done']);
        $this->jobApplication();
        $this->jobApplication(['state' => 'rejected']);
        $this->logRow('error', now()->subHours(2)->toDateTimeString());
        $this->logRow('error', now()->subDays(2)->toDateTimeString());

        $items = collect($this->getJson('/api/core/dashboard/attention?module=web')->assertOk()->json('data.items'))->keyBy('key');
        $this->assertSame(['inquiries_new', 'job_applications_new', 'errors_recent'], $items->keys()->all());
        $this->assertSame([1, 'warning', '/admin/web/user-request?preset=new'], [$items['inquiries_new']['count'], $items['inquiries_new']['severity'], $items['inquiries_new']['link']]);
        $this->assertSame([1, '/admin/web/job-applications?preset=new'], [$items['job_applications_new']['count'], $items['job_applications_new']['link']]);
        $this->assertSame([1, 'danger', '/admin/web/logs?preset=errors'], [$items['errors_recent']['count'], $items['errors_recent']['severity'], $items['errors_recent']['link']]);
    }
}
