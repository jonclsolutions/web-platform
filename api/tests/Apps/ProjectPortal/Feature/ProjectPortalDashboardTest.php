<?php

/**
 * @file ProjectPortalDashboardTest.php
 * @path api/tests/Apps/ProjectPortal/Feature/ProjectPortalDashboardTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the dashboard of the project portal (ProjectPortalDashboardSource
 *   through the shared endpoints core/dashboard/trends|attention, module=project-portal): the
 *   metrics of the sales, the projects, the clients and the log in their sections, records of a
 *   deleted project left out, the permissions, and the attention items (the presets of PP-18
 *   with their severities, the errors of the log).
 * @dependencies
 * - Tests\TestCase, ProjectFixtures; the clock frozen at 2026-12-07 10:00 UTC.
 */

namespace Tests\Apps\ProjectPortal\Feature;

use App\Apps\ProjectPortal\Models\ProjectPortalLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Apps\ProjectPortal\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * @description GET /api/core/dashboard/trends|attention?module=project-portal.
 */
class ProjectPortalDashboardTest extends TestCase
{
    use ProjectFixtures;

    /** @description Every page of the dashboard. */
    private const ALL = ['view-project-portal', 'project-portal-view-dashboard', 'project-portal-sales-leads-view',
        'project-portal-sales-orders-view', 'project-portal-projects-view', 'project-portal-view-logs'];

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
     * @description The metrics in their sections: a lead and an order of the period, projects
     *   (one deleted - its step and message are not counted) with the number of all, a step done,
     *   a client message (an admin one and an internal note are not), client sign-ins of the log.
     * @input Sysadmin; lead, order, two projects (one deleted), a done step of each, threads with
     *   customer + admin messages and an internal customer note, two portal_login rows.
     * @output leads, orders (sales), projects, checkpoints_done (projects), client_messages,
     *   portal_logins (clients), changes, log_entries, errors (operation); projects 1 with total 1,
     *   checkpoints_done 1, client_messages 1, portal_logins 2.
     */
    public function test_metrics_of_the_portal(): void
    {
        $this->signIn($this->sysadmin());
        $this->lead();
        $this->salesOrder();
        $kept = $this->project();
        $gone = $this->project(['name' => 'Gone']);
        foreach ([$kept, $gone] as $project) {
            $step = $project->checkpoints()->create(['label' => 'Design', 'status' => 'new']);
            $step->setStatus('done');
            $step->save();
            $thread = $this->thread($project, [], [['customer', 'Hello'], ['admin', 'Hi']]);
            $thread->messages()->create(['author_type' => 'customer', 'is_internal' => true, 'body' => 'internal']);
        }
        $gone->delete();
        foreach ([1, 2] as $n) {
            ProjectPortalLog::query()->insert(['origin' => '10.0.0.1', 'event_type' => 'portal_login', 'module' => 'ProjectPortal', 'description' => "login {$n}", 'created_at' => now()->subDays($n)]);
        }

        $data = $this->getJson('/api/core/dashboard/trends?module=project-portal&range=1m')->assertOk()->json('data');
        $metrics = collect($data['metrics'])->keyBy('key');

        $this->assertSame(['leads', 'orders', 'projects', 'checkpoints_done', 'client_messages', 'portal_logins', 'changes', 'log_entries', 'errors'], array_column($data['metrics'], 'key'));
        $this->assertSame(['sales', 'sales', 'projects', 'projects', 'clients', 'clients', 'operation', 'operation', 'operation'], array_column($data['metrics'], 'group'));
        $this->assertSame([1, 1], [$metrics['leads']['current_sum'], $metrics['orders']['current_sum']]);
        $this->assertSame([1, 1], [$metrics['projects']['current_sum'], $metrics['projects']['total']]);
        $this->assertSame([1, 1, 2], [$metrics['checkpoints_done']['current_sum'], $metrics['client_messages']['current_sum'], $metrics['portal_logins']['current_sum']]);
    }

    /**
     * @description Each section needs its page; nothing without the dashboard page.
     * @input Tab + dashboard + leads; tab + dashboard + projects; tab + every page but the dashboard.
     * @output [leads]; [projects, checkpoints_done, client_messages]; nothing.
     */
    public function test_permissions(): void
    {
        $this->signIn($this->userWith(['view-project-portal', 'project-portal-view-dashboard', 'project-portal-sales-leads-view']));
        $this->assertSame(['leads'], array_column($this->getJson('/api/core/dashboard/trends?module=project-portal')->json('data.metrics'), 'key'));

        $this->signIn($this->userWith(['view-project-portal', 'project-portal-view-dashboard', 'project-portal-projects-view']));
        $this->assertSame(['projects', 'checkpoints_done', 'client_messages'], array_column($this->getJson('/api/core/dashboard/trends?module=project-portal')->json('data.metrics'), 'key'));

        $this->signIn($this->userWith(array_values(array_diff(self::ALL, ['project-portal-view-dashboard']))));
        $this->getJson('/api/core/dashboard/trends?module=project-portal')->assertOk()->assertJsonPath('data.metrics', []);
        $this->getJson('/api/core/dashboard/attention?module=project-portal')->assertOk()->assertJsonPath('data.items', []);
    }

    /**
     * @description Attention: an answer owed to a client (danger), a late project and a lead
     *   without contact (warning), an order without a project (info), an error of the log -
     *   each with the preset of its list; an account with the leads only gets the lead.
     * @input Sysadmin; a project whose thread waits for the team and whose completion was a week
     *   ago, a lead created 20 days ago, an order without a project, an error an hour ago.
     * @output waiting (danger), projects_overdue, leads_follow_up, orders_without_project (info),
     *   errors_recent (danger) with their links; the leads account: [leads_follow_up].
     */
    public function test_attention(): void
    {
        $this->signIn($this->sysadmin());
        $project = $this->project(['estimated_completion_to' => '2026-11-30']);
        $this->thread($project, [], [['customer', 'Any news?']]);
        $lead = $this->lead();
        DB::table('project_portal_sales_leads')->where('id', $lead->id)->update(['created_at' => now()->subDays(20)]);
        $this->salesOrder();
        ProjectPortalLog::query()->insert(['origin' => 'system', 'event_type' => 'error', 'module' => 'ProjectPortal', 'description' => 'Mail failed', 'created_at' => now()->subHour()]);

        $items = collect($this->getJson('/api/core/dashboard/attention?module=project-portal')->assertOk()->json('data.items'))->keyBy('key');
        $this->assertSame(['waiting', 'projects_overdue', 'leads_follow_up', 'orders_without_project', 'errors_recent'], $items->keys()->all());
        $this->assertSame(['danger', '/admin/project-portal/projects?preset=waiting'], [$items['waiting']['severity'], $items['waiting']['link']]);
        $this->assertSame(['warning', '/admin/project-portal/projects?preset=overdue'], [$items['projects_overdue']['severity'], $items['projects_overdue']['link']]);
        $this->assertSame('/admin/project-portal/sales-leads?preset=follow_up', $items['leads_follow_up']['link']);
        $this->assertSame(['info', '/admin/project-portal/sales-orders?preset=without_project'], [$items['orders_without_project']['severity'], $items['orders_without_project']['link']]);
        $this->assertSame([1, '/admin/project-portal/logs?preset=errors'], [$items['errors_recent']['count'], $items['errors_recent']['link']]);

        $this->signIn($this->userWith(['view-project-portal', 'project-portal-view-dashboard', 'project-portal-sales-leads-view']));
        $this->assertSame(['leads_follow_up'], array_column($this->getJson('/api/core/dashboard/attention?module=project-portal')->json('data.items'), 'key'));
    }
}
