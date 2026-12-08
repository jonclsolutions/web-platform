/**
 * @file dashboard.component.ts
 * @path src/app/admin/core-pages/dashboard/dashboard.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Dashboard of the core ("Systémový přehled") - the shared module dashboard
 *   (ModuleDashboardComponent) for the module core:
 *   1. what needs attention now (security events to review, expiring activations, problems of
 *      the system status, applications with errors or in maintenance);
 *   2. nodes of the metrics with their change against the previous period and a wide chart of
 *      the selected one for 1 / 3 / 6 months (sign-ins, changes of data, security, accounts and
 *      visitors);
 *   3. the latest actions of the core log, grouped by day, with filters (also the sign-ins).
 *   The API returns only what the user may see; the parts reload every minute while the tab is
 *   visible and at once by "Aktualizovat".
 * @note Quick links, the distribution of the modules and the breakdown of the events are gone
 *   (2026-12): the side menu has the pages, and the sizes of different things are not comparable.
 * @dependencies ModuleDashboardComponent, CORE_AUDIT_LOG (labels of the log).
 */

import { ChangeDetectionStrategy, Component } from '@angular/core';

import { ModuleDashboardComponent } from '../../components/dashboard/module-dashboard.component';
import { CORE_AUDIT_LOG } from '../logs/logs.config';

@Component({
  selector: 'app-core-dashboard',
  standalone: true,
  imports: [ModuleDashboardComponent],
  templateUrl: './dashboard.component.html',
  styleUrls: ['./dashboard.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CoreDashboardComponent {
  /** Log of the core (endpoint and labels of the activity). */
  readonly log = CORE_AUDIT_LOG;
}
