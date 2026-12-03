/**
 * @file server-detail.component.ts
 * @path src/app/apps/js-servers/admin/server-detail/server-detail.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Detail of a server of JS Servery (/admin/js-servers/servers/:id, sysadmin only):
 *   the card of the shown report ("Poslední hlášení" - or an older one with "Zpět na poslední")
 *   with the state of the server, the time and age of the report, its kind, the version and the
 *   environment of the installation; a notice when the server is blocked, silent or has not
 *   reported yet; the commands for SSH to copy; the results of the report (the shared
 *   StatusChecksComponent - a report is a run of the system status of the server); the history of
 *   7 days (the shared grid - a click lists the reports of the hour); the last reports. The "⋯" menu
 *   of the card: the shown report as TXT / JSON (loaded with `?export=` so the server logs the
 *   download; the text of Core → Stav systému), edit, a new key (shown once), block / unblock,
 *   delete (a new key and deleting ask for the own password - the interceptor of the admin).
 * @note Refreshes itself every minute while the browser tab is visible (quietly); of quick clicks
 *   only the answer of the last one is shown (request numbers). The clock of the ages moves every
 *   minute also when a refresh fails - a notice then says how old the shown data is.
 * @note The colour of the card follows the state of the server for the newest report (silent =
 *   failure colour, blocked / never = grey), the state of the report for an older one. Screen
 *   readers hear only a change of that state (a hidden live region), never the ticking ages.
 * @note A refused report newer than the last accepted one is a notice with its reason and what to
 *   do; the line at the bottom names the last refused report and when the key was changed.
 * @note Blocking asks for the own password too (the interceptor), unblocking does not.
 * @dependencies DataHandler (`js-servers/servers/{id}…`), AdminLocalizationService (sections
 *   `js-servers`, `system-status`), ConfirmDialogService, Router, PageHeaderComponent,
 *   ActionMenuBuilderComponent, StatusChecksComponent, StatusHistoryGridComponent, AdminDatePipe,
 *   ServerFormComponent, ServerCredentialsComponent, js-servers.models.
 */

import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { HttpErrorResponse } from '@angular/common/http';
import { DatePipe } from '@angular/common';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { filter, timer } from 'rxjs';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { StatusChecksComponent } from '../../../../admin/components/status-checks/status-checks.component';
import { StatusHistoryGridComponent } from '../../../../admin/components/status-history-grid/status-history-grid.component';
import { AdminDatePipe } from '../../../../admin/shared-date/admin-date.pipe';
import { Button } from '../../../../shared/interfaces/button';
import { HistoryCell, reportFileName, reportText } from '../../../../admin/core-pages/system-status/system-status.models';
import { adminDateFormat } from '../../../../admin/shared-date/admin-date-format';
import { ServerFormComponent } from '../server-form/server-form.component';
import { ServerCredentialsComponent } from '../server-credentials/server-credentials.component';
import {
  JsServer, ServerOverview, ServerReport, ServerReportSummary, ServerState, ServerWithCredentials, ageText, minutesSince, reportAsRun,
  serverReportJson, sshCommands, toGridHistory,
} from '../js-servers.models';
import { RecordAuthorshipComponent } from '../../../../admin/components/record-history/record-authorship.component';

@Component({
  selector: 'app-js-server-detail',
  standalone: true,
  imports: [RouterLink, PageHeaderComponent, ActionMenuBuilderComponent, StatusChecksComponent, StatusHistoryGridComponent, AdminDatePipe,
    ServerFormComponent, ServerCredentialsComponent, RecordAuthorshipComponent],
  templateUrl: './server-detail.component.html',
  styleUrls: ['../../../../admin/shared-styles/welcome-links.css', '../../../../admin/shared-styles/status.css', '../js-servers-states.css', './server-detail.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ServerDetailComponent implements OnInit {
  /** Interval of the quiet refresh (ms). */
  static readonly POLL_INTERVAL_MS = 60_000;
  /** How long "Zkopírováno" stays (ms). */
  static readonly COPIED_MS = 3_000;

  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly destroyRef = inject(DestroyRef);

  /** Id of the server (route). */
  readonly id = String(this.route.snapshot.paramMap.get('id'));
  /** Answer of the API (null until the first answer). */
  readonly overview = signal<ServerOverview | null>(null);
  /** The server does not exist (404). */
  readonly notFound = signal(false);
  readonly loadFailed = signal(false);
  /** A report of the history shown instead of the newest one. */
  readonly viewed = signal<ServerReport | null>(null);
  /** The selected hour of the grid and its reports (null while loading). */
  readonly hourCell = signal<HistoryCell | null>(null);
  readonly hourReports = signal<ServerReportSummary[] | null>(null);
  /** The window of editing is open. */
  readonly editing = signal(false);
  /** The new key, shown once. */
  readonly credentials = signal<ServerWithCredentials | null>(null);
  /** An action of the menu is running. */
  readonly busy = signal(false);
  /** A report is being downloaded. */
  readonly downloading = signal(false);
  /** The SSH commands were copied (null = not yet, false = the browser refused) - cleared after COPIED_MS. */
  readonly copied = signal<boolean | null>(null);
  /** Current time (ms). */
  readonly now = signal(Date.now());
  /** When the shown data was loaded (ms). */
  readonly loadedAt = signal<number | null>(null);
  /** The last refresh failed - the shown data is old (a notice says how old). */
  readonly refreshFailed = signal(false);

  /** Colour of the card: the state of the server for the newest report, of the report for an older one. */
  readonly summaryState = computed<string>(() => {
    const viewed = this.viewed();
    if (viewed) return viewed.status;
    const state = this.server()?.state;
    if (state === 'silent') return 'fail';
    if (state === 'blocked' || state === 'never' || !state) return 'none';
    return this.report()?.status ?? state;
  });

  /** The shown report: the opened one of the history, else the newest. */
  readonly report = computed<ServerReport | null>(() => this.viewed() ?? this.overview()?.latest ?? null);
  /** The server. */
  readonly server = computed<JsServer | null>(() => this.overview()?.server ?? null);
  /** The history in the shape of the shared grid. */
  readonly history = computed(() => toGridHistory(this.overview()?.history ?? []));
  /** End of the current minute (the grid follows the clock once a minute). */
  readonly gridNow = computed(() => Math.floor(this.now() / 60_000) * 60_000 + 59_999);

  /** Number of the last request of the reports of an hour / of one report - an older answer is ignored. */
  private hourRequest = 0;
  private reportRequest = 0;

  /** @description Loads the server, refreshes it every minute while the tab is visible. */
  ngOnInit(): void {
    this.load();
    timer(ServerDetailComponent.POLL_INTERVAL_MS, ServerDetailComponent.POLL_INTERVAL_MS)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(() => {
        this.now.set(Date.now());
        if (!document.hidden) this.load(true);
      });
  }

  /**
   * @description Loads the overview of the server (and the reports of the selected hour).
   * @param quiet Refresh: a failure keeps the shown data.
   */
  load(quiet = false): void {
    this.dataHandler.getQuietly<ServerOverview>(`js-servers/servers/${this.id}/reports`)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: overview => {
          this.now.set(Date.now());
          this.loadedAt.set(Date.now());
          this.overview.set(overview);
          this.loadFailed.set(false);
          this.refreshFailed.set(false);
        },
        error: (error: HttpErrorResponse) => {
          if (error.status === 404) this.notFound.set(true);
          else if (!quiet || this.overview() === null) this.loadFailed.set(true);
          else this.refreshFailed.set(true);
        },
      });
    const cell = this.hourCell();
    if (quiet && cell) this.loadHour(cell, true);
  }

  // ── history ─────────────────────────────────────────────────────────────────

  /**
   * @description Lists the reports of an hour of the grid.
   * @param cell The hour.
   */
  selectHour(cell: HistoryCell): void {
    this.hourCell.set(cell);
    this.hourReports.set(null);
    this.loadHour(cell, false);
  }

  /**
   * @description Loads the reports of an hour; only the answer of the last request counts.
   * @param cell The hour.
   * @param quiet Refresh: keeps the list on a failure.
   */
  private loadHour(cell: HistoryCell, quiet: boolean): void {
    const request = ++this.hourRequest;
    this.dataHandler.getQuietly<ServerReportSummary[]>(`js-servers/servers/${this.id}/reports/hour?hour=${encodeURIComponent((cell.hour ?? cell.start).toISOString())}`)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: reports => {
          if (request === this.hourRequest) this.hourReports.set(reports ?? []);
        },
        error: () => {
          if (request === this.hourRequest && !quiet) this.showRecent();
        },
      });
  }

  /** @description Back to the last reports. */
  showRecent(): void {
    this.hourRequest++;
    this.hourCell.set(null);
    this.hourReports.set(null);
  }

  /**
   * @description Opens a report (the newest one = back to the current state).
   * @param id Id of the report.
   */
  openReport(id: number): void {
    if (id === this.overview()?.latest?.id) {
      this.showLatest();
      return;
    }
    const request = ++this.reportRequest;
    this.dataHandler.get<ServerReport>(`js-servers/servers/${this.id}/reports/${id}`)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: report => {
          if (request === this.reportRequest) this.viewed.set(report);
        },
        error: () => { /* shown by the data handler */ },
      });
  }

  /** @description Back to the newest report. */
  showLatest(): void {
    this.reportRequest++;
    this.viewed.set(null);
  }

  // ── actions ─────────────────────────────────────────────────────────────────

  /** @description Items of the "⋯" menu of the card (the downloads only with a report). */
  get actions(): Button[] {
    const blocked = this.server()?.is_blocked ?? false;
    const downloading = this.downloading();
    const downloads: Button[] = this.report() ? [
      { action: 'download_txt', label: this.coreText('download_txt'), class: '', disabled: downloading },
      { action: 'download_json', label: this.coreText('download_json'), class: '', disabled: downloading },
    ] : [];
    return [
      ...downloads,
      { action: 'edit', label: this.strings.action_edit, class: '' },
      { action: 'key', label: this.strings.action_key, class: '' },
      { action: 'block', label: blocked ? this.strings.action_unblock : this.strings.action_block, class: '' },
      { action: 'delete', label: this.strings.action_delete, class: 'danger' },
    ];
  }

  /**
   * @description An item of the "⋯" menu was chosen.
   * @param action download_txt | download_json | edit | key | block | delete (anything else is ignored).
   */
  async onAction(action: string): Promise<void> {
    const server = this.server();
    if (!server || this.busy()) return;
    if (action === 'download_txt') this.download(server, 'txt');
    if (action === 'download_json') this.download(server, 'json');
    if (action === 'edit') this.editing.set(true);
    if (action === 'key') await this.newKey(server);
    if (action === 'block') await this.toggleBlock(server);
    if (action === 'delete') await this.remove(server);
  }

  /**
   * @description Downloads the shown report: loads it with `?export=<format>` (the server writes
   *   the download to the log of JS Servery) and saves the file built from the answer.
   * @param server The server.
   * @param format 'txt' or 'json'.
   */
  download(server: JsServer, format: 'txt' | 'json'): void {
    const report = this.report();
    if (!report || this.downloading()) return;
    this.downloading.set(true);
    this.dataHandler.get<ServerReport>(`js-servers/servers/${server.id}/reports/${report.id}?export=${format}`)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: fresh => {
          this.downloading.set(false);
          this.saveReport(server, fresh, format);
        },
        error: () => this.downloading.set(false),
      });
  }

  /**
   * @description Builds the report file (the text of Core → Stav systému with the version and the
   *   environment of the installation, or JSON) and lets the browser save it.
   * @param server The server.
   * @param report The report.
   * @param format 'txt' or 'json'.
   */
  private saveReport(server: JsServer, report: ServerReport, format: 'txt' | 'json'): void {
    const generatedAt = new Date();
    const run = reportAsRun(report);
    let content: string;
    if (format === 'json') {
      content = serverReportJson(server, report, generatedAt);
    } else {
      const locale = this.i18n.getDateLocale();
      const lines = reportText(run, {
        host: server.domain, generatedAt, locale, text: key => this.coreTextOrNull(key),
        formatTime: value => new DatePipe(locale).transform(value, adminDateFormat(this.i18n, 'datetime_seconds')) ?? '',
      }).split('\n');
      lines.splice(1, 0, `${this.fill('version', { version: report.version })} · ${report.environment}`);
      content = lines.join('\n');
    }
    const blob = new Blob([content], { type: format === 'json' ? 'application/json;charset=utf-8' : 'text/plain;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = reportFileName(server.domain, new Date(run.created_at ?? generatedAt), format);
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
  }

  /**
   * @description The server was edited.
   * @param result The saved server.
   */
  onEdited(result: ServerWithCredentials | JsServer): void {
    this.editing.set(false);
    if (!('credentials' in result)) {
      this.overview.update(overview => overview ? { ...overview, server: result } : overview);
    }
  }

  /**
   * @description A new key of the server (after a confirmation and the own password) - shown once.
   * @param server The server.
   */
  private async newKey(server: JsServer): Promise<void> {
    if (!await this.confirm.open(this.strings.key_confirm_title, this.fill('key_confirm_text', { name: server.name }), { confirm: this.strings.action_key })) return;
    this.busy.set(true);
    this.dataHandler.post<ServerWithCredentials>(`js-servers/servers/${server.id}/key`, {})
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: result => {
          this.busy.set(false);
          this.credentials.set(result);
          // the actions exist only on the loaded page
          this.overview.update(overview => ({ ...overview!, server: result.server }));
        },
        error: () => this.busy.set(false),
      });
  }

  /**
   * @description Blocks the server (its reports are refused) or lets it report again.
   * @param server The server.
   */
  private async toggleBlock(server: JsServer): Promise<void> {
    const block = !server.is_blocked;
    const title = block ? this.strings.block_confirm_title : this.strings.unblock_confirm_title;
    const text = this.fill(block ? 'block_confirm_text' : 'unblock_confirm_text', { name: server.name });
    if (!await this.confirm.open(title, text, { confirm: block ? this.strings.action_block : this.strings.action_unblock })) return;
    this.busy.set(true);
    this.dataHandler.put<JsServer>(`js-servers/servers/${server.id}/block`, { blocked: block })
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: saved => {
          this.busy.set(false);
          this.overview.update(overview => ({ ...overview!, server: saved }));
        },
        error: () => this.busy.set(false),
      });
  }

  /**
   * @description Deletes the server (after a confirmation and the own password) and goes back to
   *   the list.
   * @param server The server.
   */
  private async remove(server: JsServer): Promise<void> {
    if (!await this.confirm.open(this.strings.delete_confirm_title, this.fill('delete_confirm_text', { name: server.name }), { confirm: this.strings.action_delete })) return;
    this.busy.set(true);
    this.dataHandler.delete(`js-servers/servers/${server.id}`)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: () => {
          this.busy.set(false);
          this.router.navigate(['/admin/js-servers/servers']);
        },
        error: () => this.busy.set(false),
      });
  }

  /** @description Copies the commands for SSH. */
  async copySsh(): Promise<void> {
    const server = this.server();
    if (!server) return;
    try {
      await navigator.clipboard.writeText(sshCommands(server.domain));
      this.copied.set(true);
    } catch {
      this.copied.set(false);
    }
    setTimeout(() => this.copied.set(null), ServerDetailComponent.COPIED_MS);
  }

  // ── texts ───────────────────────────────────────────────────────────────────

  /** @description Texts of the section `js-servers`. */
  get strings(): any {
    return this.i18n.getMergedSection('js-servers');
  }

  /**
   * @description The commands for SSH of the server.
   * @param server The server.
   */
  ssh(server: JsServer): string {
    return sshCommands(server.domain);
  }

  /**
   * @description Name of a state of the server.
   * @param state State.
   */
  stateLabel(state: ServerState): string {
    return this.text(`state_${state}`) ?? state;
  }

  /** @description Headline of the card: the state of the shown report, of the server without one. */
  get title(): string {
    const viewed = this.viewed();
    if (viewed) return this.statusText(viewed.status);
    const server = this.server();
    return server ? this.stateLabel(server.state) : '';
  }

  /**
   * @description Name of the state of a report ("Vše v pořádku" / "Varování" / "Chyba").
   * @param status State of a report.
   */
  statusText(status: string): string {
    const value = this.i18n.getValue(`system-status.overall_${status}`);
    return value && value !== 'Cannot load text' ? value : status;
  }

  /**
   * @description Kind of a run of the server (automaticky / ručně / záložně).
   * @param report Report.
   */
  triggerLabel(report: ServerReportSummary): string {
    const value = this.i18n.getValue(`system-status.trigger_${report.trigger}`);
    return value && value !== 'Cannot load text' ? value : report.trigger;
  }

  /**
   * @description "Chyby: 1 · Varování: 2" of a report ('' without problems).
   * @param report Report.
   */
  counts(report: ServerReportSummary): string {
    return [
      report.failed ? this.fill('counts_failed', { failed: report.failed }) : '',
      report.warnings ? this.fill('counts_warnings', { warnings: report.warnings }) : '',
    ].filter(Boolean).join(' · ');
  }

  /** @description The notice of old data: "Could not refresh - the state is from 3 min ago." */
  staleText(): string {
    const loaded = this.loadedAt();
    return this.fill('stale_data', { age: loaded === null ? '' : this.ago(new Date(loaded).toISOString()) });
  }

  /**
   * @description The notice of a refused report: only when it is newer than the last accepted
   *   one (else the server reports fine again), with its reason and what to do; null otherwise.
   * @param server The server.
   */
  refusalNote(server: JsServer): string | null {
    if (!server.refused_at || !server.refused_reason) return null;
    if (server.last_report_at && Date.parse(server.last_report_at) >= Date.parse(server.refused_at)) return null;
    return this.fill('refused_note', { time: this.ago(server.refused_at), reason: this.text(`refused_reason_${server.refused_reason}`) ?? server.refused_reason });
  }

  /**
   * @description The line at the bottom: the id, the last refused report, when the key changed.
   * @param server The server.
   */
  infoLine(server: JsServer): string {
    const parts = [this.fill('server_info', { id: server.report_id })];
    if (server.refused_at && server.refused_reason) {
      parts.push(this.fill('refused_info', { time: this.ago(server.refused_at), reason: this.text(`refused_short_${server.refused_reason}`) ?? server.refused_reason }));
    }
    if (server.secret_rotated_at) parts.push(this.fill('key_changed', { time: this.ago(server.secret_rotated_at) }));
    return parts.join(' · ');
  }

  /**
   * @description How long ago ("před 3 min"), '' without a time.
   * @param iso ISO time.
   */
  ago(iso: string | null): string {
    const minutes = minutesSince(iso, this.now());
    if (minutes === null) return '';
    const age = ageText(minutes);
    return this.fill(age.key, age.values);
  }

  /**
   * @description Heading of the reports of an hour ("Hlášení 1. 12. 16:00–17:00").
   * @param cell The hour.
   */
  hourTitle(cell: HistoryCell): string {
    const start = cell.hour ?? cell.start;
    const format = (value: Date, pattern: string) => String(new DatePipe(this.i18n.getDateLocale()).transform(value, pattern));
    return this.fill('section_hour', { time: `${format(start, 'd. M. HH:mm')}–${format(new Date(start.getTime() + 3_600_000), 'HH:mm')}` });
  }

  /**
   * @description A text with its placeholders filled.
   * @param key Key inside `js-servers`.
   * @param values Values of the placeholders.
   */
  fill(key: string, values: Record<string, string | number>): string {
    return Object.entries(values).reduce((text, [name, value]) => text.split(`{${name}}`).join(String(value)), this.text(key) ?? '');
  }

  /**
   * @description A text of the core section `system-status` (the shared report), the key without it.
   * @param key Key inside `system-status`.
   */
  coreText(key: string): string {
    return this.coreTextOrNull(key) ?? key;
  }

  /**
   * @description A text of the core section `system-status`, null when it has none.
   * @param key Key inside `system-status`.
   */
  private coreTextOrNull(key: string): string | null {
    const value = this.i18n.getValue(`system-status.${key}`);
    return value && value !== 'Cannot load text' ? value : null;
  }

  /**
   * @description One text of the section, null when it has none.
   * @param key Key inside `js-servers`.
   */
  text(key: string): string | null {
    const value = this.i18n.getValue(`js-servers.${key}`);
    return value && value !== 'Cannot load text' ? value : null;
  }
}
