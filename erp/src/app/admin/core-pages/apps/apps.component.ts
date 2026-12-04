/**
 * @file apps.component.ts
 * @path src/app/admin/core-pages/apps/apps.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page "Applications" of the core (/admin/core/apps): the installed applications the
 *   user may open, one below the other - name and short description, the state (switched on /
 *   errors in the last hour / maintenance / admin only / unreadable -
 *   AppStatusService.toneOf / labelKeyOf; the state reports the switch and the audit log, it does
 *   not test the public pages) - in maintenance what visitors really see: the saved text of an
 *   application whose page shows it (`maintenance.showsMessage`, empty = its translated default
 *   text), else its translated texts - a light diagnosis from the audit log (entries and errors in
 *   24 h, last entry / error; the errors link to the log of the application filtered to errors
 *   when the user may open it), the maintenance switch (with its permission) and the button
 *   "Manage", which opens the first page of the application the user may open. The cards keep
 *   fixed columns, so the states line up whether a card has the switch or not; on a phone the
 *   diagnosis is folded under a button. The states refresh themselves every 10 s while the tab is
 *   visible (AppStatusService.poll; every 60 s while the instant updates are connected - a changed
 *   state comes as a signal at once); the header shows when they were checked.
 * @dependencies AdminModulesService (which applications / landing page / log page),
 *   AppStatusService (state, texts and diagnosis, `core/apps/status`), AppStatusControlComponent
 *   (switch), AdminLocalizationService (section `apps`, `app-status`; names and descriptions in
 *   `admin-layout`), AdminIconComponent, PageHeaderComponent, AdminRealtimeService.
 * @note No permission - the page lists only what the user may open (nothing without any application).
 */

import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { distinctUntilChanged, filter, map, merge, switchMap, timer } from 'rxjs';
import { DatePipe } from '@angular/common';
import { RouterModule } from '@angular/router';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { AdminModulesService } from '../../admin-modules.service';
import { AdminIconComponent } from '../../components/admin-icon/admin-icon.component';
import { PageHeaderComponent } from '../../components/page-header/page-header.component';
import { AppManifest } from '../../../apps/apps.registry';
import { AppStatus, AppStatusService, AppTone } from '../../components/app-status/app-status.service';
import { AppStatusControlComponent } from '../../components/app-status/app-status-control.component';
import { AdminRealtimeService } from '../../../core/realtime/admin-realtime.service';

/** One row of the page. */
export interface AppCard {
  app: AppManifest;
  /** Landing page of the application for the user. */
  url: string;
  /** Its audit log page when the user may open it (the link of the errors), else null. */
  logsUrl: string | null;
}

@Component({
  selector: 'app-apps',
  standalone: true,
  imports: [RouterModule, DatePipe, AdminIconComponent, PageHeaderComponent, AppStatusControlComponent],
  templateUrl: './apps.component.html',
  styleUrls: ['../../shared-styles/welcome-links.css', './apps.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AppsComponent implements OnInit {
  /** Interval of the automatic refresh of the states and the diagnosis (ms). */
  static readonly POLL_INTERVAL_MS = 10_000;
  /**
   * Interval while the instant updates are connected: a change of the maintenance switch comes
   * as a signal (core.apps.changed) at once; the health is measured, so it is still asked for.
   */
  static readonly POLL_CONNECTED_MS = 60_000;
  /** Format of the dates of the diagnosis (with the year - a last error may be months old). */
  static readonly DATE_FORMAT = 'd. M. yyyy HH:mm';
  /** Query of the log link: only the errors (AuditLogPageComponent preset). */
  static readonly ERRORS_QUERY = { preset: 'errors' };

  readonly dateFormat = AppsComponent.DATE_FORMAT;
  readonly errorsQuery = AppsComponent.ERRORS_QUERY;

  /** Applications whose diagnosis is unfolded on a phone. */
  readonly expanded = signal<ReadonlySet<string>>(new Set());

  public readonly i18n = inject(AdminLocalizationService);
  private readonly modules = inject(AdminModulesService);
  private readonly destroyRef = inject(DestroyRef);
  readonly status = inject(AppStatusService);
  private readonly realtime = inject(AdminRealtimeService);

  /**
   * @description Loads the states, then refreshes them quietly every 10 s while the page is open
   *   and the browser tab is visible (a hidden tab sends nothing) - every 60 s while the instant
   *   updates are connected, whose signal core.apps.changed (a colleague switched an application
   *   to maintenance …) refreshes them at once.
   */
  ngOnInit(): void {
    this.status.load(true);
    this.realtime.state$.pipe(
      map(state => (state === 'connected' ? AppsComponent.POLL_CONNECTED_MS : AppsComponent.POLL_INTERVAL_MS)),
      distinctUntilChanged(),
      switchMap(every => timer(every, every)),
      filter(() => !document.hidden),
      takeUntilDestroyed(this.destroyRef)
    ).subscribe(() => this.status.poll());
    merge(this.realtime.on('core.apps.changed'), this.realtime.resync$)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(() => this.status.poll());
  }

  /** @description Loads the state of the applications again. */
  refresh(): void {
    this.status.load(true);
  }

  /**
   * @description State of an application (undefined while loading).
   * @param id Application id.
   */
  statusOf(id: string): AppStatus | undefined {
    return this.status.statusOf(id);
  }

  /**
   * @description Text of the section `app-status` (e.g. the default maintenance text).
   * @param key Key inside `app-status`.
   */
  statusText(key: string): string {
    return this.i18n.getValue(`app-status.${key}`);
  }

  /**
   * @description Colour of the state of an application (unknown while loading).
   * @param status State.
   */
  toneOf(status: AppStatus | undefined): AppTone {
    return this.status.toneOf(status);
  }

  /**
   * @description Text of the state of an application (section `app-status`).
   * @param status State.
   */
  stateText(status: AppStatus | undefined): string {
    return this.i18n.getValue(`app-status.${this.status.labelKeyOf(status)}`);
  }

  /**
   * @description Explanation under the state: switched on and quiet, admin only, the errors of
   *   the last hour (with their count), unreadable; in maintenance what visitors see - the saved
   *   text (it follows the hint), else the translated default text of the page.
   * @param status State (none while loading = no text).
   * @param app Manifest of the application.
   */
  hintOf(status: AppStatus | undefined, app: AppManifest): string {
    if (!status) return '';
    const maintenance = app.maintenance?.showsMessage && status.maintenance_message ? 'hint_maintenance' : 'hint_maintenance_default';
    const key = {
      ok: 'hint_on', neutral: 'hint_admin', warning: 'hint_errors', offline: maintenance, error: 'hint_error', unknown: '',
    }[this.status.toneOf(status)];
    const text: string = key ? (this.strings[key] ?? '') : '';
    return text.replace('{count}', String(status.diagnostics?.errors_1h ?? 0));
  }

  /** Time of the newest check of the states (null before the first answer). */
  get checkedAt(): string | null {
    const times = (this.status.statuses() ?? []).map(s => s.checked_at).filter(Boolean).sort();
    return times.length ? times[times.length - 1] : null;
  }

  /**
   * @description The diagnosis of an application is unfolded (phone layout).
   * @param id Application id.
   */
  isExpanded(id: string): boolean {
    return this.expanded().has(id);
  }

  /**
   * @description Folds / unfolds the diagnosis of an application (phone layout).
   * @param id Application id.
   */
  toggleDiagnosis(id: string): void {
    const next = new Set(this.expanded());
    if (next.has(id)) next.delete(id); else next.add(id);
    this.expanded.set(next);
  }

  /** @description Texts of the page (section `apps`, merged with `shared`). */
  get strings(): any {
    return this.i18n.getMergedSection('apps');
  }

  /** @description Applications the user may open, with their landing page. */
  get cards(): AppCard[] {
    return this.modules.availableApps()
      .map(app => ({
        app,
        url: this.modules.landingUrl(app.id),
        logsUrl: app.logsPage ? this.modules.pageUrl(app.id, app.logsPage) : null,
      }))
      .filter((card): card is AppCard => card.url !== null);
  }

  /**
   * @description Text of the admin-layout section (names and descriptions of the applications).
   * @param key Key inside `admin-layout`.
   */
  layoutText(key: string): string {
    return this.i18n.getValue(`admin-layout.${key}`);
  }
}
