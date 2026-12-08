/**
 * @file dashboard.component.ts
 * @path src/app/apps/project-portal/admin/dashboard/dashboard.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Dashboard of the project portal (/admin/project-portal/dashboard, permission
 *   `project-portal-view-dashboard`) - the shared module dashboard (ModuleDashboardComponent) for
 *   the module project-portal: in the header the state of the public portal with its maintenance
 *   switch; what needs attention (answers owed to clients, approvals waiting, late steps and
 *   projects, leads without contact, orders without a project, errors of the portal log - each a
 *   link to exactly those records); the nodes of the sales, the projects, the clients and the
 *   portal log with the chart for 1 / 3 / 6 months; the latest actions of the portal log (only
 *   with its permission). The API (ProjectPortalDashboardSource) returns only what the user may see.
 * @dependencies ModuleDashboardComponent, PROJECT_PORTAL_AUDIT_LOG (labels of the log), APP_ACTIVITY_FILTERS.
 */

import { ChangeDetectionStrategy, Component } from '@angular/core';

import { ModuleDashboardComponent } from '../../../../admin/components/dashboard/module-dashboard.component';
import { APP_ACTIVITY_FILTERS } from '../../../../admin/components/dashboard/dashboard.models';
import { PROJECT_PORTAL_AUDIT_LOG } from '../portal-logs/portal-logs.config';

@Component({
  selector: 'app-project-portal-dashboard',
  standalone: true,
  imports: [ModuleDashboardComponent],
  template: `
    <app-module-dashboard module="project-portal" section="project-portal-dashboard" appId="project-portal" [log]="log"
                          logsRoute="/admin/project-portal/logs" logsPermission="project-portal-view-logs"
                          [activityFilters]="activityFilters"></app-module-dashboard>`,
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ProjectPortalDashboardComponent {
  /** Log of the portal (endpoint and labels of the activity). */
  readonly log = PROJECT_PORTAL_AUDIT_LOG;
  /** Filters of the activity of the portal log. */
  readonly activityFilters = APP_ACTIVITY_FILTERS;
}
