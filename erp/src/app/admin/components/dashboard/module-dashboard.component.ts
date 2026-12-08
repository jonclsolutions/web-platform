/**
 * @file module-dashboard.component.ts
 * @path src/app/admin/components/dashboard/module-dashboard.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The dashboard of a module (the core or an application) - one look and one
 *   behaviour for all of them:
 *   1. the header: the title, for an application its state with the maintenance switch, the time
 *      of the last update, "Aktualizovat" and the help;
 *   2. what needs attention now (DashboardAttentionComponent);
 *   3. the nodes of the metrics with the wide chart of the selected one for 1 / 3 / 6 months
 *      (DashboardTrendsComponent);
 *   4. the latest actions of the log of the module (DashboardActivityComponent) - only with the
 *      permission of the log.
 *   A module adds its own parts by projection: `[dashboardTop]` after the attention (e.g. today's
 *   reservations), `[dashboardBottom]` after the metrics (e.g. the latest orders of the e-shop).
 *   Everything is loaded again every minute while the browser tab is visible, at once by
 *   "Aktualizovat" and by `reload()` (e.g. an instant update of the session); `(reloaded)` tells
 *   the module to reload its own parts at the same moment.
 * @usage
 *   <app-module-dashboard module="shop" section="shop-dashboard" appId="shop" [log]="SHOP_AUDIT_LOG"
 *       logsRoute="/admin/shop/logs" logsPermission="shop-view-logs" [activityFilters]="APP_ACTIVITY_FILTERS"
 *       (reloaded)="loadOrders()">
 *     <section dashboardBottom>…</section>
 *   </app-module-dashboard>
 *   Texts: `<section>.header_title` and the labels of the parts (`trend_*`, `group_*`,
 *   `attention_*`, `filter_*`), the shared ones of the section `dashboard`.
 * @dependencies PageHeaderComponent, AppStatusControlComponent + AppStatusService (the state of
 *   the application), the three parts, PermissionService (the log part), AdminLocalizationService.
 */

import {
  ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, EventEmitter, Input, OnInit, Output, inject,
} from '@angular/core';
import { DatePipe } from '@angular/common';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { filter, timer } from 'rxjs';

import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { PermissionService } from '../../../core/auth/services/permission.service';
import { PageHeaderComponent } from '../page-header/page-header.component';
import { AppStatusControlComponent } from '../app-status/app-status-control.component';
import { AppStatusService } from '../app-status/app-status.service';
import { AuditLogPageConfig } from '../audit-log-page/audit-log-page.config';
import { DashboardAttentionComponent } from './dashboard-attention.component';
import { DashboardTrendsComponent } from './dashboard-trends.component';
import { DashboardActivityComponent } from './dashboard-activity.component';
import { ACTIVITY_FILTERS, ActivityFilter, DASHBOARD_TEXTS } from './dashboard.models';

@Component({
  selector: 'app-module-dashboard',
  standalone: true,
  imports: [DatePipe, PageHeaderComponent, AppStatusControlComponent, DashboardAttentionComponent, DashboardTrendsComponent, DashboardActivityComponent],
  templateUrl: './module-dashboard.component.html',
  styleUrls: ['../../shared-styles/dashboard.css', './module-dashboard.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ModuleDashboardComponent implements OnInit {
  /** Interval of the automatic reload while the tab is visible (ms). */
  static readonly POLL_MS = 60_000;

  /** Module of the shared dashboard endpoints ('core' or an application id). */
  @Input({ required: true }) module!: string;
  /** Translation section of the dashboard. */
  @Input({ required: true }) section!: string;
  /** Application of the dashboard - its state and maintenance switch in the header (null = core). */
  @Input() appId: string | null = null;
  /** Log of the module (endpoint and labels of the activity and of the log area filter). */
  @Input() log: AuditLogPageConfig | null = null;
  /** Admin page of the log. */
  @Input() logsRoute: string | null = null;
  /** Permission of the log list - shows the activity. */
  @Input() logsPermission: string | null = null;
  /** Filters of the activity (an application log has no sign-ins - APP_ACTIVITY_FILTERS). */
  @Input() activityFilters: readonly ActivityFilter[] = ACTIVITY_FILTERS;
  /** The parts are being loaded again (the new key) - the module reloads its own parts. */
  @Output() reloaded = new EventEmitter<number>();

  private readonly i18n = inject(AdminLocalizationService);
  private readonly permissionService = inject(PermissionService);
  private readonly appStatus = inject(AppStatusService);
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
    timer(ModuleDashboardComponent.POLL_MS, ModuleDashboardComponent.POLL_MS).pipe(
      filter(() => !document.hidden),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe(() => this.reload());
  }

  /** @description Text of the dashboard: its own section, else the shared `dashboard`. */
  t(key: string): string {
    return this.i18n.findValue(`${this.section}.${key}`) ?? this.i18n.getValue(`${DASHBOARD_TEXTS}.${key}`);
  }

  /** @description The user may read the log of the module (the activity part). */
  get canSeeLog(): boolean {
    return !!this.log && !!this.logsRoute && (!this.logsPermission || this.permissionService.hasPermission(this.logsPermission));
  }

  /** @description "Aktualizovat": loads every part (and the state of the application) again at once. */
  refresh(): void {
    if (this.isRefreshing) return;
    this.isRefreshing = true;
    if (this.appId) this.appStatus.load(true);
    this.reload();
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

  /** @description Loads every part again (a new key) and tells the module. */
  reload(): void {
    this.reloadKey++;
    this.reloaded.emit(this.reloadKey);
    this.cd.markForCheck();
  }
}
