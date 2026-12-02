/**
 * @file system-status.component.ts
 * @path src/app/admin/core-pages/system-status/system-status.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page "Stav systému" of the core (/admin/core/system-status) - the system checks of
 *   this installation, for the sysadmin role ONLY (route sysadminGuard, menu `sysadminOnly`, API
 *   middleware `sysadmin`): a card of the shown run ("Poslední kontrola" - or an older one with
 *   "Zpět na poslední") with its state, time, kind, length and the time of the next automatic
 *   run; its results in one compact column (problems first, with the limits); the history of 7
 *   days as a grid of hours (colour = the worst result) - a click on an hour lists every run of
 *   that hour, so the one that failed can be found; the last runs; "Zkontrolovat teď" (once a
 *   minute - the button counts down; the API answers 429 with the seconds otherwise); the report
 *   of the shown run as TXT or JSON from the "⋯" menu of its card (loaded with `?export=` so the
 *   server logs the download). A
 *   newest run older than the limit shows a notice that the checks stopped running. The own
 *   e-mails of failures are chosen in My account → Preferences, not shown here.
 * @note The page refreshes itself every minute while the browser tab is visible (quietly - a
 *   failed refresh keeps the shown data), the list of a selected hour too. Of quick clicks only the
 *   answer of the last one is shown (request numbers). Only states, codes and safe values come from the API;
 *   the texts are built from the admin i18n (system-status.models.ts).
 * @note Screen readers hear only a change of the overall state (a hidden live region), never the
 *   ticking age of the card; the download items are disabled while a report downloads.
 * @dependencies DataHandler (`core/system-status`), AdminLocalizationService (section
 *   `system-status`), PageHeaderComponent, AdminIconComponent, ActionMenuBuilderComponent (the "⋯"
 *   menu of the card), StatusChecksComponent (the results), StatusHistoryGridComponent (the grid
 *   with its keyboard), AdminDatePipe, system-status.models, admin/shared-styles/status.css.
 */

import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { HttpErrorResponse } from '@angular/common/http';
import { DatePipe } from '@angular/common';
import { filter, timer } from 'rxjs';
import { DataHandler } from '../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { PageHeaderComponent } from '../../components/page-header/page-header.component';
import { AdminIconComponent } from '../../components/admin-icon/admin-icon.component';
import { ActionMenuBuilderComponent } from '../../components/builders/action-menu-builder/action-menu-builder.component';
import { StatusChecksComponent } from '../../components/status-checks/status-checks.component';
import { StatusHistoryGridComponent } from '../../components/status-history-grid/status-history-grid.component';
import { Button } from '../../../shared/interfaces/button';
import { AdminDatePipe } from '../../shared-date/admin-date.pipe';
import { adminDateFormat } from '../../shared-date/admin-date-format';
import {
  HistoryCell, SystemRun, SystemRunSummary, SystemStatusOverview,
  fillPlaceholders, reportFileName, reportJson, reportText,
} from './system-status.models';

/** Fallback of the i18n service for a missing text. */
const MISSING_TEXT = 'Cannot load text';

@Component({
  selector: 'app-system-status',
  standalone: true,
  imports: [PageHeaderComponent, AdminIconComponent, AdminDatePipe, ActionMenuBuilderComponent, StatusChecksComponent, StatusHistoryGridComponent],
  templateUrl: './system-status.component.html',
  styleUrls: ['../../shared-styles/welcome-links.css', '../../shared-styles/status.css', './system-status.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SystemStatusComponent implements OnInit {
  /** Interval of the quiet refresh (ms). */
  static readonly POLL_INTERVAL_MS = 60_000;

  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly destroyRef = inject(DestroyRef);

  /** Answer of the API (null until the first answer). */
  readonly overview = signal<SystemStatusOverview | null>(null);
  /** The first load failed (the page shows the error and "Zkusit znovu"). */
  readonly loadFailed = signal(false);
  /** A run of the history being shown instead of the newest one. */
  readonly viewed = signal<SystemRun | null>(null);
  /** "Zkontrolovat teď" is running. */
  readonly checking = signal(false);
  /** A report is being loaded. */
  readonly downloading = signal(false);
  /** Time (ms) from which the button may run the checks again. */
  readonly retryUntil = signal(0);
  /** Current time, ticking every second (the countdown of the button). */
  readonly now = signal(Date.now());
  /** Short message under the header (the button was refused …). */
  readonly notice = signal<string | null>(null);
  /** The hour of the grid whose runs are listed (null = the last runs are listed). */
  readonly hourCell = signal<HistoryCell | null>(null);
  /** Runs of the selected hour (null while loading or without an hour). */
  readonly hourRuns = signal<SystemRunSummary[] | null>(null);

  /** Number of the last request of the runs of an hour - an older answer is ignored. */
  private hourRequest = 0;
  /** Number of the last request of one run - an older answer is ignored. */
  private runRequest = 0;

  /** The shown run: the opened one of the history, else the newest. */
  readonly run = computed<SystemRun | null>(() => this.viewed() ?? this.overview()?.latest ?? null);
  /** Seconds until the button works again. */
  readonly retryIn = computed(() => Math.max(0, Math.ceil((this.retryUntil() - this.now()) / 1000)));
  /** Current minute (the grid follows the clock only once a minute). */
  private readonly minute = computed(() => Math.floor(this.now() / 60_000));
  /**
   * Time of the next automatic run (the scheduler runs at whole multiples of the interval) - null
   * without a run, when the checks stopped or when the newest run did not find the scheduler
   * running (its check not ok - no automatic run can be promised).
   */
  readonly nextRunAt = computed<Date | null>(() => {
    const overview = this.overview();
    if (!overview?.latest || overview.stale) return null;
    const scheduler = overview.latest.checks.find(check => check.key === 'scheduler');
    if (scheduler && scheduler.status !== 'ok') return null;
    const interval = Math.max(1, overview.settings.interval_minutes);
    return new Date((Math.floor(this.minute() / interval) + 1) * interval * 60_000);
  });
  /** End of the current minute (ms) - the history grid follows the clock once a minute. */
  readonly gridNow = computed(() => this.minute() * 60_000 + 59_999);

  /**
   * @description Loads the page, ticks the clock every second and refreshes quietly every minute
   *   while the browser tab is visible.
   */
  ngOnInit(): void {
    this.load();
    timer(1000, 1000).pipe(takeUntilDestroyed(this.destroyRef)).subscribe(() => this.tick());
    timer(SystemStatusComponent.POLL_INTERVAL_MS, SystemStatusComponent.POLL_INTERVAL_MS)
      .pipe(filter(() => !document.hidden), takeUntilDestroyed(this.destroyRef))
      .subscribe(() => this.refresh());
  }

  /** @description Loads the overview (the first load and "Zkusit znovu"). */
  load(): void {
    this.loadFailed.set(false);
    this.dataHandler.getQuietly<SystemStatusOverview>('core/system-status')
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: overview => this.apply(overview),
        error: () => this.loadFailed.set(true),
      });
  }

  /**
   * @description One second of the clock: the countdown of the button, the relative age of the
   *   run; the notice of a refused check goes when the countdown is over.
   */
  tick(): void {
    this.now.set(Date.now());
    if (this.notice() !== null && this.retryIn() === 0) this.notice.set(null);
  }

  /**
   * @description Quiet refresh: the overview and the runs of the selected hour (a run may have
   *   been added to it); a failure keeps the shown data.
   */
  refresh(): void {
    this.dataHandler.getQuietly<SystemStatusOverview>('core/system-status')
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({ next: overview => this.apply(overview), error: () => { /* keep the shown data */ } });
    const cell = this.hourCell();
    if (cell) this.loadHour(cell, true);
  }

  /**
   * @description Takes over an answer of the overview.
   * @param overview Answer.
   */
  private apply(overview: SystemStatusOverview): void {
    this.overview.set(overview);
    this.loadFailed.set(false);
    this.startCooldown(overview.manual_retry_after);
  }

  /**
   * @description Blocks the button for the given seconds - the clock is set to now too, so the
   *   countdown starts exactly at the seconds (not one more from an older tick).
   * @param seconds Seconds (0 = free now).
   */
  private startCooldown(seconds: number): void {
    const now = Date.now();
    this.now.set(now);
    this.retryUntil.set(now + Math.max(0, seconds) * 1000);
  }

  /**
   * @description "Zkontrolovat teď": runs the checks, shows the new run and refreshes the history;
   *   refused within the minute (429) it counts down the seconds the API sent.
   */
  checkNow(): void {
    if (this.checking() || this.retryIn() > 0) return;
    this.checking.set(true);
    this.notice.set(null);
    this.dataHandler.postQuietly<SystemRun>('core/system-status/check', {})
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: run => {
          this.checking.set(false);
          this.runRequest++;
          this.viewed.set(null);
          this.overview.update(overview => overview ? { ...overview, latest: run, stale: false } : overview);
          this.startCooldown(this.overview()?.settings.manual_cooldown_seconds ?? 60);
          this.refresh();
        },
        error: (error: HttpErrorResponse) => {
          this.checking.set(false);
          if (error.status === 429 && error.error?.error_code === 'CHECK_TOO_SOON') {
            const seconds = Math.max(1, Number(error.error.retry_after) || 60);
            this.startCooldown(seconds);
            this.notice.set(fillPlaceholders(this.text('check_too_soon') ?? '', { seconds }, this.locale));
          } else {
            this.dataHandler.reportError(error);
          }
        },
      });
  }

  /**
   * @description Opens a run (the newest one = back to the current state) and scrolls to its card.
   * @param id Id of the run.
   */
  openRun(id: number): void {
    if (id === this.overview()?.latest?.id) {
      this.showLatest();
      this.scrollToRun();
      return;
    }
    const request = ++this.runRequest;
    this.dataHandler.get<SystemRun>(`core/system-status/runs/${id}`)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: run => {
          if (request !== this.runRequest) return;
          this.viewed.set(run);
          this.scrollToRun();
        },
        error: () => { /* shown by the data handler */ },
      });
  }

  /**
   * @description Lists every run of an hour of the grid (under the grid, instead of the last runs).
   * @param cell Cell with at least one run.
   */
  selectHour(cell: HistoryCell): void {
    this.hourCell.set(cell);
    this.hourRuns.set(null);
    this.loadHour(cell, false);
  }

  /**
   * @description Loads the runs of an hour; only the answer of the last request is used (a slower
   *   answer of an hour clicked before is ignored).
   * @param cell The hour.
   * @param quiet Refresh: keep the shown list while loading and on a failure, no error message.
   */
  private loadHour(cell: HistoryCell, quiet: boolean): void {
    const request = ++this.hourRequest;
    // the hour of the API, not the local one: in a time zone like +05:30 they differ by half an hour
    const url = `core/system-status/runs?hour=${encodeURIComponent((cell.hour ?? cell.start).toISOString())}`;
    (quiet ? this.dataHandler.getQuietly<SystemRunSummary[]>(url) : this.dataHandler.get<SystemRunSummary[]>(url))
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: runs => {
          if (request === this.hourRequest) this.hourRuns.set(runs ?? []);
        },
        error: () => {
          if (request === this.hourRequest && !quiet) this.showRecent();
        },
      });
  }

  /** @description Back to the list of the last runs (an answer still on its way is ignored). */
  showRecent(): void {
    this.hourRequest++;
    this.hourCell.set(null);
    this.hourRuns.set(null);
  }

  /**
   * @description Brings the card of the shown run into view by scrolling the scrolling area of the
   *   admin (the nearest scrollable parent) - never the page itself, which would shift the whole
   *   layout of the admin (a strip under it).
   */
  private scrollToRun(): void {
    const target = document.getElementById('ss-run');
    if (!target) return;
    let parent = target.parentElement;
    while (parent && !(/(auto|scroll)/.test(getComputedStyle(parent).overflowY) && parent.scrollHeight > parent.clientHeight)) {
      parent = parent.parentElement;
    }
    if (!parent) return;
    const top = target.getBoundingClientRect().top - parent.getBoundingClientRect().top + parent.scrollTop - 12;
    parent.scrollTo({ top: Math.max(0, top), behavior: 'smooth' });
  }

  /** @description Back to the newest run (a run still on its way is ignored). */
  showLatest(): void {
    this.runRequest++;
    this.viewed.set(null);
  }

  /**
   * @description Downloads the report of the shown run: loads it with `?export=<format>` (the
   *   server writes the download to the log) and saves the file built from the answer.
   * @param format 'txt' or 'json'.
   */
  download(format: 'txt' | 'json'): void {
    const run = this.run();
    if (!run || this.downloading()) return;
    this.downloading.set(true);
    this.dataHandler.get<SystemRun>(`core/system-status/runs/${run.id}?export=${format}`)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: fresh => {
          this.downloading.set(false);
          this.saveReport(fresh, format);
        },
        error: () => this.downloading.set(false),
      });
  }

  /** @description Items of the "⋯" menu of the card: the report of the shown run. */
  get reportActions(): Button[] {
    return [
      { action: 'download_txt', label: this.strings.download_txt, class: '', disabled: this.downloading() },
      { action: 'download_json', label: this.strings.download_json, class: '', disabled: this.downloading() },
    ];
  }

  /**
   * @description An item of the "⋯" menu of the card was chosen.
   * @param action 'download_txt' or 'download_json' (anything else is ignored).
   */
  onReportAction(action: string): void {
    if (action === 'download_txt') this.download('txt');
    if (action === 'download_json') this.download('json');
  }

  /**
   * @description Builds the report file and lets the browser save it.
   * @param run The run.
   * @param format 'txt' or 'json'.
   */
  private saveReport(run: SystemRun, format: 'txt' | 'json'): void {
    const host = window.location.host;
    const generatedAt = new Date();
    const content = format === 'json'
      ? reportJson(run, host, generatedAt)
      : reportText(run, { host, generatedAt, text: key => this.text(key), locale: this.locale, formatTime: value => this.formatTime(value) });
    const blob = new Blob([content], { type: format === 'json' ? 'application/json;charset=utf-8' : 'text/plain;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = reportFileName(host, run.created_at ? new Date(run.created_at) : generatedAt, format);
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
  }

  // ── texts ───────────────────────────────────────────────────────────────────

  /** @description Texts of the page (section `system-status`, merged with `shared`). */
  get strings(): any {
    return this.i18n.getMergedSection('system-status');
  }

  /** @description Locale of the numbers and dates of the admin language. */
  get locale(): string {
    return this.i18n.getDateLocale();
  }

  /**
   * @description One text of the section, null when it has none.
   * @param key Key inside `system-status`.
   */
  text(key: string): string | null {
    const value = this.i18n.getValue(`system-status.${key}`);
    return value && value !== MISSING_TEXT ? value : null;
  }

  /**
   * @description A text of the section with its placeholders filled.
   * @param key Key inside `system-status`.
   * @param values Values of the placeholders.
   */
  fill(key: string, values: Record<string, unknown>): string {
    return fillPlaceholders(this.text(key) ?? '', values, this.locale);
  }

  /** @description Headline of the shown run: its overall state, or "no check yet". */
  get summaryTitle(): string {
    const run = this.run();
    return run ? this.text(`overall_${run.status}`) ?? run.status : this.text('overall_none') ?? '';
  }

  /** @description Heading of the results: of the last run, or of an older one with its time. */
  get resultsTitle(): string {
    const past = this.viewed();
    return past ? this.fill('section_results_past', { time: this.formatTime(past.created_at) }) : this.text('section_results_latest') ?? '';
  }

  /**
   * @description Heading of the runs of an hour ("Kontroly 1. 12. 16:00–17:00").
   * @param cell The hour.
   */
  hourTitle(cell: HistoryCell): string {
    return this.fill('section_hour', { time: this.hourRange(cell) });
  }

  /**
   * @description "1. 12. 16:00–17:00" of an hour of the grid.
   * @param cell The hour.
   */
  private hourRange(cell: HistoryCell): string {
    const start = cell.hour ?? cell.start;
    return `${this.format(start, 'd. M. HH:mm')}–${this.format(new Date(start.getTime() + 3_600_000), 'HH:mm')}`;
  }

  /**
   * @description The problems of a run: "Chyby: 1 · Varování: 2" - only the non-zero parts ('' for
   *   a run without problems).
   * @param run Run.
   */
  counts(run: SystemRunSummary): string {
    return [
      run.failed ? this.fill('counts_failed', { failed: run.failed }) : '',
      run.warnings ? this.fill('counts_warnings', { warnings: run.warnings }) : '',
    ].filter(Boolean).join(' · ');
  }

  /**
   * @description Kind of a run (automatically / by hand).
   * @param run Run.
   */
  triggerLabel(run: SystemRunSummary): string {
    return this.text(`trigger_${run.trigger}`) ?? run.trigger;
  }

  /**
   * @description A time in the format of the administration (with seconds).
   * @param value ISO text or date.
   */
  formatTime(value: string | Date | null): string {
    return this.format(value, adminDateFormat(this.i18n, 'datetime_seconds'));
  }

  /**
   * @description A date in the locale of the admin language ('' without a date).
   * @param value ISO text or date.
   * @param pattern DatePipe pattern.
   */
  private format(value: string | Date | null, pattern: string): string {
    return new DatePipe(this.locale).transform(value, pattern) ?? '';
  }

  /**
   * @description A time of day ("17:00").
   * @param value Date.
   */
  formatClock(value: Date): string {
    return this.format(value, 'HH:mm');
  }

  /**
   * @description How long ago a run was: "právě teď", "před 3 min", "před 2 h", "před 1 d".
   * @param value ISO time of the run (null = '').
   */
  age(value: string | null): string {
    if (!value) return '';
    const minutes = Math.max(0, Math.floor((this.now() - new Date(value).getTime()) / 60_000));
    if (minutes < 1) return this.text('ago_now') ?? '';
    if (minutes < 60) return this.fill('ago_minutes', { minutes });
    if (minutes < 1440) return this.fill('ago_hours', { hours: Math.floor(minutes / 60) });
    return this.fill('ago_days', { days: Math.floor(minutes / 1440) });
  }
}
