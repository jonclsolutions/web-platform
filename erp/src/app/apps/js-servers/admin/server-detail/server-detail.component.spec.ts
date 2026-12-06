/**
 * @file server-detail.component.spec.ts
 * @path src/app/apps/js-servers/admin/server-detail/server-detail.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ServerDetailComponent (JS Servery → a server): the card of the last
 *   report, the notices of a blocked / silent / new server, the SSH commands with copying, the
 *   results and the grid (shared components), the last reports and the reports of an hour, an older
 *   report and back, only the answer of the last click; the "⋯" actions (download TXT / JSON, edit,
 *   a new key shown once, block / unblock, delete) with their confirmations; a missing server, a failed load and the
 *   quiet refresh.
 * @dependencies src/testing/admin-test-helpers.ts (data handler, i18n, confirm dialog stubs).
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, tick } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { ActivatedRoute, Router, convertToParamMap } from '@angular/router';
import { Subject, of, throwError } from 'rxjs';

import { ServerDetailComponent } from './server-detail.component';
import { JsServer, ServerOverview, ServerReport, ServerReportSummary } from '../js-servers.models';
import { HistoryCell } from '../../../../admin/core-pages/system-status/system-status.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ServerDetailComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ServerDetailComponent>;
  let el: HTMLElement;

  const iso = (minutesAgo: number) => new Date(Date.now() - minutesAgo * 60_000).toISOString();
  const hourStart = (offsetHours: number) => { const d = new Date(); d.setMinutes(0, 0, 0); d.setHours(d.getHours() - offsetHours); return d.toISOString(); };
  const server = (patch: Partial<JsServer> = {}): JsServer => ({
    id: 5, name: 'Firma', domain: 'firma.cz', report_id: 'srv_0123456789abcdef01234567', is_blocked: false, state: 'fail', secret_rotated_at: null,
    last_report_at: iso(2), last_status: 'fail', last_version: '2026.12.1', last_failed: 1, last_warnings: 1, created_at: null, updated_at: null, ...patch,
  });
  const latest: ServerReport = {
    id: 30, status: 'fail', trigger: 'schedule', received_at: iso(2), run_at: iso(2), duration_ms: 400, version: '2026.12.1', environment: 'production',
    failed: 1, warnings: 1, checks: [{ key: 'disk_space', status: 'fail', code: 'critical', values: { free_percent: 3 } }, { key: 'mail', status: 'warn', code: 'failed', values: { count: 1 } }],
  };
  const older: ServerReport = { ...latest, id: 12, status: 'ok', failed: 0, warnings: 0, trigger: 'manual', received_at: iso(180), checks: [{ key: 'disk_space', status: 'ok', code: 'ok', values: {} }] };
  const summary = (report: ServerReport): ServerReportSummary => { const { checks, ...rest } = report; return rest; };
  const overview = (patch: Partial<ServerOverview> = {}): ServerOverview => ({
    server: server(), latest,
    history: [{ hour: hourStart(0), status: 'fail', runs: 2, report_id: 30 }, { hour: hourStart(3), status: 'ok', runs: 6, report_id: 12 }],
    recent: [summary(latest), summary(older)], settings: { retention_days: 7, silent_after_minutes: 30 }, ...patch,
  });
  const texts: Record<string, string> = {
    'js-servers.state_fail': 'Chyba', 'js-servers.state_ok': 'V pořádku', 'js-servers.ago_minutes': 'před {minutes} min', 'js-servers.ago_hours': 'před {hours} h',
    'js-servers.ago_days': 'před {days} d', 'js-servers.ago_now': 'právě teď', 'js-servers.counts_failed': 'Chyby: {failed}', 'js-servers.counts_warnings': 'Varování: {warnings}',
    'js-servers.note_silent': 'Neozval se – {time}.', 'js-servers.version': 'verze {version}', 'js-servers.section_hour': 'Hlášení {time}',
    'js-servers.section_history': 'Historie {days} dní', 'js-servers.server_info': 'ID serveru: {id}', 'js-servers.key_confirm_text': 'Klíč {name}?',
    'js-servers.block_confirm_text': 'Blokovat {name}?', 'js-servers.unblock_confirm_text': 'Odblokovat {name}?', 'js-servers.delete_confirm_text': 'Smazat {name}?',
    'system-status.overall_fail': 'Chyba', 'system-status.overall_ok': 'Vše v pořádku', 'system-status.trigger_schedule': 'automaticky',
    'system-status.report_title': 'Stav systému – {host}', 'system-status.download_txt': 'Stáhnout zprávu (TXT)',
    'js-servers.stale_data': 'Neobnoveno – stav {age}.', 'js-servers.refused_note': 'Odmítnuto {time}: {reason}',
    'js-servers.refused_reason_signature': 'neplatný podpis.', 'js-servers.refused_info': 'Odmítnuto: {time} ({reason})',
    'js-servers.refused_short_signature': 'podpis', 'js-servers.key_changed': 'Klíč změněn: {time}', 'js-servers.state_silent': 'Neozval se',
  };

  /** Renders the detail with the answer of GET js-servers/servers/5/reports. */
  const render = (answer: ServerOverview = overview()) => {
    (ctx.dataHandler as any).getQuietly.and.returnValue(of(answer));
    fixture.detectChanges();
    el = fixture.nativeElement;
  };

  beforeEach(async () => {
    ctx = createAdminTestContext({ granted: 'all' });
    ctx.i18n.getValue.and.callFake((path: string) => texts[path] ?? 'Cannot load text');
    ctx.i18n.getMergedSection.and.returnValue(new Proxy({}, { get: (_, key) => `js-servers.${String(key)}` }));
    await TestBed.configureTestingModule({
      imports: [ServerDetailComponent],
      providers: [...ctx.providers, { provide: ActivatedRoute, useValue: { snapshot: { paramMap: convertToParamMap({ id: '5' }) } } }],
    }).compileComponents();
    fixture = TestBed.createComponent(ServerDetailComponent);
  });

  afterEach(() => fixture.destroy());

  /**
   * @description The own note of the server (issue #89) under the header with its lines.
   * @input A server with a note of two lines.
   * @output The note tile beside the report, above SSH (its label and text).
   */
  it('shows the own note of the server', () => {
    render(overview({ server: server({ note: 'Hosting Wedos\nSpravuje Petr' }) }));
    const tile = el.querySelector('.jsd-side .jsd-tile--note')!;
    expect(tile.querySelector('.jsd-tile-label')!.textContent).toBe('js-servers.note_label');
    expect(tile.querySelector('.jsd-note')!.textContent).toBe('Hosting Wedos\nSpravuje Petr');
    expect(tile.nextElementSibling!.classList).toContain('jsd-ssh');
  });

  /**
   * @description The page of a failing server: the name and domain in the header; the card of the
   *   last report (state, problems, time + age, kind, version, environment) with the "⋯" menu; the
   *   SSH commands; the results (shared list); the grid (shared, 2 hours); the last reports; the id.
   * @input The overview of Firma (last report fail, 2 min old).
   * @output GET js-servers/servers/5/reports; title 'Firma'; card 'Chyba · Chyby: 1 · Varování: 1';
   *   meta with '(před 2 min)', 'automaticky', 'verze 2026.12.1', 'production'; SSH 2 lines; 2
   *   checks; 2 grid buttons; 2 report rows (the first current); 'ID serveru: srv_…'; no notice.
   */
  it('shows the last report of the server', () => {
    render();

    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith('js-servers/servers/5/reports');
    expect(el.querySelector('app-page-header')!.textContent).toContain('Firma');
    expect(el.querySelector('.jsd-note')).toBeNull();
    expect(el.querySelector('app-page-header')!.textContent).toContain('firma.cz');
    expect(el.querySelector('.jsd-grid > .ss-summary + .jsd-side > .jsd-ssh')).not.toBeNull();
    expect(el.querySelector('.ss-summary-title')!.textContent!.replace(/\s+/g, ' ').trim()).toBe('Chyba · Chyby: 1 · Varování: 1');
    const meta = el.querySelector('.ss-summary-meta')!.textContent!;
    for (const part of ['(před 2 min)', 'automaticky', 'verze 2026.12.1', 'production']) expect(meta).toContain(part);
    expect(el.querySelector('.ss-summary-menu .action-menu-trigger')).not.toBeNull();
    expect(el.querySelector('.jsd-ssh-code')!.textContent).toBe('ssh deploy@firma.cz\ncd /srv/app && ./deploy.sh status');
    expect(el.querySelectorAll('app-status-checks .ss-check').length).toBe(2);
    expect(el.querySelectorAll('app-status-history-grid button.ss-cell').length).toBe(2);
    expect(el.querySelectorAll('.ss-recent-row').length).toBe(2);
    expect(el.querySelector('.ss-recent-row')!.getAttribute('aria-current')).toBe('true');
    expect(el.querySelector('.jsd-info')!.textContent!.trim()).toBe('ID serveru: srv_0123456789abcdef01234567');
    expect(el.querySelector('.ss-note')).toBeNull();
  });

  /**
   * @description The notices: blocked, silent (with the age of the last report), never reported
   *   (no card meta, no results, no recent reports).
   * @input state blocked; silent 45 min; never without reports.
   * @output note_blocked; 'Neozval se – před 45 min.'; note_never + no_report_yet + recent_empty.
   */
  it('tells when the server is blocked, silent or new', () => {
    render(overview({ server: server({ state: 'blocked', is_blocked: true }) }));
    expect(el.querySelector('.ss-note')!.textContent!.trim()).toBe('js-servers.note_blocked');

    fixture.componentInstance.overview.set(overview({ server: server({ state: 'silent', last_report_at: iso(45) }) }));
    fixture.componentInstance.now.set(Date.now());
    fixture.detectChanges();
    expect(el.querySelector('.ss-note--fail')!.textContent!.trim()).toBe('Neozval se – před 45 min.');

    fixture.componentInstance.overview.set(overview({ server: server({ state: 'never', last_report_at: null }), latest: null, history: [], recent: [] }));
    fixture.detectChanges();
    expect(el.querySelector('.ss-note')!.textContent!.trim()).toBe('js-servers.note_never');
    expect(el.querySelector('.ss-summary-meta')!.textContent!.trim()).toBe('js-servers.no_report_yet');
    expect(el.querySelector('app-status-checks')).toBeNull();
    expect(el.querySelector('.ss-empty')!.textContent!.trim()).toBe('js-servers.recent_empty');
    expect(fixture.componentInstance.title).toBe('never');
  });

  /**
   * @description An older report opens from the list (card "Starší hlášení", its results, way back);
   *   the newest one needs no request; only the answer of the last click counts.
   * @input Click the second row; back; openReport(30); open 12 and back before it answers.
   * @output GET …/reports/12; past label, title 'Vše v pořádku', 1 check; back: 2 checks; one
   *   request for 30 none; the late answer ignored.
   */
  it('opens an older report and goes back', () => {
    render();
    (ctx.dataHandler as any).get.and.returnValue(of(older));
    (el.querySelectorAll('.ss-recent-row')[1] as HTMLButtonElement).click();
    fixture.detectChanges();

    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('js-servers/servers/5/reports/12');
    expect(el.querySelector('.ss-summary-label')!.textContent!.trim()).toBe('js-servers.past_label');
    expect(el.querySelector('.ss-summary-title')!.textContent!.trim()).toBe('Vše v pořádku');
    expect(el.querySelectorAll('app-status-checks .ss-check').length).toBe(1);

    (el.querySelector('.ss-summary-side .ss-btn') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(el.querySelectorAll('app-status-checks .ss-check').length).toBe(2);
    fixture.componentInstance.openReport(30);
    expect((ctx.dataHandler as any).get).toHaveBeenCalledTimes(1);

    const late = new Subject<ServerReport>();
    (ctx.dataHandler as any).get.and.returnValue(late);
    fixture.componentInstance.openReport(12);
    fixture.componentInstance.showLatest();
    late.next(older);
    expect(fixture.componentInstance.viewed()).toBeNull();
    (ctx.dataHandler as any).get.and.returnValue(throwError(() => new HttpErrorResponse({ status: 404 })));
    fixture.componentInstance.openReport(12);
    expect(fixture.componentInstance.viewed()).toBeNull();
  });

  /**
   * @description A click on an hour lists its reports (the hour of the API), with the way back;
   *   an empty hour says so; a failed request goes back to the last reports; a slower answer of an
   *   earlier hour is ignored; the minute refresh reloads the selected hour quietly.
   * @input Click the ok cell; back; an empty answer; a failing one; two hours with the first late;
   *   a selected hour and load(true).
   * @output GET …/reports/hour?hour=<ISO>; heading 'Hlášení …'; rows; recent again; hour_empty;
   *   recent; the second hour's list; a quiet reload of the hour.
   */
  it('lists the reports of an hour', () => {
    render();
    const page = fixture.componentInstance;
    const okCell = () => el.querySelector('app-status-history-grid button.ss-cell--ok') as HTMLButtonElement;
    (ctx.dataHandler as any).getQuietly.and.callFake((url: string) => of(url.includes('/hour?') ? [summary(older)] : overview()));

    okCell().click();
    fixture.detectChanges();
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith(`js-servers/servers/5/reports/hour?hour=${encodeURIComponent(hourStart(3))}`);
    expect(el.querySelector('.ss-list-head .wp-section-title')!.textContent!.trim()).toMatch(/^Hlášení \d+\. \d+\. \d{2}:00–\d{2}:00$/);
    expect(el.querySelectorAll('.ss-recent-row').length).toBe(1);
    (el.querySelector('.ss-list-head .ss-link') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(el.querySelectorAll('.ss-recent-row').length).toBe(2);

    (ctx.dataHandler as any).getQuietly.and.returnValue(of(null));
    okCell().click();
    fixture.detectChanges();
    expect(el.querySelector('.ss-empty')!.textContent!.trim()).toBe('js-servers.hour_empty');
    (ctx.dataHandler as any).getQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status: 422 })));
    okCell().click();
    expect(page.hourCell()).toBeNull();

    const answers: Subject<ServerReportSummary[]>[] = [];
    (ctx.dataHandler as any).getQuietly.and.callFake(() => { const s = new Subject<ServerReportSummary[]>(); answers.push(s); return s; });
    const cell = (hours: number): HistoryCell => ({ start: new Date(hourStart(hours)), hour: new Date(hourStart(hours)), status: 'ok', runs: 1, runId: 1 });
    page.selectHour(cell(3));
    page.selectHour({ ...cell(0), hour: null });
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith(`js-servers/servers/5/reports/hour?hour=${encodeURIComponent(hourStart(0))}`);
    expect(page.hourTitle({ ...cell(0), hour: null })).toBe(page.hourTitle(cell(0)));
    answers[1].next([summary(latest)]);
    answers[0].next([summary(older), summary(older)]);
    expect(page.hourReports()!.length).toBe(1);

    (ctx.dataHandler as any).getQuietly.and.callFake((url: string) => url.includes('/hour?') ? throwError(() => new HttpErrorResponse({ status: 0 })) : of(overview()));
    page.load(true);
    expect(page.hourCell()).not.toBeNull();
  });

  /**
   * @description Copying the SSH commands: done; refused by the browser; without a server nothing.
   * @input writeText resolves; rejects; no overview.
   * @output copied true + the two lines; copied false; no call.
   */
  it('copies the SSH commands', async () => {
    render();
    const write = spyOn(navigator.clipboard, 'writeText').and.returnValue(Promise.resolve());
    await fixture.componentInstance.copySsh();
    fixture.detectChanges();
    expect(write).toHaveBeenCalledWith('ssh deploy@firma.cz\ncd /srv/app && ./deploy.sh status');
    expect(el.querySelector('.jsd-copied')!.textContent!.trim()).toBe('js-servers.copied');
    write.and.returnValue(Promise.reject(new Error('denied')));
    await fixture.componentInstance.copySsh();
    fixture.detectChanges();
    expect(el.querySelector('.jsd-copied--failed')).not.toBeNull();

    fixture.componentInstance.overview.set(null);
    write.calls.reset();
    await fixture.componentInstance.copySsh();
    expect(write).not.toHaveBeenCalled();
  });

  /**
   * @description The "⋯" actions: edit opens the form and takes the saved server; a new key asks
   *   first, POSTs and shows the key once; block / unblock ask and PUT; delete asks, DELETEs and
   *   goes back to the list; a refused confirmation does nothing; failures free the page.
   * @input The menu items; each action; confirm false for one; failing requests.
   * @output Items download_txt / download_json / edit / key / block / delete (unblock for a blocked
   *   server; without a report no downloads); requests and results as above.
   */
  it('runs the actions of the server', async () => {
    render();
    const page = fixture.componentInstance;
    const navigate = spyOn(TestBed.inject(Router), 'navigate').and.returnValue(Promise.resolve(true));
    expect(page.actions.map(a => a.action)).toEqual(['download_txt', 'download_json', 'edit', 'key', 'block', 'delete']);
    expect(page.actions[4].label).toBe('js-servers.action_block');

    await page.onAction('edit');
    fixture.detectChanges();
    expect(el.querySelector('app-js-server-form')).not.toBeNull();
    page.onEdited(server({ name: 'Firma 2' }));
    fixture.detectChanges();
    expect([page.editing(), page.server()!.name]).toEqual([false, 'Firma 2']);
    page.onEdited({ server: server(), credentials: { report_id: 'x', key: 'k', url: 'u', env: 'e' } });
    expect(page.server()!.name).toBe('Firma 2');

    const rotated = { server: server({ secret_rotated_at: iso(0) }), credentials: { report_id: 'srv_x', key: 'k', url: 'u', env: 'e' } };
    (ctx.dataHandler as any).post.and.returnValue(of(rotated));
    await page.onAction('key');
    fixture.detectChanges();
    expect(ctx.confirm.open).toHaveBeenCalledWith('js-servers.key_confirm_title', 'Klíč Firma 2?', { confirm: 'js-servers.action_key' });
    expect((ctx.dataHandler as any).post).toHaveBeenCalledWith('js-servers/servers/5/key', {});
    expect(el.querySelector('app-js-server-credentials')).not.toBeNull();
    page.credentials.set(null);

    (ctx.dataHandler as any).put.and.returnValue(of(server({ is_blocked: true, state: 'blocked' })));
    await page.onAction('block');
    expect((ctx.dataHandler as any).put).toHaveBeenCalledWith('js-servers/servers/5/block', { blocked: true });
    expect(page.actions[4].label).toBe('js-servers.action_unblock');
    (ctx.dataHandler as any).put.and.returnValue(of(server()));
    await page.onAction('block');
    expect((ctx.dataHandler as any).put).toHaveBeenCalledWith('js-servers/servers/5/block', { blocked: false });
    expect(ctx.confirm.open).toHaveBeenCalledWith('js-servers.unblock_confirm_title', 'Odblokovat Firma?', { confirm: 'js-servers.action_unblock' });

    (ctx.dataHandler as any).delete.and.returnValue(of(null));
    await page.onAction('delete');
    expect((ctx.dataHandler as any).delete).toHaveBeenCalledWith('js-servers/servers/5');
    expect(navigate).toHaveBeenCalledWith(['/admin/js-servers/servers']);

    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    (ctx.dataHandler as any).post.calls.reset();
    for (const action of ['key', 'block', 'delete']) await page.onAction(action);
    expect((ctx.dataHandler as any).post).not.toHaveBeenCalled();
    await page.onAction('nothing');

    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    (ctx.dataHandler as any).post.and.returnValue(throwError(() => new HttpErrorResponse({ status: 403 })));
    (ctx.dataHandler as any).put.and.returnValue(throwError(() => new HttpErrorResponse({ status: 500 })));
    (ctx.dataHandler as any).delete.and.returnValue(throwError(() => new HttpErrorResponse({ status: 500 })));
    for (const action of ['key', 'block', 'delete']) {
      await page.onAction(action);
      expect(page.busy()).withContext(action).toBeFalse();
    }
    page.busy.set(true);
    ctx.confirm.open.calls.reset();
    await page.onAction('key');
    expect(ctx.confirm.open).not.toHaveBeenCalled();
    page.overview.set(null);
    page.busy.set(false);
    await page.onAction('key');
    expect(ctx.confirm.open).not.toHaveBeenCalled();
    page.onEdited(server());
    expect(page.overview()).toBeNull();
    expect(page.actions.map(a => a.action)).toEqual(['edit', 'key', 'block', 'delete']);
    expect(page.actions[2].label).toBe('js-servers.action_block');
  });

  /**
   * @description The shown report is downloaded from the "⋯" menu: loaded with `?export=` (logged
   *   by the server) and saved - TXT as the text of Core → Stav systému with the domain, the
   *   version and the environment; JSON with the server (no key) and the report; nothing while a
   *   download runs or without a report; a failed download frees the menu; a report without the
   *   time of its run is named by when it came.
   * @input Menu → TXT; → JSON; a download running; no report; a failing request; a report without
   *   run_at; a report without any time.
   * @output GET …/reports/30?export=txt / json; the text has the title with firma.cz, 'verze 2026.12.1
   *   · production' as its 2nd line and the checks; the JSON has server.domain and report.id, no
   *   secret; names 'stav-systemu-firma.cz-….txt' / '.json'; no more requests; downloading false;
   *   named by received_at; named by the time of the download.
   */
  it('downloads the shown report', async () => {
    render();
    const page = fixture.componentInstance;
    const blobs: Blob[] = [];
    spyOn(URL, 'createObjectURL').and.callFake((blob: Blob | MediaSource) => { blobs.push(blob as Blob); return 'blob:test'; });
    spyOn(URL, 'revokeObjectURL');
    const names: string[] = [];
    spyOn(HTMLAnchorElement.prototype, 'click').and.callFake(function (this: HTMLAnchorElement) { names.push(this.download); });
    (ctx.dataHandler as any).get.and.returnValue(of(latest));

    expect(page.actions.slice(0, 2).map(a => a.label)).toEqual(['Stáhnout zprávu (TXT)', 'download_json']);
    await page.onAction('download_txt');
    await page.onAction('download_json');

    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('js-servers/servers/5/reports/30?export=txt');
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('js-servers/servers/5/reports/30?export=json');
    const text = await blobs[0].text();
    const lines = text.split('\n');
    expect(lines[0]).toBe('Stav systému – firma.cz');
    expect(lines[1]).toBe('verze 2026.12.1 · production');
    expect(text).toContain('disk_space');
    const json = JSON.parse(await blobs[1].text());
    expect([json.server.domain, json.report.id, JSON.stringify(json).includes('secret')]).toEqual(['firma.cz', 30, false]);
    expect(names[0]).toMatch(/^stav-systemu-firma\.cz-\d{4}-\d{2}-\d{2}-\d{4}\.txt$/);
    expect(names[1]).toMatch(/\.json$/);
    expect(URL.revokeObjectURL).toHaveBeenCalledTimes(2);

    page.downloading.set(true);
    page.download(server(), 'txt');
    page.downloading.set(false);
    page.overview.set({ ...overview(), latest: null });
    page.download(server(), 'txt');
    expect((ctx.dataHandler as any).get).toHaveBeenCalledTimes(2);

    page.overview.set(overview());
    (ctx.dataHandler as any).get.and.returnValue(throwError(() => new HttpErrorResponse({ status: 500 })));
    page.download(server(), 'txt');
    expect(page.downloading()).toBeFalse();

    (ctx.dataHandler as any).get.and.returnValue(of({ ...latest, run_at: null, received_at: '2026-12-01T10:05:00Z' }));
    page.download(server(), 'json');
    expect(names[2]).toMatch(/^stav-systemu-firma\.cz-2026-12-01-\d{4}\.json$/);

    // no time at all (never sent by the API): the time of the download, an empty time in the text
    (ctx.dataHandler as any).get.and.returnValue(of({ ...latest, run_at: null, received_at: null }));
    page.download(server(), 'txt');
    expect(names[3]).toMatch(/^stav-systemu-firma\.cz-\d{4}-\d{2}-\d{2}-\d{4}\.txt$/);
  });

  /**
   * @description A missing server (404) says so; another failure offers a retry; a failed quiet
   *   refresh keeps the page; the page refreshes every minute while visible.
   * @input 404; 500 then retry; a quiet failure; 60 s visible, 60 s hidden.
   * @output not_found (no history, no title); load_failed + retry loads; page kept; getQuietly
   *   2× then still 2×.
   */
  it('handles a missing server and refreshes', fakeAsync(() => {
    (ctx.dataHandler as any).getQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status: 404 })));
    fixture.detectChanges();
    el = fixture.nativeElement;
    expect(el.querySelector('.ss-note--fail')!.textContent!.trim()).toBe('js-servers.not_found');

    expect([fixture.componentInstance.history(), fixture.componentInstance.title]).toEqual([[], '']);
    fixture.componentInstance.notFound.set(false);
    (ctx.dataHandler as any).getQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status: 500 })));
    fixture.componentInstance.load();
    fixture.detectChanges();
    expect(el.querySelector('.ss-note--fail')!.textContent).toContain('js-servers.load_failed');
    (ctx.dataHandler as any).getQuietly.and.returnValue(of(overview()));
    (el.querySelector('.ss-note--fail .ss-link') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(el.querySelector('.ss-summary')).not.toBeNull();

    (ctx.dataHandler as any).getQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status: 0 })));
    fixture.componentInstance.load(true);
    expect(fixture.componentInstance.loadFailed()).toBeFalse();

    (ctx.dataHandler as any).getQuietly.calls.reset();
    (ctx.dataHandler as any).getQuietly.and.returnValue(of(overview()));
    tick(60_000);
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledTimes(1);
    spyOnProperty(document, 'hidden').and.returnValue(true);
    tick(60_000);
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledTimes(1);
    discardPeriodicTasks();
  }));

  /**
   * @description The colour of the card follows the state of the server for the newest report
   *   (silent = failure colour, blocked / never = grey, else the report), the report for an older
   *   one; screen readers hear the state from a hidden live region, the card itself is not live.
   * @input fail; silent with an ok report; blocked; never; ok server with a warn report; an older
   *   report opened; no data.
   * @output ss-summary--fail, --fail, --none, --none, --warn, the older report's ok, 'none'; the
   *   live region 'Chyba' / 'Neozval se'; the card without aria-live.
   */
  it('colours the card by the state of the server', () => {
    render();
    const page = fixture.componentInstance;
    const card = () => el.querySelector('.ss-summary')!.className;
    const live = () => el.querySelector('.ss-visually-hidden[aria-live="polite"]')!.textContent!.trim();
    expect(card()).toContain('ss-summary--fail');
    expect(live()).toBe('Chyba');
    expect(el.querySelector('.ss-summary')!.hasAttribute('aria-live')).toBeFalse();

    const show = (patch: Partial<JsServer>, report: ServerReport | null = { ...latest, status: 'ok' }) => {
      page.overview.set(overview({ server: server(patch), latest: report }));
      fixture.detectChanges();
    };
    show({ state: 'silent', last_report_at: iso(50) });
    expect([card().includes('ss-summary--fail'), live()]).toEqual([true, 'Neozval se']);
    show({ state: 'blocked', is_blocked: true });
    expect(card()).toContain('ss-summary--none');
    show({ state: 'never', last_report_at: null }, null);
    expect(card()).toContain('ss-summary--none');
    show({ state: 'ok' }, { ...latest, status: 'warn' });
    expect(card()).toContain('ss-summary--warn');
    show({ state: 'ok' }, null);
    expect(page.summaryState()).toBe('ok');
    page.viewed.set({ ...older });
    expect(page.summaryState()).toBe('ok');
    page.viewed.set(null);
    page.overview.set(null);
    expect(page.summaryState()).toBe('none');
  });

  /**
   * @description A refused report newer than the last accepted one is a notice with its reason; an
   *   older one is not (the server reports again); the bottom line names the last refusal and when
   *   the key changed; an unknown reason shows its code.
   * @input refused 5 min ago (signature), last report 40 min ago; the same with the last report
   *   1 min ago; no refusal; a key changed 2 h ago; reason 'odd'.
   * @output notice 'Odmítnuto před 5 min: neplatný podpis.'; no notice; no notice; the line
   *   'ID serveru: … · Odmítnuto: před 5 min (podpis) · Klíč změněn: před 2 h'; 'odd'.
   */
  it('tells about a refused report and the key', () => {
    render(overview({ server: server({ state: 'silent', last_report_at: iso(40), refused_at: iso(5), refused_reason: 'signature', secret_rotated_at: iso(120) }) }));
    const page = fixture.componentInstance;
    const notes = () => Array.from(el.querySelectorAll('.ss-note--fail')).map(note => note.textContent!.trim());
    expect(notes()).toContain('Odmítnuto před 5 min: neplatný podpis.');
    expect(el.querySelector('.jsd-info')!.textContent!.trim())
      .toBe('ID serveru: srv_0123456789abcdef01234567 · Odmítnuto: před 5 min (podpis) · Klíč změněn: před 2 h');

    page.now.set(Date.now());
    // Times counted from the page clock - a minute boundary between them cannot make 5 min 4 min.
    const ago = (minutes: number) => new Date(page.now() - minutes * 60_000).toISOString();
    expect(page.refusalNote(server({ last_report_at: ago(1), refused_at: ago(5), refused_reason: 'signature' }))).toBeNull();
    expect(page.refusalNote(server({ last_report_at: null, refused_at: ago(5), refused_reason: 'signature' }))).toContain('neplatný podpis.');
    expect(page.refusalNote(server())).toBeNull();
    expect(page.refusalNote(server({ last_report_at: null, refused_at: ago(5), refused_reason: 'odd' as never }))).toBe('Odmítnuto před 5 min: odd');
    expect(page.infoLine(server({ refused_at: ago(5), refused_reason: 'odd' as never }))).toContain('(odd)');
  });

  /**
   * @description Old data: a failed refresh keeps the page with a notice how old it is (the clock
   *   moves every minute also then, also while the tab is hidden - without a request); its retry
   *   and a good refresh remove it; "Zkopírováno" disappears after 3 s; the download items are
   *   disabled while a report downloads.
   * @input A quiet failure; 2 minutes; hidden 1 minute; retry; copySsh; 3 s; downloading.
   * @output 'Neobnoveno – stav před 2 min.', then 3 min without a request; gone after the retry;
   *   copied null; download items disabled.
   */
  it('says when the data is old', fakeAsync(() => {
    render();
    const page = fixture.componentInstance;
    const get = (ctx.dataHandler as any).getQuietly;
    get.and.returnValue(throwError(() => new HttpErrorResponse({ status: 503 })));
    tick(120_000);
    fixture.detectChanges();
    expect(el.querySelector('.ss-note:not(.ss-note--fail) span')!.textContent!.trim()).toBe('Neobnoveno – stav před 2 min.');
    expect(page.loadFailed()).toBeFalse();

    get.calls.reset();
    spyOnProperty(document, 'hidden').and.returnValue(true);
    tick(60_000);
    fixture.detectChanges();
    expect(get).not.toHaveBeenCalled();
    expect(page.staleText()).toBe('Neobnoveno – stav před 3 min.');

    get.and.returnValue(of(overview()));
    (el.querySelector('.ss-note:not(.ss-note--fail) .ss-link') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(page.refreshFailed()).toBeFalse();
    expect(el.querySelector('.ss-note')).toBeNull();
    page.loadedAt.set(null);
    expect(page.staleText()).toBe('Neobnoveno – stav .');

    spyOn(navigator.clipboard, 'writeText').and.returnValue(Promise.resolve());
    page.copySsh();
    tick();
    expect(page.copied()).toBeTrue();
    tick(3_000);
    expect(page.copied()).toBeNull();

    page.downloading.set(true);
    expect(page.actions.filter(item => item.action.startsWith('download')).map(item => item.disabled)).toEqual([true, true]);
    page.downloading.set(false);
    expect(page.actions.filter(item => item.action.startsWith('download')).map(item => item.disabled)).toEqual([false, false]);
    discardPeriodicTasks();
  }));

  /**
   * @description The texts: ages (now, hours, days, none), the state / status / kind fallbacks
   *   without texts, the counts of a report without problems.
   * @input ago of now, 3 h, 3 d, null; texts missing (also a filled text); a report without problems.
   * @output 'právě teď', 'před 3 h', 'před 3 d', ''; codes, '', ''; ''.
   */
  it('words the texts', () => {
    render();
    const page = fixture.componentInstance;
    const [now, hours, days] = [iso(0), iso(180), iso(4320)];
    page.now.set(Date.now());
    expect([page.ago(now), page.ago(hours), page.ago(days), page.ago(null)]).toEqual(['právě teď', 'před 3 h', 'před 3 d', '']);
    expect(page.counts(summary(older))).toBe('');
    ctx.i18n.getValue.and.returnValue('Cannot load text');
    expect([page.stateLabel('ok'), page.statusText('warn'), page.triggerLabel(summary(latest)), page.ago(iso(0)), page.fill('missing', { a: 1 })]).toEqual(['ok', 'warn', 'schedule', '', '']);
  });
});
