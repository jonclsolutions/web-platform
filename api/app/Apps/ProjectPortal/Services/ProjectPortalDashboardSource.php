<?php
/**
 * @file ProjectPortalDashboardSource.php
 * @path app/Apps/ProjectPortal/Services/ProjectPortalDashboardSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Dashboard of the project portal (admin: project-portal/dashboard, shared
 *   endpoints core/dashboard/trends|attention with module=project-portal).
 *   Metrics over time (the nodes and the chart) in four sections:
 *   - sales: new sales leads and new orders (more is good);
 *   - projects: new projects (with the number of all) and finished steps (checkpoints set to
 *     done, by the moment of the change);
 *   - clients: messages of the clients in the threads of the projects (not the internal notes of
 *     the team) and the sign-ins of the clients to the portal (rows `portal_login` of the log);
 *   - operation: changes, rows and errors of the portal log (AppLogMetrics).
 *   Attention (PP-18 moved here, 2026-12): answers owed to clients, approvals waiting for the
 *   client, unfinished projects with a late step or past their planned completion, open leads
 *   without contact for SalesLead::FOLLOW_UP_DAYS, orders no project was created from (each the
 *   list preset with exactly those records) and errors of the portal log of the last day.
 *   Records of deleted projects are not counted (their steps and messages stay in the database
 *   until the project is purged).
 * @dependencies DashboardContext, AppLogMetrics, Project (presets), ProjectCheckpoint,
 *   ProjectThread, ProjectThreadMessage, SalesLead, SalesOrder, ProjectPortalLog.
 */

namespace App\Apps\ProjectPortal\Services;

use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Models\ProjectCheckpoint;
use App\Apps\ProjectPortal\Models\ProjectPortalLog;
use App\Apps\ProjectPortal\Models\ProjectThread;
use App\Apps\ProjectPortal\Models\ProjectThreadMessage;
use App\Apps\ProjectPortal\Models\SalesLead;
use App\Apps\ProjectPortal\Models\SalesOrder;
use App\Services\Dashboard\AppLogMetrics;
use App\Services\Dashboard\DashboardContext;
use App\Services\Dashboard\DashboardSource;

final class ProjectPortalDashboardSource implements DashboardSource
{
    /** @description View permission of the portal log. */
    public const LOGS_PERMISSION = 'project-portal-view-logs';

    /** @description Admin page of the portal log. */
    public const LOGS_PAGE = '/admin/project-portal/logs';

    /** @description Admin page of the projects (target of the project items). */
    private const PROJECTS_PAGE = '/admin/project-portal/projects';

    /** @description Project presets that need attention => key of the item (label `attention_<key>`). */
    private const PROJECT_PRESETS = [
        'waiting'             => 'waiting',
        'approvals_pending'   => 'approvals_pending',
        'checkpoints_overdue' => 'checkpoints_overdue',
        'overdue'             => 'projects_overdue',
    ];

    /** @description See DashboardSource::trends(). */
    public function trends(DashboardContext $dashboard): array
    {
        $metrics = [];
        if ($dashboard->can('project-portal-sales-leads-view')) {
            $metrics[] = $dashboard->trend('leads', SalesLead::query(), tone: 'up_good', group: 'sales');
        }
        if ($dashboard->can('project-portal-sales-orders-view')) {
            $metrics[] = $dashboard->trend('orders', SalesOrder::query(), tone: 'up_good', group: 'sales');
        }
        if ($dashboard->can('project-portal-projects-view')) {
            $projects = Project::query()->select('id');
            $metrics[] = $dashboard->trend('projects', Project::query(), tone: 'up_good', total: Project::query()->count(), group: 'projects');
            $metrics[] = $dashboard->trend('checkpoints_done', ProjectCheckpoint::query()->where('status', 'done')->whereIn('project_id', $projects),
                'status_changed_at', 'up_good', group: 'projects');
            $metrics[] = $dashboard->trend('client_messages', ProjectThreadMessage::query()->where('author_type', 'customer')->where('is_internal', false)
                ->whereIn('thread_id', ProjectThread::query()->whereIn('project_id', $projects)->select('id')), group: 'clients');
        }
        if ($dashboard->can(self::LOGS_PERMISSION)) {
            $metrics[] = $dashboard->trend('portal_logins', ProjectPortalLog::query()->where('event_type', 'portal_login'), group: 'clients');
        }

        return [...$metrics, ...AppLogMetrics::trends($dashboard, ProjectPortalLog::class, self::LOGS_PERMISSION)];
    }

    /** @description See DashboardSource::attention(). */
    public function attention(DashboardContext $dashboard): array
    {
        $items = [];
        if ($dashboard->can('project-portal-projects-view')) {
            foreach (self::PROJECT_PRESETS as $preset => $key) {
                $query = Project::query();
                Project::applyPreset($query, $preset);
                $items[] = $dashboard->attention($key, $query->count(), self::PROJECTS_PAGE . "?preset={$preset}", $preset === 'waiting' ? 'danger' : 'warning');
            }
        }
        if ($dashboard->can('project-portal-sales-leads-view')) {
            $items[] = $dashboard->attention('leads_follow_up', SalesLead::needsFollowUp()->count(), '/admin/project-portal/sales-leads?preset=follow_up');
        }
        if ($dashboard->can('project-portal-sales-orders-view') && $dashboard->can('project-portal-projects-view')) {
            $items[] = $dashboard->attention('orders_without_project', SalesOrder::withoutProject()->count(), '/admin/project-portal/sales-orders?preset=without_project', 'info');
        }
        $items[] = AppLogMetrics::recentErrors($dashboard, ProjectPortalLog::class, self::LOGS_PERMISSION, self::LOGS_PAGE);

        return $items;
    }
}
