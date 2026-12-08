/**
 * @file apps.component.spec.ts
 * @path src/app/admin/core-pages/apps/apps.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AppsComponent (page "Applications"): one card per application the
 *   user may open with the link to its landing page, its state (texts, explanation, maintenance
 *   text, diagnosis) from `core/apps/status` and its maintenance switch; the errors linked to the
 *   log; an admin-only application; the folded diagnosis; refresh; the quiet refresh every 10 s;
 *   failed status; the empty state.
 * @dependencies src/testing/admin-test-helpers.ts (auth, permission, i18n stubs).
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';

import { By } from '@angular/platform-browser';
import { of, throwError } from 'rxjs';

import { AppsComponent } from './apps.component';
import { AppStatusControlComponent } from '../../components/app-status/app-status-control.component';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';
import { requiresApps } from '../../../../testing/requires-apps';

describe('AppsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<AppsComponent>;
  const diag = (errors: number, recent = errors) => ({ activity_24h: 40, errors_1h: recent, errors_24h: errors, last_activity_at: '2026-11-14T10:00:00+01:00', last_error_at: errors ? '2025-12-01T08:00:00+01:00' : null });
  const statuses = [
    { id: 'shop', health: 'offline', active: false, maintenance_message: 'Inventura', diagnostics: diag(0), checked_at: '2026-11-14T11:00:00+01:00' },
    { id: 'project-portal', health: 'warning', active: true, maintenance_message: null, diagnostics: diag(2), checked_at: '2026-11-14T11:00:05+01:00' },
  ];

  beforeEach(async () => {
    ctx = createAdminTestContext({ granted: [] });
    (ctx.dataHandler as any).getInBackground.and.returnValue(of(statuses));
    await TestBed.configureTestingModule({ imports: [AppsComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(AppsComponent);
  });

  afterEach(() => fixture.destroy());

  /**
   * @description Cards of the applications the user may open, with name, description and the
   *   "Manage" link to the first page of the application the user may open.
   * @input view-eshop + shop-orders-view, view-project-portal + project-portal-projects-view; render.
   * @output 2 cards: e-shop → /admin/shop/orders, project portal → /admin/project-portal/projects;
   *   names / descriptions from admin-layout; no empty state.
   */
  it('shows the applications the user may open', () => {
    requiresApps('web', 'shop', 'project-portal');
    ctx.permissions.granted = new Set(['view-eshop', 'shop-orders-view', 'view-project-portal', 'project-portal-projects-view']);
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const cards = Array.from(el.querySelectorAll('.apps-card'));
    expect(cards.length).toBe(2);
    expect(cards[0].querySelector('.wp-link-title')!.textContent!.trim()).toBe('admin-layout.module_shop');
    expect(cards[0].querySelector('.wp-link-desc')!.textContent!.trim()).toBe('admin-layout.app_description_shop');
    expect(Array.from(el.querySelectorAll('a.apps-card-manage')).map(a => a.getAttribute('href')))
      .toEqual(['/admin/shop/orders', '/admin/project-portal/projects']);
    expect(el.querySelector('.apps-empty')).toBeNull();
  });

  /**
   * @description Each card shows the state from `core/apps/status` (forced load) with the texts of
   *   AppStatusService, its explanation, the diagnosis and the maintenance switch; refresh asks
   *   again; the header shows the newest check.
   * @input Same permissions; shop offline with 'Inventura', portal warning with 2 errors in the
   *   last hour; refresh().
   * @output GET core/apps/status; cards --offline / --warning; texts state_maintenance /
   *   state_on_errors; shop hint_maintenance + the quoted 'Inventura' its page shows; portal
   *   hint 'apps.hint_errors';
   *   4 figures per card, no response time, errors of the portal marked; the last error with its
   *   year (2025); switch controls without their own state; checked 11:00:05; a second request.
   */
  it('shows the state and diagnosis of each application', () => {
    requiresApps('web', 'shop', 'project-portal');
    ctx.permissions.granted = new Set(['view-eshop', 'shop-orders-view', 'view-project-portal', 'project-portal-projects-view']);
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    expect((ctx.dataHandler as any).getInBackground).toHaveBeenCalledWith('core/apps/status');
    const cards = Array.from(el.querySelectorAll('.apps-card'));
    expect(cards.map(c => c.className.includes('apps-card--offline') ? 'offline' : c.className.includes('apps-card--warning') ? 'warning' : '?')).toEqual(['offline', 'warning']);
    expect(cards[0].querySelector('.apps-health')!.textContent!.trim()).toBe('app-status.state_maintenance');
    expect(cards[0].querySelector('.apps-health-hint')!.textContent!.trim()).toBe('apps.hint_maintenance');
    expect(cards[0].querySelector('q.apps-maintenance-text')!.textContent!.trim()).toBe('Inventura');
    expect(cards[1].querySelector('.apps-health')!.textContent!.trim()).toBe('app-status.state_on_errors');
    expect(cards[1].querySelector('.apps-health-hint')!.textContent!.trim()).toBe('apps.hint_errors');
    expect(cards[0].querySelectorAll('.apps-diag > div').length).toBe(4);
    expect(el.textContent).not.toContain('diag_response');
    expect(cards[1].querySelector('.apps-diag--bad dd')!.textContent!.trim()).toBe('2');
    expect(cards[1].querySelectorAll('.apps-diag dd')[3].textContent).toContain('2025');
    const controls = fixture.debugElement.queryAll(By.directive(AppStatusControlComponent)).map(d => d.componentInstance as AppStatusControlComponent);
    expect(controls.map(c => [c.appId, c.showState])).toEqual([['shop', false], ['project-portal', false]]);
    expect(el.querySelector('.apps-checked')!.textContent).toContain(new Date('2026-11-14T11:00:05+01:00').toTimeString().slice(0, 8));

    fixture.componentInstance.refresh();
    expect((ctx.dataHandler as any).getInBackground).toHaveBeenCalledTimes(2);
  });

  /**
   * @description The errors link to the log of the application filtered to errors - only when the
   *   user may open that log page; an application without a public part is "admin only" (grey
   *   when quiet). In maintenance the card shows what visitors see: the quoted text of the admin,
   *   or - without one - that the page shows its translated default text.
   * @input portal warning (2 errors) with project-portal-view-logs; js-creator ok + active null;
   *   then the portal offline with 'Back at 6', then without a text; then without the log
   *   permission.
   * @output error links to /admin/project-portal/logs?preset=errors; js-creator --neutral,
   *   state_admin, hint_admin; portal quote 'Back at 6' + hint_maintenance; without a text no
   *   quote + hint_maintenance_default; without the permission no error link.
   */
  it('links the errors, quotes the maintenance text and names an admin-only application', () => {
    requiresApps('shop', 'project-portal', 'js-creator');
    const portal = statuses[1];
    const answer = (portalState: object) => of([statuses[0], { ...portal, ...portalState },
      { id: 'js-creator', health: 'ok', active: null, maintenance_message: null, diagnostics: diag(0), checked_at: statuses[0].checked_at }]);
    (ctx.dataHandler as any).getInBackground.and.returnValue(answer({}));
    ctx.permissions.granted = new Set(['view-eshop', 'shop-orders-view', 'view-project-portal', 'project-portal-projects-view',
      'project-portal-view-logs', 'view-js-creator', 'js-creator-images-view']);
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const card = (id: string) => el.querySelector(`#apps-title-${id}`)!.closest('.apps-card') as HTMLElement;

    const links = Array.from(card('project-portal').querySelectorAll('a.apps-errors-link, .apps-diag dd a')) as HTMLAnchorElement[];
    expect(links.map(a => a.getAttribute('href'))).toEqual(['/admin/project-portal/logs?preset=errors', '/admin/project-portal/logs?preset=errors']);
    expect(links[0].textContent!.trim()).toBe('apps.show_errors');
    const creator = card('js-creator');
    expect(creator.className).toContain('apps-card--neutral');
    expect(creator.querySelector('.apps-health')!.textContent!.trim()).toBe('app-status.state_admin');
    expect(creator.querySelector('.apps-health-hint')!.textContent!.trim()).toBe('apps.hint_admin');

    (ctx.dataHandler as any).getInBackground.and.returnValue(answer({ health: 'offline', active: false, maintenance_message: 'Back at 6' }));
    fixture.componentInstance.refresh();
    fixture.detectChanges();
    expect(card('project-portal').querySelector('q.apps-maintenance-text')!.textContent!.trim()).toBe('Back at 6');
    expect(card('project-portal').querySelector('.apps-health-hint')!.textContent!.trim()).toBe('apps.hint_maintenance');

    (ctx.dataHandler as any).getInBackground.and.returnValue(answer({ health: 'offline', active: false, maintenance_message: null }));
    fixture.componentInstance.refresh();
    fixture.detectChanges();
    expect(card('project-portal').querySelector('q.apps-maintenance-text')).toBeNull();
    expect(card('project-portal').querySelector('.apps-health-hint')!.textContent!.trim()).toBe('apps.hint_maintenance_default');

    ctx.permissions.granted.delete('project-portal-view-logs');
    (ctx.dataHandler as any).getInBackground.and.returnValue(answer({}));
    fixture.componentInstance.refresh();
    fixture.detectChanges();
    expect(card('project-portal').querySelector('a.apps-errors-link')).toBeNull();
  });

  /**
   * @description The diagnosis of a card can be folded / unfolded (the button is shown on a
   *   phone only); the button names the state for assistive technologies.
   * @input shop card; click the toggle twice.
   * @output aria-expanded false → true (class apps-card--open, text diag_hide) → false (diag_show);
   *   aria-controls = id of the figures.
   */
  it('folds the diagnosis on a phone', () => {
    requiresApps('shop');
    ctx.permissions.granted = new Set(['view-eshop', 'shop-orders-view']);
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const toggle = el.querySelector('.apps-diag-toggle') as HTMLButtonElement;
    expect(toggle.getAttribute('aria-expanded')).toBe('false');
    expect(toggle.getAttribute('aria-controls')).toBe(el.querySelector('.apps-diag')!.id);
    toggle.click();
    fixture.detectChanges();
    expect(toggle.getAttribute('aria-expanded')).toBe('true');
    expect(el.querySelector('.apps-card')!.classList).toContain('apps-card--open');
    expect(toggle.textContent!.trim()).toBe('apps.diag_hide');
    toggle.click();
    fixture.detectChanges();
    expect(toggle.getAttribute('aria-expanded')).toBe('false');
    expect(toggle.textContent!.trim()).toBe('apps.diag_show');
  });

  /**
   * @description The states refresh themselves quietly every 10 s while the tab is visible and
   *   stop with the page.
   * @input render; 10 s; hidden tab 10 s; visible 10 s; destroy; 10 s.
   * @output after the first load: getInBackground('core/apps/status') 1×, still 1× while hidden,
   *   2×, still 2× after destroy.
   */
  it('refreshes the states every 10 seconds', fakeAsync(() => {
    const quiet = (ctx.dataHandler as any).getInBackground as jasmine.Spy;
    quiet.and.returnValue(of(statuses));
    fixture.detectChanges();
    // the first load runs in the background too - count only the refreshes
    quiet.calls.reset();
    tick(AppsComponent.POLL_INTERVAL_MS);
    expect(quiet).toHaveBeenCalledOnceWith('core/apps/status');

    const hidden = spyOnProperty(document, 'hidden').and.returnValue(true);
    tick(AppsComponent.POLL_INTERVAL_MS);
    expect(quiet).toHaveBeenCalledTimes(1);
    hidden.and.returnValue(false);
    tick(AppsComponent.POLL_INTERVAL_MS);
    expect(quiet).toHaveBeenCalledTimes(2);

    fixture.destroy();
    tick(AppsComponent.POLL_INTERVAL_MS);
    expect(quiet).toHaveBeenCalledTimes(2);
  }));

  /**
   * @description Instant updates (backlog B-02): a changed state of an application (signal
   *   core.apps.changed) or a re-connection refreshes at once (AppStatusService); while connected
   *   the states are asked for every 60 s, after a lost connection every 10 s again.
   * @input render; core.apps.changed; resync; connected + 10 s; 60 s; unavailable + 10 s.
   * @output after the first load: 1 request each for the signal and the resync; none after 10 s
   *   connected; one after
   *   60 s; one 10 s after the connection was lost.
   */
  it('refreshes at once on a signal and rarely while connected', fakeAsync(() => {
    const quiet = (ctx.dataHandler as any).getInBackground as jasmine.Spy;
    quiet.and.returnValue(of(statuses));
    fixture.detectChanges();
    // the first load runs in the background too - count only the refreshes
    quiet.calls.reset();
    ctx.realtime.emit('core.apps.changed');
    expect(quiet).toHaveBeenCalledTimes(1);
    ctx.realtime.resync();
    expect(quiet).toHaveBeenCalledTimes(2);

    ctx.realtime.setState('connected');
    tick(AppsComponent.POLL_INTERVAL_MS);
    expect(quiet).toHaveBeenCalledTimes(2);
    tick(AppsComponent.POLL_CONNECTED_MS - AppsComponent.POLL_INTERVAL_MS);
    expect(quiet).toHaveBeenCalledTimes(3);
    ctx.realtime.setState('unavailable');
    tick(AppsComponent.POLL_INTERVAL_MS);
    expect(quiet).toHaveBeenCalledTimes(4);
    fixture.destroy();
  }));

  /**
   * @description A failed status request is announced; the rows stay with the unknown state.
   * @input Status request fails; one application.
   * @output Alert 'apps.status_failed'; row `apps-card--unknown`.
   */
  it('reports a failed status request', () => {
    requiresApps('shop');
    (ctx.dataHandler as any).getInBackground.and.returnValue(throwError(() => new Error('down')));
    ctx.permissions.granted = new Set(['view-eshop', 'shop-orders-view']);
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('.apps-error')!.textContent!.trim()).toBe('apps.status_failed');
    expect(el.querySelector('.apps-card')!.className).toContain('apps-card--unknown');
  });

  /**
   * @description Without any application the page says so.
   * @input No permission; render.
   * @output No card; the empty text.
   */
  it('shows the empty state', () => {
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelectorAll('.apps-card').length).toBe(0);
    expect(el.querySelector('.apps-empty')!.textContent!.trim()).toBe('apps.empty');
  });
});
