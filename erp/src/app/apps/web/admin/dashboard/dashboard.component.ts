/**
 * @file dashboard.component.ts
 * @path src/app/apps/web/admin/dashboard/dashboard.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Dashboard of the public web (/admin/web/dashboard, permission `web-view-dashboard`)
 *   - the shared module dashboard (ModuleDashboardComponent) for the module web: in the header
 *   the state of the web with its maintenance switch; what needs attention (new inquiries and job
 *   applications, texts missing in a language, errors of the web log of the last day); the nodes
 *   of the inquiries, the job applications and the web log with the chart for 1 / 3 / 6 months;
 *   the latest actions of the web log (only with its permission). The API (WebDashboardSource)
 *   returns only what the user may see.
 * @dependencies ModuleDashboardComponent, WEB_AUDIT_LOG (labels of the log), APP_ACTIVITY_FILTERS.
 */

import { ChangeDetectionStrategy, Component } from '@angular/core';

import { ModuleDashboardComponent } from '../../../../admin/components/dashboard/module-dashboard.component';
import { APP_ACTIVITY_FILTERS } from '../../../../admin/components/dashboard/dashboard.models';
import { WEB_AUDIT_LOG } from '../web-logs/web-logs.config';

@Component({
  selector: 'app-dashboard',
  standalone: true,
  imports: [ModuleDashboardComponent],
  templateUrl: './dashboard.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DashboardComponent {
  /** Log of the web (endpoint and labels of the activity). */
  readonly log = WEB_AUDIT_LOG;
  /** Filters of the activity of the web log (no sign-ins there). */
  readonly activityFilters = APP_ACTIVITY_FILTERS;
}
