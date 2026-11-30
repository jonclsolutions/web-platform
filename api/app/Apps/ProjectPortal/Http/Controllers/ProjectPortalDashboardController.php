<?php
/**
 * @file ProjectPortalDashboardController.php
 * @path app/Apps/ProjectPortal/Http/Controllers/ProjectPortalDashboardController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "What needs attention" of the portal dashboard (PP-18, 2026-11): the counts of the
 *   matters someone has to act on, each with the link to the list that shows exactly those
 *   records (a list preset - the same query as the count). Only what the signed-in administrator
 *   may see: projects, leads and orders each need their view permission.
 *   - waiting: projects with an open thread where the client wrote last (an answer is owed);
 *   - approvals_pending: projects with an approval the client has not decided yet;
 *   - checkpoints_overdue: unfinished projects with a step past its due date;
 *   - projects_overdue: unfinished projects past their planned completion;
 *   - leads_follow_up: open leads without contact for SalesLead::FOLLOW_UP_DAYS;
 *   - orders_without_project: orders no project was created from yet (orders + projects view).
 * @dependencies Project (presets), SalesLead::needsFollowUp(), SalesOrder::withoutProject(),
 *   AccountAuthority (sysadmin sees everything)
 */

namespace App\Apps\ProjectPortal\Http\Controllers;

use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Models\SalesLead;
use App\Apps\ProjectPortal\Models\SalesOrder;
use App\Http\Controllers\Controller;
use App\Support\Auth\AccountAuthority;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProjectPortalDashboardController extends Controller
{
    /** @description Admin page of the projects (target of the project counts). */
    private const PROJECTS_ROUTE = '/admin/project-portal/projects';

    /**
     * @description The counts the administrator may see, in the order of the dashboard.
     * @param Request $request
     * @return JsonResponse [{key, count, link}]
     */
    public function attention(Request $request): JsonResponse
    {
        $user = $request->user();
        $sysadmin = AccountAuthority::isSysadmin($user);
        $permissions = array_flip($user->permissions ?? []);
        $can = fn (string $key): bool => $sysadmin || isset($permissions[$key]);

        $items = [];
        if ($can('project-portal-projects-view')) {
            foreach (['waiting', 'approvals_pending', 'checkpoints_overdue', 'overdue'] as $preset) {
                $query = Project::query();
                Project::applyPreset($query, $preset);
                $items[] = $this->item($preset === 'overdue' ? 'projects_overdue' : $preset, $query->count(), self::PROJECTS_ROUTE . "?preset={$preset}");
            }
        }
        if ($can('project-portal-sales-leads-view')) {
            $items[] = $this->item('leads_follow_up', SalesLead::needsFollowUp()->count(), '/admin/project-portal/sales-leads?preset=follow_up');
        }
        if ($can('project-portal-sales-orders-view') && $can('project-portal-projects-view')) {
            $items[] = $this->item('orders_without_project', SalesOrder::withoutProject()->count(), '/admin/project-portal/sales-orders?preset=without_project');
        }

        return $this->respond($items);
    }

    /**
     * @description One count of the answer.
     * @param string $key Key of the matter (label of the admin: `attention_<key>`).
     * @param int $count Number of records.
     * @param string $link Admin list with exactly these records.
     * @return array{key: string, count: int, link: string}
     */
    private function item(string $key, int $count, string $link): array
    {
        return ['key' => $key, 'count' => $count, 'link' => $link];
    }
}
