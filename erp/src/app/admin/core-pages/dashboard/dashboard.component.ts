/**
 * @file dashboard.component.ts
 * @path src/app/admin/core-pages/dashboard/dashboard.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Dashboard of the core ("Systémový přehled") - the most important things at once:
 *   1. what needs attention now (security events to review, expiring activations, problems of the
 *      system status, applications with errors or in maintenance);
 *   2. nodes of the metrics with their change against the previous period and a wide chart of
 *      the selected one for 1 / 3 / 6 months (sign-ins, failed sign-ins, changes of data, new
 *      accounts, security events);
 *   3. the latest actions of the core log, bigger and grouped by day, with filters.
 *   Every part is a shared component of the dashboards (admin/components/dashboard); the API
 *   returns only what the user may see. Everything is loaded again every minute while the tab
 *   is visible, and at once by "Aktualizovat".
 * @note Quick links, the distribution of the modules and the breakdown of the events are gone
 *   (2026-12): the side menu has the pages, and the sizes of different things are not comparable.
 * @dependencies DashboardAttentionComponent, DashboardTrendsComponent, DashboardActivityComponent,
 *   PageHeaderComponent, PermissionService (the log part), AdminLocalizationService,
 *   CORE_AUDIT_LOG (labels of the log).
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, OnInit, inject } from '@angular/core';
import { DatePipe } from '@angular/common';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { filter, timer } from 'rxjs';

import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { PermissionService } from '../../../core/auth/services/permission.service';
import { PageHeaderComponent } from '../../components/page-header/page-header.component';
import { DashboardAttentionComponent } from '../../components/dashboard/dashboard-attention.component';
import { DashboardTrendsComponent } from '../../components/dashboard/dashboard-trends.component';
import { DashboardActivityComponent } from '../../components/dashboard/dashboard-activity.component';
import { DASHBOARD_TEXTS } from '../../components/dashboard/dashboard.models';
import { CORE_AUDIT_LOG } from '../logs/logs.config';

@Component({
  selector: 'app-core-dashboard',
  standalone: true,
  imports: [DatePipe, PageHeaderComponent, DashboardAttentionComponent, DashboardTrendsComponent, DashboardActivityComponent],
  templateUrl: './dashboard.component.html',
  styleUrls: ['../../shared-styles/dashboard.css', './dashboard.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CoreDashboardComponent implements OnInit {
  /** Interval of the automatic reload while the tab is visible (ms). */
  static readonly POLL_MS = 60_000;

  /** Module of the shared dashboard endpoints. */
  readonly module = 'core';
  /** Translation section of the dashboard. */
  readonly section = 'core-dashboard';
  /** Log of the core (endpoint and labels of the activity). */
  readonly log = CORE_AUDIT_LOG;
  /** Admin page of the log. */
  readonly logsRoute = '/admin/core/logs';
  /** Permission of the log list - shows the activity. */
  readonly logsPermission = 'core-logs-view';

  private readonly i18n = inject(AdminLocalizationService);
  private readonly permissionService = inject(PermissionService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);

  /** Counter passed to the parts - a new value loads them again. */
  reloadKey = 0;
  /** Time of the last loaded metrics (header). */
  lastUpdatedAt: Date | null = null;
  /** "Aktualizovat" was pressed and the metrics did not answer yet. */
  isRefreshing = false;

  constructor() {
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => this.cd.markForCheck());
  }

  /** @description Reloads every part each minute while the browser tab is visible. */
  ngOnInit(): void {
    timer(CoreDashboardComponent.POLL_MS, CoreDashboardComponent.POLL_MS).pipe(
      filter(() => !document.hidden),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe(() => this.reloadAll());
  }

  /** @description Text of the dashboard: its own section, else the shared `dashboard`. */
  t(key: string): string {
    return this.i18n.findValue(`${this.section}.${key}`) ?? this.i18n.getValue(`${DASHBOARD_TEXTS}.${key}`);
  }

  /** @description The user may read the log of the core (the activity part). */
  get canSeeLog(): boolean {
    return this.permissionService.hasPermission(this.logsPermission);
  }

  /** @description "Aktualizovat": loads every part again at once. */
  refresh(): void {
    if (this.isRefreshing) return;
    this.isRefreshing = true;
    this.reloadAll();
  }

  /**
   * @description The metrics answered: the refresh button is released either way, the time of
   *   the update in the header moves only after a success.
   * @param ok The data were loaded.
   */
  onTrendsLoaded(ok: boolean): void {
    if (ok) this.lastUpdatedAt = new Date();
    this.isRefreshing = false;
    this.cd.markForCheck();
  }

  /** @description New reload key for every part. */
  private reloadAll(): void {
    this.reloadKey++;
    this.cd.markForCheck();
  }
}
