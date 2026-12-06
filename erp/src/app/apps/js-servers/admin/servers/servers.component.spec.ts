/**
 * @file servers.component.spec.ts
 * @path src/app/apps/js-servers/admin/servers/servers.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ServersComponent (JS Servery → Servery): the list problems first with
 *   the state, domain, age, version and problems; the counts and the filter "Jen problémy"; the
 *   empty state; a failed load with retry; adding a server (form → the key once → the list); the
 *   quiet refresh every minute; the texts of the ages and the fallbacks.
 * @dependencies src/testing/admin-test-helpers.ts.
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, tick } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { of, throwError } from 'rxjs';

import { ServersComponent } from './servers.component';
import { JsServer } from '../js-servers.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ServersComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ServersComponent>;
  let el: HTMLElement;

  const minutesAgo = (minutes: number) => new Date(Date.now() - minutes * 60_000).toISOString();
  const server = (id: number, name: string, state: JsServer['state'], patch: Partial<JsServer> = {}): JsServer => ({
    id, name, domain: `${name.toLowerCase()}.cz`, report_id: 'srv_x', is_blocked: state === 'blocked', state, secret_rotated_at: null,
    last_report_at: minutesAgo(3), last_status: state === 'fail' ? 'fail' : 'ok', last_version: '2026.12.1', last_failed: state === 'fail' ? 1 : 0,
    last_warnings: 0, created_at: null, updated_at: null, ...patch,
  });
  const servers = [server(1, 'Alfa', 'ok'), server(2, 'Beta', 'fail', { note: 'Hosting Wedos – spravuje Petr' }), server(3, 'Gama', 'never', { last_report_at: null, last_version: null }), server(4, 'Delta', 'blocked')];
  const texts: Record<string, string> = {
    'js-servers.state_ok': 'V pořádku', 'js-servers.state_fail': 'Chyba', 'js-servers.state_never': 'Zatím nehlásí', 'js-servers.state_blocked': 'Zablokován',
    'js-servers.ago_minutes': 'před {minutes} min', 'js-servers.ago_hours': 'před {hours} h', 'js-servers.ago_days': 'před {days} d', 'js-servers.ago_now': 'právě teď',
    'js-servers.counts_failed': 'Chyby: {failed}', 'js-servers.counts_warnings': 'Varování: {warnings}', 'js-servers.no_report_yet': 'Zatím žádné hlášení',
    'js-servers.problems_only': 'Jen problémy ({count})', 'js-servers.stale_data': 'Neobnoveno – stav {age}.',
  };

  /** Renders the page with the answer of GET js-servers/servers. */
  const render = (answer: JsServer[] = servers) => {
    (ctx.dataHandler as any).getQuietly.and.returnValue(of(answer));
    fixture.detectChanges();
    el = fixture.nativeElement;
  };

  beforeEach(async () => {
    ctx = createAdminTestContext({ granted: 'all' });
    ctx.i18n.getValue.and.callFake((path: string) => texts[path] ?? 'Cannot load text');
    ctx.i18n.getMergedSection.and.returnValue(new Proxy({}, { get: (_, key) => `js-servers.${String(key)}` }));
    await TestBed.configureTestingModule({ imports: [ServersComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(ServersComponent);
  });

  afterEach(() => fixture.destroy());

  /**
   * @description The list problems first: the state badge, name, domain, the line with the age,
   *   version and problems, a link to the detail; the counts of the used states; the filter "Jen
   *   problémy" leaves the failing and the not-reporting ones; with no problem it says so.
   * @input Alfa ok, Beta fail, Gama never, Delta blocked; the filter on; then only Alfa with the filter on.
   * @output Order Beta, Gama, Alfa, Delta; Beta: 'Chyba', 'beta.cz', its note (also as the tooltip;
   *   none at Gama), 'před 3 min · 2026.12.1 · Chyby: 1',
   *   link /2; Gama 'Zatím žádné hlášení'; counts fail, never, ok, blocked; filter: 'Jen problémy (2)',
   *   Beta + Gama; no_problems.
   */
  it('lists the servers problems first', () => {
    render();

    const rows = Array.from(el.querySelectorAll('.jss-row'));
    expect(rows.map(row => row.querySelector('.jss-name')!.textContent!.trim())).toEqual(['Beta', 'Gama', 'Alfa', 'Delta']);
    expect(rows[0].querySelector('.jss-state')!.textContent!.trim()).toBe('Chyba');
    expect(rows[0].querySelector('.jss-domain')!.textContent!.trim()).toBe('beta.cz');
    expect(rows[0].querySelector('.jss-note')!.textContent!.trim()).toBe('Hosting Wedos – spravuje Petr');
    expect(rows[0].querySelector('.jss-note')!.getAttribute('title')).toBe('Hosting Wedos – spravuje Petr');
    expect(rows[1].querySelector('.jss-note')).toBeNull();
    expect(rows[0].querySelector('.jss-meta')!.textContent!.trim()).toBe('před 3 min · 2026.12.1 · Chyby: 1');
    expect(rows[0].getAttribute('href')).toBe('/2');
    expect(rows[1].querySelector('.jss-meta')!.textContent!.trim()).toBe('Zatím žádné hlášení');
    expect(Array.from(el.querySelectorAll('.jss-count')).map(c => c.textContent!.trim())).toEqual(['Chyba 1', 'Zatím nehlásí 1', 'V pořádku 1', 'Zablokován 1']);
    expect(el.querySelector('.jss-filter')!.textContent!.trim()).toBe('Jen problémy (2)');

    const toggle = el.querySelector('.jss-filter input') as HTMLInputElement;
    toggle.click();
    fixture.detectChanges();
    expect(Array.from(el.querySelectorAll('.jss-name')).map(n => n.textContent!.trim())).toEqual(['Beta', 'Gama']);

    fixture.componentInstance.servers.set([servers[0]]);
    fixture.detectChanges();
    expect(el.querySelector('.ss-empty')!.textContent!.trim()).toBe('js-servers.no_problems');
  });

  /**
   * @description No server yet: the empty state with "Přidat server"; while loading a short text.
   * @input An empty answer; no answer yet; an answer null.
   * @output empty_title, a button that opens the form; loading, nothing sorted or counted; [].
   */
  it('shows the empty state', () => {
    render([]);
    expect(el.querySelector('.jss-empty-title')!.textContent!.trim()).toBe('js-servers.empty_title');
    (el.querySelector('.jss-empty .ss-btn') as HTMLButtonElement).click();
    expect(fixture.componentInstance.adding()).toBeTrue();

    fixture.componentInstance.servers.set(null);
    fixture.componentInstance.adding.set(false);
    fixture.detectChanges();
    expect(el.querySelector('.ss-empty')!.textContent!.trim()).toBe('js-servers.loading');
    expect([fixture.componentInstance.sorted(), fixture.componentInstance.counts().ok]).toEqual([[], 0]);

    (ctx.dataHandler as any).getQuietly.and.returnValue(of(null));
    fixture.componentInstance.load();
    expect(fixture.componentInstance.servers()).toEqual([]);
  });

  /**
   * @description A failed first load shows the error with "Zkusit znovu"; a failed quiet refresh
   *   keeps the shown list.
   * @input The first load fails; retry answers; a quiet refresh fails.
   * @output Alert load_failed; the list after retry; the list still shown, no error.
   */
  it('recovers from a failed load', () => {
    (ctx.dataHandler as any).getQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status: 500 })));
    fixture.detectChanges();
    el = fixture.nativeElement;
    expect(el.querySelector('.ss-note--fail[role="alert"]')!.textContent).toContain('js-servers.load_failed');

    (ctx.dataHandler as any).getQuietly.and.returnValue(of(servers));
    (el.querySelector('.ss-note--fail .ss-link') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(el.querySelectorAll('.jss-row').length).toBe(4);

    (ctx.dataHandler as any).getQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status: 0 })));
    fixture.componentInstance.load(true);
    fixture.detectChanges();
    expect(fixture.componentInstance.loadFailed()).toBeFalse();
    expect(el.querySelectorAll('.jss-row').length).toBe(4);
  });

  /**
   * @description Adding: the header button opens the form; a new server closes it, shows its key
   *   once and joins the list; closing the key window drops the key; an edit answer (no key) only
   *   closes the form.
   * @input Click "Přidat server"; onAdded with the server and its key; the same before the list
   *   loaded; close; onAdded without a key.
   * @output Form shown; the key window; 5 rows; a list of the new one; no key window; the form closed.
   */
  it('adds a server and shows its key once', () => {
    render();
    const page = fixture.componentInstance;
    (el.querySelector('app-page-header .ss-btn--primary') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(el.querySelector('app-js-server-form')).not.toBeNull();

    const added = server(9, 'Omega', 'never', { last_report_at: null });
    page.onAdded({ server: added, credentials: { report_id: 'srv_x', key: 'k', url: 'u', env: 'e' } });
    fixture.detectChanges();
    expect(el.querySelector('app-js-server-form')).toBeNull();
    expect(el.querySelector('app-js-server-credentials')).not.toBeNull();
    expect(el.querySelectorAll('.jss-row').length).toBe(5);

    page.servers.set(null);
    page.onAdded({ server: added, credentials: { report_id: 'srv_x', key: 'k', url: 'u', env: 'e' } });
    expect(page.servers()).toEqual([added]);

    page.created.set(null);
    page.adding.set(true);
    page.onAdded(added);
    fixture.detectChanges();
    expect([page.adding(), el.querySelector('app-js-server-credentials')]).toEqual([false, null]);
  });

  /**
   * @description The ages: now, minutes, hours, days; a server with warnings; without texts ''.
   * @input age(0), age(5), age(130), age(3000); a server with 2 warnings; texts missing (age, a
   *   filled text, the line of a new server).
   * @output 'právě teď', 'před 5 min', 'před 2 h', 'před 2 d'; 'Varování: 2' in its line; '' ×3.
   */
  it('words the ages', () => {
    render();
    const page = fixture.componentInstance;
    expect([page.age(0), page.age(5), page.age(130), page.age(3000)]).toEqual(['právě teď', 'před 5 min', 'před 2 h', 'před 2 d']);
    expect(page.meta(server(7, 'W', 'warn', { last_warnings: 2 }))).toContain('Varování: 2');
    expect(page.stateLabel('silent')).toBe('silent');
    ctx.i18n.getValue.and.returnValue('Cannot load text');
    expect([page.age(0), page.fill('missing', { a: 1 }), page.meta(server(8, 'N', 'never', { last_report_at: null, last_version: null }))]).toEqual(['', '', '']);
  });

  /**
   * @description A failed refresh keeps the list with a notice how old it is - the ages move every
   *   minute also then (and while the tab is hidden, without a request); its retry or a good
   *   refresh remove it.
   * @input Quiet failures for 2 minutes; 1 minute hidden; retry.
   * @output 'Neobnoveno – stav před 2 min.' and the server age 'před 5 min'; 'před 3 min' with no
   *   request; the notice gone; loadedAt null → 'před <age of 0>'.
   */
  it('says when the list is old', fakeAsync(() => {
    render();
    const page = fixture.componentInstance;
    const get = (ctx.dataHandler as any).getQuietly;
    get.and.returnValue(throwError(() => new HttpErrorResponse({ status: 503 })));
    tick(120_000);
    fixture.detectChanges();
    expect(el.querySelector('.ss-note span')!.textContent!.trim()).toBe('Neobnoveno – stav před 2 min.');
    expect(page.meta(servers[0])).toContain('před 5 min');
    expect(page.loadFailed()).toBeFalse();

    get.calls.reset();
    spyOnProperty(document, 'hidden').and.returnValue(true);
    tick(60_000);
    expect(get).not.toHaveBeenCalled();
    expect(page.staleText()).toBe('Neobnoveno – stav před 3 min.');

    get.and.returnValue(of(servers));
    (el.querySelector('.ss-note .ss-link') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(el.querySelector('.ss-note')).toBeNull();
    page.loadedAt.set(null);
    expect(page.staleText()).toBe('Neobnoveno – stav právě teď.');
    discardPeriodicTasks();
  }));

  /**
   * @description Quiet refresh every minute while the tab is visible; none while it is hidden.
   * @input 60 s visible; 60 s hidden.
   * @output getQuietly twice; still twice.
   */
  it('refreshes quietly every minute', fakeAsync(() => {
    render();
    tick(60_000);
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledTimes(2);
    spyOnProperty(document, 'hidden').and.returnValue(true);
    tick(60_000);
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledTimes(2);
    discardPeriodicTasks();
  }));
});
