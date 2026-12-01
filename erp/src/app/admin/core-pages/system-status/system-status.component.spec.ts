/**
 * @file system-status.component.spec.ts
 * @path src/app/admin/core-pages/system-status/system-status.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of SystemStatusComponent (Core → Stav systému, sysadmin only): the state
 *   of the newest run, the checks problems first with limits, the e-mail choice, the history grid
 *   and the last runs; a failed load with "Zkusit znovu"; stopped checks; no run yet; "Zkontrolovat
 *   teď" (new run, countdown, 429 with the seconds, other errors); opening a run of the history
 *   and back; the report download (TXT / JSON with `?export=`); the quiet refresh every minute
 *   (with the list of a selected hour); the next run only with a running scheduler; the age of the
 *   run; only the answer of the last click; the notice gone with the countdown; the keyboard grid.
 * @dependencies src/testing/admin-test-helpers.ts (data handler, i18n stubs).
 */

import { ComponentFixture, TestBed, fakeAsync, tick, discardPeriodicTasks } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { provideRouter } from '@angular/router';
import { NEVER, Subject, of, throwError } from 'rxjs';

import { SystemStatusComponent } from './system-status.component';
import { SystemRun, SystemRunSummary, SystemStatusOverview } from './system-status.models';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('SystemStatusComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<SystemStatusComponent>;
  let el: HTMLElement;

  const latest: SystemRun = {
    id: 9, status: 'fail', trigger: 'schedule', created_at: new Date().toISOString(), duration_ms: 412, failed: 1, warnings: 1,
    checks: [
      { key: 'version', status: 'ok', code: 'ok', values: { version: '2026.12.1' } },
      { key: 'disk_space', status: 'warn', code: 'low', values: { free_percent: 9.5, free_gb: 4 } },
      { key: 'database', status: 'fail', code: 'unreachable', values: { driver: 'mysql' } },
      { key: 'certificate', status: 'skip', code: 'not_https', values: [] },
    ],
  };
  const older: SystemRun = {
    id: 3, status: 'ok', trigger: 'manual', created_at: new Date(Date.now() - 3 * 3_600_000).toISOString(), duration_ms: 300, failed: 0, warnings: 0,
    checks: [{ key: 'database', status: 'ok', code: 'ok', values: { ms: 3, driver: 'mysql' } }],
  };
  const hourStart = (offsetHours: number) => { const d = new Date(); d.setMinutes(0, 0, 0); d.setHours(d.getHours() - offsetHours); return d.toISOString(); };
  const overview = (patch: Partial<SystemStatusOverview> = {}): SystemStatusOverview => ({
    latest, stale: false,
    history: [{ hour: hourStart(0), status: 'fail', runs: 2, run_id: 9 }, { hour: hourStart(3), status: 'ok', runs: 6, run_id: 3 }],
    recent: [
      { id: 9, status: 'fail', trigger: 'schedule', created_at: latest.created_at, duration_ms: 412, failed: 1, warnings: 1 },
      { id: 3, status: 'ok', trigger: 'manual', created_at: older.created_at, duration_ms: 300, failed: 0, warnings: 0 },
    ],
    settings: { interval_minutes: 10, retention_days: 7, manual_cooldown_seconds: 60, stale_after_minutes: 30, thresholds: { database_warn_ms: 200, disk_warn_percent: 15, disk_fail_percent: 5 } },
    manual_retry_after: 0,
    ...patch,
  });
  /** Czech texts of the parts the tests read (other keys: the path, as the stub answers). */
  const texts: Record<string, string> = {
    'system-status.overall_fail': 'Chyba', 'system-status.overall_ok': 'Vše v pořádku', 'system-status.overall_none': 'Zatím žádná kontrola',
    'system-status.check_now': 'Zkontrolovat teď', 'system-status.check_again_in': 'Znovu za {seconds} s',
    'system-status.check_too_soon': 'Další je možná za {seconds} s.', 'system-status.counts_failed': 'Chyby: {failed}', 'system-status.counts_warnings': 'Varování: {warnings}',
    'system-status.limit_database': 'Varování nad {database_warn_ms} ms', 'system-status.result_database_unreachable': 'Nedostupná ({driver}).',
    'system-status.result_unknown': 'Výsledek: {code}.', 'system-status.status_fail': 'Chyba', 'system-status.missing': 'Cannot load text',
    'system-status.history_cell': '{time}: {status}, kontrol: {runs}', 'system-status.section_results_past': 'Výsledky kontroly z {time}', 'system-status.section_results_latest': 'Výsledky poslední kontroly',
    'system-status.latest_label': 'Poslední kontrola', 'system-status.past_label': 'Starší kontrola', 'system-status.next_run': 'další v {time}',
    'system-status.section_hour': 'Kontroly {time}',
  };

  /** Renders the page with the given answer of GET core/system-status. */
  const render = (answer: SystemStatusOverview = overview()) => {
    (ctx.dataHandler as any).getQuietly.and.returnValue(of(answer));
    fixture.detectChanges();
    el = fixture.nativeElement;
  };

  beforeEach(async () => {
    ctx = createAdminTestContext({ granted: 'all' });
    ctx.i18n.getValue.and.callFake((path: string) => texts[path] ?? path);
    ctx.i18n.getMergedSection.and.callFake((section: string) => new Proxy({}, { get: (_, key) => texts[`${section}.${String(key)}`] ?? `${section}.${String(key)}` }));
    await TestBed.configureTestingModule({ imports: [SystemStatusComponent], providers: [...ctx.providers, provideRouter([])] }).compileComponents();
    fixture = TestBed.createComponent(SystemStatusComponent);
  });

  afterEach(() => fixture.destroy());

  /**
   * @description The page shows the last run: the card "Poslední kontrola" with the state, the
   *   problems, kind, length and the next automatic run; the results problems first with the texts
   *   and the limits; no e-mail choice (it lives in the preferences); the grid of 7 × 24 hours
   *   (no hour selected); the last runs; no notice; no subtitle; actions check + TXT + JSON.
   * @input Overview: failing run (fail database, warn disk, ok version, skip certificate), e-mail off.
   * @output GET core/system-status; label 'Poslední kontrola', title 'Chyba · Chyby: 1 · Varování: 1';
   *   'další v HH:MM'; heading 'Výsledky poslední kontroly'; checks database, disk, version,
   *   certificate with badges; 'Nedostupná (mysql).' + 'Varování nad 200 ms'; no e-mail choice;
   *   7 rows × 24 cells, 2 buttons, none selected; 2 recent rows; no notes, no subtitle; only the
   *   check button in the header, the report in the "⋯" menu of the card.
   */
  it('shows the newest run', () => {
    render();

    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith('core/system-status');
    expect(el.querySelector('.ss-summary')!.classList).toContain('ss-summary--fail');
    expect(el.querySelector('.ss-summary-label')!.textContent!.trim()).toBe('Poslední kontrola');
    expect(el.querySelector('.ss-summary-title')!.textContent!.replace(/\s+/g, ' ').trim()).toBe('Chyba · Chyby: 1 · Varování: 1');
    expect(el.querySelector('.ss-summary-meta')!.textContent).toContain('system-status.trigger_schedule');
    expect(el.querySelector('.ss-summary-meta')!.textContent).toMatch(/další v \d{2}:\d{2}/);
    const next = fixture.componentInstance.nextRunAt()!;
    expect([next.getMinutes() % 10, next.getSeconds(), next.getTime() > Date.now()]).toEqual([0, 0, true]);
    expect(el.querySelector('#ss-checks')!.textContent!.trim()).toBe('Výsledky poslední kontroly');

    const checks = Array.from(el.querySelectorAll('.ss-check'));
    expect(checks.map(c => c.className.match(/ss-check--(\w+)/)![1])).toEqual(['fail', 'warn', 'ok', 'skip']);
    expect(checks.map(c => c.querySelector('.ss-check-name')!.textContent!.trim()))
      .toEqual(['system-status.check_database', 'system-status.check_disk_space', 'system-status.check_version', 'system-status.check_certificate']);
    expect(checks[0].querySelector('.ss-check-result span')!.textContent!.trim()).toBe('Nedostupná (mysql).');
    expect(checks[0].querySelector('.ss-check-limit')!.textContent!.trim()).toBe('Varování nad 200 ms');
    expect(checks[0].querySelector('.ss-badge')!.textContent!.trim()).toBe('Chyba');
    expect(checks[2].querySelector('.ss-check-limit')).toBeNull();

    expect(el.querySelector('.ss-summary-side')).toBeNull();
    expect(el.textContent).not.toContain('email');

    expect(el.querySelectorAll('.ss-heat tbody tr').length).toBe(7);
    expect(el.querySelectorAll('.ss-heat tbody td').length).toBe(168);
    expect(el.querySelectorAll('button.ss-cell').length).toBe(2);
    expect(el.querySelector('button.ss-cell--open')).toBeNull();
    expect(el.querySelectorAll('.ss-recent-row').length).toBe(2);
    expect(Array.from(el.querySelectorAll('.ss-recent-counts')).map(c => c.textContent!.trim())).toEqual(['Chyby: 1 · Varování: 1', '']);
    expect(fixture.componentInstance.counts({ ...latest, failed: 0, warnings: 2 })).toBe('Varování: 2');
    expect(el.querySelector('.ss-recent-row')!.getAttribute('aria-current')).toBe('true');
    expect(el.querySelector('.ss-note')).toBeNull();
    expect(el.querySelector('.ph-subtitle:not(.ph-subtitle--rich)')).toBeNull();
    expect(el.querySelector('.ss-btn--primary')!.textContent!.trim()).toBe('Zkontrolovat teď');
    expect(Array.from(el.querySelectorAll('.ss-actions .ss-btn')).map(b => b.textContent!.trim())).toEqual(['Zkontrolovat teď']);
    const menu = el.querySelector('.ss-summary .ss-summary-menu .action-menu-trigger')!;
    expect([menu.getAttribute('aria-label'), menu.classList.contains('action-menu-trigger--compact')]).toEqual(['system-status.report_menu', true]);
  });

  /**
   * @description A failed first load shows the error with "Zkusit znovu", which loads again.
   * @input getQuietly fails; helpers and "check now" without data; then answers; click retry.
   * @output Error note (role alert), no summary; empty grid / checks, limits without numbers; a check run keeps
   *   no overview but counts a minute down; after retry the summary.
   */
  it('offers a retry when the page cannot be loaded', () => {
    (ctx.dataHandler as any).getQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status: 500 })));
    fixture.detectChanges();
    el = fixture.nativeElement;
    expect(el.querySelector('.ss-note--fail[role="alert"]')!.textContent).toContain('system-status.load_failed');
    expect(el.querySelector('.ss-summary')).toBeNull();
    const page = fixture.componentInstance;
    expect([page.grid(), page.checks(), page.limit('database')]).toEqual([[], [], 'Varování nad ? ms']);
    (ctx.dataHandler as any).postQuietly.and.returnValue(of(latest));
    page.checkNow();
    expect(page.overview()).toBeNull();
    expect(page.retryIn()).toBe(60);
    page.retryUntil.set(0);
    (ctx.dataHandler as any).get.and.returnValue(of(older));
    page.openRun(3);
    expect(page.viewed()).toEqual(older);
    page.showLatest();

    (ctx.dataHandler as any).getQuietly.and.returnValue(of(overview()));
    (el.querySelector('.ss-note--fail .ss-link') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(el.querySelector('.ss-summary')).not.toBeNull();
    expect(fixture.componentInstance.loadFailed()).toBeFalse();
  });

  /**
   * @description Stopped checks (the newest run too old) show the notice and no next run; e-mail on.
   * @input stale true.
   * @output Note stale_title + stale_text; no next run.
   */
  it('tells when the checks stopped running', () => {
    render(overview({ stale: true }));

    const note = el.querySelector('.ss-note--fail')!;
    expect(note.textContent).toContain('system-status.stale_title');
    expect(note.textContent).toContain('system-status.stale_text');
    expect(fixture.componentInstance.nextRunAt()).toBeNull();
    expect(el.querySelector('.ss-summary-meta')!.textContent).not.toContain('další v');
  });

  /**
   * @description Before the first run: "no check yet" with the hint, no checks, no download, no
   *   stopped notice (nothing ran yet), the empty list of runs.
   * @input latest null, stale true, history and recent empty.
   * @output Title 'Zatím žádná kontrola', summary --none, overall_none_hint; no .ss-check, no
   *   download, no notes; recent_empty.
   */
  it('shows that no check ran yet', () => {
    render(overview({ latest: null, stale: true, history: [], recent: [] }));

    expect(el.querySelector('.ss-summary')!.classList).toContain('ss-summary--none');
    expect(el.querySelector('.ss-summary-title')!.textContent!.trim()).toBe('Zatím žádná kontrola');
    expect(el.querySelector('.ss-summary-meta')!.textContent).toContain('system-status.overall_none_hint');
    expect(el.querySelector('.ss-check')).toBeNull();
    expect(el.querySelectorAll('.ss-actions .ss-btn').length).toBe(1);
    expect(el.querySelector('.ss-summary-menu')).toBeNull();
    expect(fixture.componentInstance.nextRunAt()).toBeNull();
    expect(el.querySelector('.ss-note')).toBeNull();
    expect(el.querySelector('.ss-empty')!.textContent).toContain('system-status.recent_empty');
    expect(el.querySelectorAll('button.ss-cell').length).toBe(0);
    expect(fixture.componentInstance.checks()).toEqual([]);
  });

  /**
   * @description Before the texts of the language are loaded (every lookup 'Cannot load text') the
   *   page still works: states, kinds and titles fall back to their codes, a filled text is empty;
   *   a refused check sets no notice text.
   * @input Every text missing; render; 429 CHECK_TOO_SOON; a run without a time downloaded.
   * @output Title 'fail'; badge 'fail'; trigger 'schedule'; no-run title ''; notice ''; the file
   *   name dated now.
   */
  it('works before the texts are loaded', () => {
    ctx.i18n.getValue.and.returnValue('Cannot load text');
    render();
    const page = fixture.componentInstance;

    expect(el.querySelector('.ss-summary-title')!.textContent!.trim()).toBe('fail');
    expect(el.querySelector('.ss-check .ss-badge')!.textContent!.trim()).toBe('fail');
    expect(page.triggerLabel(latest)).toBe('schedule');
    expect(page.fill('counts_failed', { failed: 1 })).toBe('');
    page.overview.set({ ...overview(), latest: null });
    expect(page.summaryTitle).toBe('');

    (ctx.dataHandler as any).postQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status: 429, error: { error_code: 'CHECK_TOO_SOON', retry_after: 5 } })));
    page.checkNow();
    expect(page.notice()).toBe('');

    (ctx.dataHandler as any).get.and.returnValue(of({ ...latest, created_at: null }));
    spyOn(URL, 'createObjectURL').and.returnValue('blob:test');
    spyOn(URL, 'revokeObjectURL');
    const names: string[] = [];
    spyOn(HTMLAnchorElement.prototype, 'click').and.callFake(function (this: HTMLAnchorElement) { names.push(this.download); });
    page.viewed.set(latest);
    page.download('json');
    const stamp = new Date();
    expect(names[0]).toContain(`-${stamp.getFullYear()}-`);
  });

  /**
   * @description "Zkontrolovat teď" posts, shows the new run (back from a run of the history),
   *   counts the minute down and refreshes the overview; a second click while counting does nothing.
   * @input Click; the API answers an ok run; click again.
   * @output postQuietly('core/system-status/check', {}); title 'Vše v pořádku'; button disabled
   *   'Znovu za 60 s'; getQuietly twice; one post.
   */
  it('runs the checks now', () => {
    render();
    fixture.componentInstance.viewed.set(older);
    const fresh: SystemRun = { ...older, id: 10, trigger: 'manual', created_at: new Date().toISOString() };
    (ctx.dataHandler as any).postQuietly.and.returnValue(of(fresh));
    (ctx.dataHandler as any).getQuietly.and.returnValue(of(overview({ latest: fresh, manual_retry_after: 60 })));

    (el.querySelector('.ss-btn--primary') as HTMLButtonElement).click();
    fixture.detectChanges();

    expect((ctx.dataHandler as any).postQuietly).toHaveBeenCalledWith('core/system-status/check', {});
    expect(fixture.componentInstance.viewed()).toBeNull();
    expect(el.querySelector('.ss-summary-title')!.textContent!.trim()).toBe('Vše v pořádku');
    const button = el.querySelector('.ss-btn--primary') as HTMLButtonElement;
    expect(button.disabled).toBeTrue();
    expect(button.textContent!.trim()).toBe('Znovu za 60 s');
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledTimes(2);

    fixture.componentInstance.checkNow();
    expect((ctx.dataHandler as any).postQuietly).toHaveBeenCalledTimes(1);
  });

  /**
   * @description The button refused by the API (another sysadmin just ran it) counts down the
   *   seconds of the answer and says so; any other error goes to the standard error dialog.
   * @input 429 CHECK_TOO_SOON retry_after 42; then (after the countdown) a 500.
   * @output Notice 'Další je možná za 42 s.', button 'Znovu za 42 s'; reportError with the 500.
   */
  it('handles a refused or failed check', () => {
    render();
    (ctx.dataHandler as any).postQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status: 429, error: { error_code: 'CHECK_TOO_SOON', retry_after: 42 } })));

    fixture.componentInstance.checkNow();
    fixture.detectChanges();

    expect(el.querySelector('.ss-note--info[role="status"]')!.textContent!.trim()).toBe('Další je možná za 42 s.');
    expect(el.querySelector('.ss-btn--primary')!.textContent!.trim()).toBe('Znovu za 42 s');
    expect(fixture.componentInstance.checking()).toBeFalse();

    fixture.componentInstance.retryUntil.set(0);
    const failure = new HttpErrorResponse({ status: 500 });
    (ctx.dataHandler as any).postQuietly.and.returnValue(throwError(() => failure));
    fixture.componentInstance.checkNow();
    expect((ctx.dataHandler as any).reportError).toHaveBeenCalledWith(failure);
  });

  /**
   * @description A 429 without seconds counts down a minute.
   * @input 429 CHECK_TOO_SOON without retry_after.
   * @output retryIn 60.
   */
  it('falls back to a minute without seconds', () => {
    render();
    (ctx.dataHandler as any).postQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status: 429, error: { error_code: 'CHECK_TOO_SOON' } })));
    fixture.componentInstance.checkNow();
    expect(fixture.componentInstance.retryIn()).toBe(60);
  });

  /**
   * @description The countdown of the API (manual_retry_after) blocks the button until it ends;
   *   the clock ticks every second.
   * @input manual_retry_after 3; click; 3 s later.
   * @output Disabled 'Znovu za 3 s', no post; then enabled 'Zkontrolovat teď'.
   */
  it('counts the cooldown down', fakeAsync(() => {
    render(overview({ manual_retry_after: 3 }));
    const button = () => el.querySelector('.ss-btn--primary') as HTMLButtonElement;
    expect(button().disabled).toBeTrue();
    expect(button().textContent!.trim()).toBe('Znovu za 3 s');
    fixture.componentInstance.checkNow();
    expect((ctx.dataHandler as any).postQuietly).not.toHaveBeenCalled();

    tick(3000);
    fixture.detectChanges();
    expect(button().disabled).toBeFalse();
    expect(button().textContent!.trim()).toBe('Zkontrolovat teď');
    discardPeriodicTasks();
  }));

  /**
   * @description A run of the list opens as "Starší kontrola" with "Zpět na poslední" and the
   *   heading of its results; the card is scrolled into view inside the scrolling area of the admin
   *   (never the page); the last run needs no request.
   * @input The page inside a scrollable box; click the second recent row; back; openRun(9).
   * @output GET runs/3; label 'Starší kontrola', heading 'Výsledky kontroly z …', 1 check,
   *   aria-current on its row; box.scrollTo called, window.scrollTo not; back: the last run, 4
   *   checks; no request for 9 and a scroll again.
   */
  it('opens an older run and goes back', () => {
    const box = document.createElement('div');
    box.style.cssText = 'height: 120px; overflow-y: auto;';
    document.body.appendChild(box);
    box.appendChild(fixture.nativeElement);
    const boxScroll = spyOn(box, 'scrollTo');
    const pageScroll = spyOn(window, 'scrollTo');
    render();
    (ctx.dataHandler as any).get.and.returnValue(of(older));

    (el.querySelectorAll('.ss-recent-row')[1] as HTMLButtonElement).click();
    fixture.detectChanges();

    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('core/system-status/runs/3');
    expect(el.querySelector('.ss-summary')!.classList).toContain('ss-summary--past');
    expect(el.querySelector('.ss-summary-label')!.textContent!.trim()).toBe('Starší kontrola');
    expect(el.querySelector('#ss-checks')!.textContent!.trim()).toMatch(/^Výsledky kontroly z /);
    expect(el.querySelectorAll('.ss-check').length).toBe(1);
    expect(el.querySelectorAll('.ss-recent-row')[1].getAttribute('aria-current')).toBe('true');
    expect(boxScroll).toHaveBeenCalledTimes(1);
    expect(pageScroll).not.toHaveBeenCalled();

    (el.querySelector('.ss-summary-side .ss-btn') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(el.querySelectorAll('.ss-check').length).toBe(4);
    expect(el.querySelector('.ss-summary-label')!.textContent!.trim()).toBe('Poslední kontrola');

    fixture.componentInstance.openRun(9);
    expect((ctx.dataHandler as any).get).toHaveBeenCalledTimes(1);
    expect(boxScroll).toHaveBeenCalledTimes(2);
    box.remove();
  });

  /**
   * @description A click on an hour of the grid lists every run of that hour (to find the one that
   *   failed) in place of the last runs, with the way back; a run of the list opens; the selected
   *   hour is outlined; while loading a short text; an hour without runs says so; a failed request
   *   goes back to the last runs.
   * @input Click the ok cell (3 hours ago): the API answers 2 runs; click the second; "Zobrazit
   *   poslední"; a request that never answers; an empty answer; a failing one.
   * @output GET runs?hour=<ISO of the hour>; heading 'Kontroly d. M. HH:00–HH:00'; 2 rows; the cell
   *   outlined + aria-pressed; GET runs/3; back: 2 recent rows; loading text; hour_empty; recent again.
   */
  it('lists the runs of an hour of the grid', () => {
    render();
    const okCell = () => Array.from(el.querySelectorAll('button.ss-cell')).find(b => b.classList.contains('ss-cell--ok')) as HTMLButtonElement;
    const hourRuns = [
      { id: 2, status: 'ok', trigger: 'schedule', created_at: older.created_at, duration_ms: 10, failed: 0, warnings: 0 },
      { id: 3, status: 'fail', trigger: 'schedule', created_at: older.created_at, duration_ms: 12, failed: 1, warnings: 0 },
    ];
    (ctx.dataHandler as any).get.and.callFake((url: string) => of(url.startsWith('core/system-status/runs?hour=') ? hourRuns : older));

    okCell().click();
    fixture.detectChanges();

    const start = new Date(hourStart(3));
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith(`core/system-status/runs?hour=${encodeURIComponent(start.toISOString())}`);
    expect(el.querySelector('.ss-list-head .wp-section-title')!.textContent!.trim()).toMatch(/^Kontroly \d+\. \d+\. \d{2}:00–\d{2}:00$/);
    expect(el.querySelectorAll('.ss-recent-row').length).toBe(2);
    expect(okCell().classList).toContain('ss-cell--open');
    expect(okCell().getAttribute('aria-pressed')).toBe('true');

    (el.querySelectorAll('.ss-recent-row')[1] as HTMLButtonElement).click();
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('core/system-status/runs/3');

    (el.querySelector('.ss-list-head .ss-link') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(el.querySelector('.ss-list-head .wp-section-title')!.textContent!.trim()).toBe('system-status.section_recent');
    expect(el.querySelectorAll('.ss-recent-row').length).toBe(2);

    (ctx.dataHandler as any).get.and.returnValue(NEVER);
    okCell().click();
    fixture.detectChanges();
    expect(el.querySelector('.ss-empty')!.textContent!.trim()).toBe('system-status.loading');

    (ctx.dataHandler as any).get.and.returnValue(of(null));
    okCell().click();
    fixture.detectChanges();
    expect(el.querySelector('.ss-empty')!.textContent!.trim()).toBe('system-status.hour_empty');

    (ctx.dataHandler as any).get.and.returnValue(throwError(() => new HttpErrorResponse({ status: 422 })));
    okCell().click();
    fixture.detectChanges();
    expect(fixture.componentInstance.hourCell()).toBeNull();
    expect(el.querySelectorAll('.ss-recent-row').length).toBe(2);
  });

  /**
   * @description The report: the shown run is loaded with `?export=` (logged by the server) and a
   *   file is saved - TXT as text, JSON with the run; nothing while a download runs or without a run.
   * @input "⋯" menu of the card → TXT; → JSON; an unknown action; a download running; no run.
   * @output GET runs/9?export=txt and ?export=json; two blobs (text/plain, application/json with
   *   the run id); link clicked with 'stav-systemu-….txt' / '.json'; no third request.
   */
  it('downloads the report of the shown run', () => {
    render();
    (ctx.dataHandler as any).get.and.returnValue(of(latest));
    const blobs: Blob[] = [];
    spyOn(URL, 'createObjectURL').and.callFake((blob: Blob | MediaSource) => { blobs.push(blob as Blob); return 'blob:test'; });
    spyOn(URL, 'revokeObjectURL');
    const names: string[] = [];
    spyOn(HTMLAnchorElement.prototype, 'click').and.callFake(function (this: HTMLAnchorElement) { names.push(this.download); });

    const choose = (index: number) => {
      (el.querySelector('.ss-summary-menu .action-menu-trigger') as HTMLButtonElement).click();
      fixture.detectChanges();
      const items = Array.from(el.querySelectorAll('.ss-summary-menu .action-menu-item')) as HTMLButtonElement[];
      expect(items.map(i => i.textContent!.trim())).toEqual(['system-status.download_txt', 'system-status.download_json']);
      items[index].click();
      fixture.detectChanges();
    };
    choose(0);
    choose(1);
    fixture.componentInstance.onReportAction('something_else');

    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('core/system-status/runs/9?export=txt');
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('core/system-status/runs/9?export=json');
    expect(blobs.map(b => b.type)).toEqual(['text/plain;charset=utf-8', 'application/json;charset=utf-8']);
    expect(names[0]).toMatch(/^stav-systemu-.+-\d{4}-\d{2}-\d{2}-\d{4}\.txt$/);
    expect(names[1]).toMatch(/\.json$/);
    expect(URL.revokeObjectURL).toHaveBeenCalledTimes(2);

    fixture.componentInstance.downloading.set(true);
    fixture.componentInstance.download('txt');
    fixture.componentInstance.downloading.set(false);
    fixture.componentInstance.overview.set({ ...overview(), latest: null });
    fixture.componentInstance.download('txt');
    expect((ctx.dataHandler as any).get).toHaveBeenCalledTimes(2);
  });

  /**
   * @description The text of the report is read back from the blob; a failed download frees the buttons.
   * @input Click TXT; then the request fails.
   * @output The text has the check names; downloading false after the failure.
   */
  it('builds the text report and recovers from a failed download', async () => {
    render();
    (ctx.dataHandler as any).get.and.returnValue(of(latest));
    let blob: Blob | null = null;
    spyOn(URL, 'createObjectURL').and.callFake((b: Blob | MediaSource) => { blob = b as Blob; return 'blob:test'; });
    spyOn(URL, 'revokeObjectURL');
    spyOn(HTMLAnchorElement.prototype, 'click');

    fixture.componentInstance.download('txt');
    const text = await blob!.text();
    expect(text).toContain('system-status.check_database - Nedostupná (mysql).');

    (ctx.dataHandler as any).get.and.returnValue(throwError(() => new HttpErrorResponse({ status: 500 })));
    fixture.componentInstance.download('txt');
    expect(fixture.componentInstance.downloading()).toBeFalse();
  });

  /**
   * @description Quiet refresh every minute while the tab is visible; a failed refresh keeps the
   *   shown data; a hidden tab sends nothing.
   * @input 60 s (visible, the refresh fails); then hidden 60 s.
   * @output getQuietly 2× and the page still shows the run; still 2× when hidden.
   */
  it('refreshes quietly every minute', fakeAsync(() => {
    render();
    (ctx.dataHandler as any).getQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status: 0 })));
    tick(60_000);
    fixture.detectChanges();
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledTimes(2);
    expect(el.querySelector('.ss-summary-title')!.textContent!.trim()).toMatch(/^Chyba/);

    spyOnProperty(document, 'hidden').and.returnValue(true);
    tick(60_000);
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledTimes(2);
    discardPeriodicTasks();
  }));

  /**
   * @description Small helpers: a missing text is null; the tab order of the cells (one cell - the
   *   newest hour with a run); their label; the label of an unknown state; an empty time; a run
   *   opened with a failing request stays closed.
   * @input text('missing'); the newest cell, another one; statusLabel('future'); formatTime(null); get fails.
   * @output null; 0 / -1; label with the state and runs; key; ''; viewed null.
   */
  it('has safe helpers', () => {
    render();
    const page = fixture.componentInstance;
    expect(page.text('missing')).toBeNull();
    const cell = { start: new Date(2026, 11, 1, 10), hour: null, status: 'warn' as const, runs: 3, runId: 1 };
    expect(page.cellTabIndex({ ...cell, start: new Date(hourStart(0)) })).toBe(0);
    expect(page.cellTabIndex(cell)).toBe(-1);
    expect(page.cellLabel({ ...cell, status: 'fail' })).toMatch(/^1\. 12\. 10:00–11:00: Chyba, kontrol: 3$/);
    expect(page.statusLabel('future')).toBe('system-status.status_future');
    expect(page.formatTime(null)).toBe('');
    expect(page.dayLabel(new Date(2026, 11, 1))).toContain('1. 12.');

    (ctx.dataHandler as any).get.and.returnValue(throwError(() => new HttpErrorResponse({ status: 404 })));
    page.openRun(3);
    expect(page.viewed()).toBeNull();
  });

  /**
   * @description The next automatic run is promised only when the newest run found the scheduler
   *   running: its check not ok (or failing) = no "další v"; ok or not part of the checks = shown.
   * @input Newest run with scheduler warn; fail; ok; without a scheduler check.
   * @output null; null; a date; a date; the text in the card only when shown.
   */
  it('promises the next run only with a running scheduler', () => {
    const withScheduler = (status: 'ok' | 'warn' | 'fail') => overview({ latest: { ...latest, checks: [...latest.checks, { key: 'scheduler', status, code: status, values: {} }] } });
    render(withScheduler('warn'));
    const page = fixture.componentInstance;
    expect(page.nextRunAt()).toBeNull();
    expect(el.querySelector('.ss-summary-meta')!.textContent).not.toContain('další v');

    page.overview.set(withScheduler('fail'));
    expect(page.nextRunAt()).toBeNull();
    page.overview.set(withScheduler('ok'));
    expect(page.nextRunAt()).not.toBeNull();
    page.overview.set(overview());
    expect(page.nextRunAt()).not.toBeNull();
  });

  /**
   * @description The card says how old the run is - just now, minutes, hours, days.
   * @input Run of now (rendered); ages 0 s, 3 min, 125 min, 3 days, a time in the future, none.
   * @output Card time with '(system-status.ago_now)'; texts by the age; '' without a time.
   */
  it('shows how long ago the run was', () => {
    texts['system-status.ago_minutes'] = 'před {minutes} min';
    texts['system-status.ago_hours'] = 'před {hours} h';
    texts['system-status.ago_days'] = 'před {days} d';
    render();
    const page = fixture.componentInstance;
    const ago = (ms: number) => page.age(new Date(page.now() - ms).toISOString());

    expect(el.querySelector('.ss-summary-meta')!.textContent).toContain('(system-status.ago_now)');
    expect(ago(0)).toBe('system-status.ago_now');
    expect(ago(-90_000)).toBe('system-status.ago_now');
    expect(ago(3 * 60_000 + 5_000)).toBe('před 3 min');
    expect(ago(125 * 60_000)).toBe('před 2 h');
    expect(ago(3 * 86_400_000)).toBe('před 3 d');
    expect(page.age(null)).toBe('');
    delete texts['system-status.ago_minutes'];
    delete texts['system-status.ago_hours'];
    delete texts['system-status.ago_days'];
  });

  /**
   * @description Of quick clicks only the answer of the last one is shown: a slower answer of an
   *   hour clicked before, of an hour left by "Zobrazit poslední" or of a run left by "Zpět na
   *   poslední" (or replaced by "Zkontrolovat teď") changes nothing.
   * @input Click hour A, hour B; B answers, then A. Click A, back to recent, A answers. Open run 3,
   *   back, it answers. Open run 3, check now, it answers.
   * @output The list of B; the last runs; the newest run shown twice.
   */
  it('shows only the answer of the last click', () => {
    render();
    const page = fixture.componentInstance;
    const answers: Record<string, Subject<unknown>> = {};
    (ctx.dataHandler as any).get.and.callFake((url: string) => (answers[url] = new Subject<unknown>()));
    const cells = page.grid().flatMap(day => day.cells).filter(cell => cell.runId !== null);
    const url = (index: number) => `core/system-status/runs?hour=${encodeURIComponent(cells[index].start.toISOString())}`;
    const runA: SystemRunSummary[] = [{ id: 1, status: 'ok', trigger: 'schedule', created_at: older.created_at, duration_ms: 1, failed: 0, warnings: 0 }];
    const runB: SystemRunSummary[] = [{ id: 2, status: 'fail', trigger: 'watchdog', created_at: latest.created_at, duration_ms: 1, failed: 1, warnings: 0 }];

    page.selectHour(cells[0]);
    page.selectHour(cells[1]);
    answers[url(1)].next(runB);
    answers[url(0)].next(runA);
    expect(page.hourRuns()).toEqual(runB);
    answers[url(0)].error(new HttpErrorResponse({ status: 500 }));
    expect(page.hourCell()).toBe(cells[1]);

    page.selectHour(cells[0]);
    page.showRecent();
    answers[url(0)].next(runA);
    expect([page.hourCell(), page.hourRuns()]).toEqual([null, null]);

    page.openRun(3);
    page.showLatest();
    answers['core/system-status/runs/3'].next(older);
    expect(page.viewed()).toBeNull();

    page.openRun(3);
    (ctx.dataHandler as any).postQuietly.and.returnValue(of(latest));
    page.checkNow();
    answers['core/system-status/runs/3'].next(older);
    expect(page.viewed()).toBeNull();
  });

  /**
   * @description The minute refresh reloads the list of the selected hour quietly (a run may have
   *   been added); a failed reload keeps the list.
   * @input Select the newest hour (1 run); 60 s later the hour has 2 runs; 60 s later the reload fails.
   * @output getQuietly with runs?hour=…; 2 rows; still 2 rows and the hour selected.
   */
  it('refreshes the list of the selected hour', fakeAsync(() => {
    render();
    const page = fixture.componentInstance;
    const cell = page.grid().flatMap(day => day.cells).filter(c => c.runId !== null).pop()!;
    const hourUrl = `core/system-status/runs?hour=${encodeURIComponent(cell.start.toISOString())}`;
    const one: SystemRunSummary[] = [{ id: 9, status: 'fail', trigger: 'schedule', created_at: latest.created_at, duration_ms: 1, failed: 1, warnings: 0 }];
    const two = [...one, { ...one[0], id: 10, status: 'ok' as const, failed: 0 }];
    (ctx.dataHandler as any).get.and.returnValue(of(one));
    page.selectHour(cell);
    (ctx.dataHandler as any).getQuietly.and.callFake((url: string) => of(url === hourUrl ? two : overview()));

    tick(60_000);
    fixture.detectChanges();
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith(hourUrl);
    expect(el.querySelectorAll('.ss-recent-row').length).toBe(2);

    (ctx.dataHandler as any).getQuietly.and.callFake((url: string) => url === hourUrl ? throwError(() => new HttpErrorResponse({ status: 0 })) : of(overview()));
    tick(60_000);
    fixture.detectChanges();
    expect(el.querySelectorAll('.ss-recent-row').length).toBe(2);
    expect(page.hourCell()).toBe(cell);
    discardPeriodicTasks();
  }));

  /**
   * @description The notice of a refused check goes away when its countdown ends.
   * @input 429 CHECK_TOO_SOON retry_after 2; 1 s; 2 s.
   * @output Notice shown; still shown; gone, button free.
   */
  it('clears the notice when the countdown ends', fakeAsync(() => {
    render();
    (ctx.dataHandler as any).postQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status: 429, error: { error_code: 'CHECK_TOO_SOON', retry_after: 2 } })));
    fixture.componentInstance.checkNow();
    fixture.detectChanges();
    expect(el.querySelector('.ss-note--info')).not.toBeNull();

    tick(1000);
    fixture.detectChanges();
    expect(el.querySelector('.ss-note--info')).not.toBeNull();
    tick(1000);
    fixture.detectChanges();
    expect(el.querySelector('.ss-note--info')).toBeNull();
    expect(fixture.componentInstance.retryIn()).toBe(0);
    discardPeriodicTasks();
  }));

  /**
   * @description The grid works with the keyboard: exactly one cell (of all hours with a run, ok
   *   ones too) is in the tab order - the newest, or the selected hour; the arrows move the focus
   *   (left / right through the hours with a run, up / down the same hour of the nearest day with
   *   a run, Home / End), at the edge it stays; other keys are left to the browser.
   * @input History: now (fail), 3 h ago (ok), 24 h ago (ok), 27 h ago (warn); keys on the cells.
   * @output 4 buttons, one tabindex 0 (now); ← = 3 h ago; ↑ from now = 24 h ago; ↓ = now; Home =
   *   27 h ago; End = now; ↑ from 27 h ago stays (prevented); 'a' not prevented; selecting an hour
   *   puts it in the tab order.
   */
  it('moves through the grid with the keyboard', () => {
    document.body.appendChild(fixture.nativeElement);
    render(overview({ history: [
      { hour: hourStart(27), status: 'warn', runs: 6, run_id: 1 },
      { hour: hourStart(24), status: 'ok', runs: 6, run_id: 2 },
      { hour: hourStart(3), status: 'ok', runs: 6, run_id: 3 },
      { hour: hourStart(0), status: 'fail', runs: 2, run_id: 9 },
    ] }));
    const page = fixture.componentInstance;
    const cell = (hours: number) => el.querySelector(`button.ss-cell[data-hour="${new Date(hourStart(hours)).getTime()}"]`) as HTMLButtonElement;
    const press = (from: HTMLElement, key: string) => {
      const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true });
      from.dispatchEvent(event);
      fixture.detectChanges();
      return event.defaultPrevented;
    };

    expect(el.querySelectorAll('button.ss-cell').length).toBe(4);
    expect(Array.from(el.querySelectorAll('button.ss-cell[tabindex="0"]'))).toEqual([cell(0)]);

    expect(press(cell(0), 'ArrowLeft')).toBeTrue();
    expect(document.activeElement).toBe(cell(3));
    expect(cell(3).getAttribute('tabindex')).toBe('0');
    press(cell(3), 'ArrowRight');
    expect(document.activeElement).toBe(cell(0));
    press(cell(0), 'ArrowUp');
    expect(document.activeElement).toBe(cell(24));
    press(cell(24), 'ArrowDown');
    expect(document.activeElement).toBe(cell(0));
    press(cell(0), 'Home');
    expect(document.activeElement).toBe(cell(27));
    expect(press(cell(27), 'ArrowUp')).toBeTrue();
    expect(document.activeElement).toBe(cell(27));
    press(cell(27), 'End');
    expect(document.activeElement).toBe(cell(0));
    expect(press(cell(0), 'a')).toBeFalse();
    expect(press(el.querySelector('.ss-heat th') as HTMLElement, 'ArrowLeft')).toBeFalse();

    (ctx.dataHandler as any).get.and.returnValue(of([]));
    page.focusedHour.set(null);
    cell(24).click();
    fixture.detectChanges();
    expect(page.activeHour()).toBe(new Date(hourStart(24)).getTime());
    page.focusedHour.set(123);
    expect(page.activeHour()).toBe(new Date(hourStart(24)).getTime());
    page.overview.set(overview({ history: [] }));
    expect(page.activeHour()).toBeNull();
    fixture.nativeElement.remove();
  });

  /**
   * @description In a time zone of half hours (e.g. +05:30) a local hour of the grid holds the
   *   hour of the API half an hour later: its runs are asked for that hour and the heading names it.
   * @input A cell starting 10:00 local whose API hour starts 10:30; a cell without the API hour.
   * @output GET runs?hour=<ISO of 10:30>; heading 'Kontroly 1. 12. 10:30–11:30'; GET by the local start.
   */
  it('asks for the hour of the API in a time zone of half hours', () => {
    render();
    const page = fixture.componentInstance;
    const start = new Date(2026, 11, 1, 10);
    const hour = new Date(2026, 11, 1, 10, 30);
    (ctx.dataHandler as any).get.and.returnValue(of([]));

    page.selectHour({ start, hour, status: 'ok', runs: 6, runId: 4 });

    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith(`core/system-status/runs?hour=${encodeURIComponent(hour.toISOString())}`);
    expect(page.hourTitle(page.hourCell()!)).toBe('Kontroly 1. 12. 10:30–11:30');

    page.selectHour({ start, hour: null, status: 'ok', runs: 1, runId: 4 });
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith(`core/system-status/runs?hour=${encodeURIComponent(start.toISOString())}`);
  });
});
