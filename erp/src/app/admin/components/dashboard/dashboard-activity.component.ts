/**
 * @file dashboard-activity.component.ts
 * @path src/app/admin/components/dashboard/dashboard-activity.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "Poslední akce" of a module dashboard: the newest rows of the audit log of the
 *   module grouped by day (Dnes, Včera, a date), each with the translated action (a refused
 *   action red, an error amber), the description, the author, the module and the time; a row opens its detail on the
 *   log page (`?record=ID`). Filters Vše / Přihlášení / Změny / Chyby are the presets of the API
 *   (`auth`, `changes`, `errors`) - a dashboard offers those that make sense for its log (an
 *   application log has no sign-ins). The labels are those of the log page (auditLogLabel), so a
 *   new event type needs its text only once.
 * @usage `<app-dashboard-activity [log]="CORE_AUDIT_LOG" logsRoute="/admin/core/logs" [filters]="APP_ACTIVITY_FILTERS" [reload]="reloadKey">`
 *   - shown only to a user with the permission of the log (the dashboard decides); a new
 *   `reload` loads the rows again quietly.
 * @dependencies DataHandler (getInBackground), AdminLocalizationService, AuditLogPageConfig +
 *   auditLogLabel / auditLogAuthor (labels of the log page), RouterLink,
 *   dashboard.models.
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, Input, OnChanges, SimpleChanges, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { Subscription } from 'rxjs';

import { DataHandler } from '../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { AuditLogPageConfig, auditLogAuthor, auditLogLabel } from '../audit-log-page/audit-log-page.config';
import {
  ACTIVITY_FILTERS, ActivityFilter, ActivityKind, ActivityLogRow, DASHBOARD_TEXTS, activityKind,
} from './dashboard.models';

/** @description Rows of one day of the activity. */
export interface ActivityDay {
  /** Local day (YYYY-MM-DD). */
  day: string;
  label: string;
  rows: ActivityLogRow[];
}

@Component({
  selector: 'app-dashboard-activity',
  standalone: true,
  imports: [RouterLink],
  templateUrl: './dashboard-activity.component.html',
  styleUrls: ['./dashboard-activity.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DashboardActivityComponent implements OnChanges {
  /** Number of rows shown. */
  static readonly COUNT = 15;

  /** Log of the module (endpoint, translation section of its labels). */
  @Input({ required: true }) log!: AuditLogPageConfig;
  /** Admin page of the log ("Celý log", the detail of a row). */
  @Input({ required: true }) logsRoute!: string;
  /** Change = load again (the refresh of the dashboard, its minute timer). */
  @Input() reload = 0;

  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);

  /** Filters offered (an application log has no sign-ins - APP_ACTIVITY_FILTERS). */
  @Input() filters: readonly ActivityFilter[] = ACTIVITY_FILTERS;
  /** Filter shown. */
  filter: ActivityFilter = 'all';
  /** Rows by day (null = not loaded yet). */
  days: ActivityDay[] | null = null;
  /** Filter of the shown rows (they stay, dimmed, while another filter loads). */
  shownFilter: ActivityFilter | null = null;
  /** A request is running. */
  loading = false;
  /** The last request failed (shown rows stay). */
  failed = false;

  private request: Subscription | null = null;

  constructor() {
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      if (this.days) this.days = this.group(this.days.flatMap(day => day.rows));
      this.cd.markForCheck();
    });
  }

  /**
   * @description Loads the rows for the log and on every new `reload` (not for another route of
   *   the log page).
   * @param changes Changed inputs.
   */
  ngOnChanges(changes: SimpleChanges): void {
    if (changes['log'] || changes['reload']) this.load();
  }

  /**
   * @description Shows another filter and loads its rows - the shown rows stay (dimmed) until the
   *   answer, so the page does not collapse to a skeleton and jump back.
   * @param filter The filter.
   */
  setFilter(filter: ActivityFilter): void {
    if (filter === this.filter) return;
    this.filter = filter;
    this.load();
  }

  /** @description Loads the newest rows of the filter (quietly - a failure keeps the shown rows). */
  load(): void {
    this.request?.unsubscribe();
    this.loading = true;
    this.cd.markForCheck();
    const preset = this.filter === 'all' ? '' : `&preset=${this.filter}`;
    this.request = this.dataHandler
      .getInBackground<ActivityLogRow[]>(`${this.log.endpoint}?per_page=${DashboardActivityComponent.COUNT}&sort_by=created_at&sort_direction=desc${preset}`)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: rows => {
          this.days = this.group(Array.isArray(rows) ? rows : []);
          this.shownFilter = this.filter;
          this.loading = false;
          this.failed = false;
          this.cd.markForCheck();
        },
        error: () => {
          this.loading = false;
          this.failed = true;
          // rows of another filter would mislead - the error text instead
          if (this.shownFilter !== this.filter) this.days = null;
          this.cd.markForCheck();
        },
      });
  }

  /** @description Text shared by the dashboards. */
  t(key: string): string {
    return this.i18n.getValue(`${DASHBOARD_TEXTS}.${key}`);
  }

  /** @description Translated action of a row (the label of the log page). */
  action(row: ActivityLogRow): string {
    return auditLogLabel(this.log, 'event_', row.event_type, this.i18n);
  }

  /** @description Translated module of a row. */
  moduleLabel(row: ActivityLogRow): string {
    return auditLogLabel(this.log, 'module_', row.module, this.i18n);
  }

  /** @description Author of a row ("Smazaný účet #5" for an account deleted for good). */
  author(row: ActivityLogRow): string {
    return auditLogAuthor(row.user_plain, this.i18n);
  }

  /** @description Kind of a row (a refused action / an error has a coloured action text). */
  kind(row: ActivityLogRow): ActivityKind {
    return activityKind(row.event_type);
  }

  /** @description Time of a row (HH:mm, local). */
  time(row: ActivityLogRow): string {
    return new Intl.DateTimeFormat(this.i18n.getDateLocale(), { hour: '2-digit', minute: '2-digit' }).format(new Date(row.created_at));
  }

  /** @description Query of the detail of a row on the log page. */
  recordQuery(row: ActivityLogRow): Record<string, string> {
    return { record: String(row.id) };
  }

  /**
   * @description Rows grouped by their local day, newest first: "Dnes", "Včera", else the date.
   * @param rows Rows of the log (newest first).
   */
  private group(rows: ActivityLogRow[]): ActivityDay[] {
    const days: ActivityDay[] = [];
    const now = new Date();
    const today = localDay(now);
    const yesterday = localDay(new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1));
    for (const row of rows) {
      const date = new Date(row.created_at);
      const day = localDay(date);
      let group = days[days.length - 1];
      if (!group || group.day !== day) {
        const label = day === today ? this.t('day_today')
          : day === yesterday ? this.t('day_yesterday')
          : new Intl.DateTimeFormat(this.i18n.getDateLocale(), { weekday: 'long', day: 'numeric', month: 'numeric' }).format(date);
        group = { day, label, rows: [] };
        days.push(group);
      }
      group.rows.push(row);
    }
    return days;
  }
}

/**
 * @description Local day of a moment (YYYY-MM-DD in the zone of the browser).
 * @param date The moment.
 */
function localDay(date: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}
