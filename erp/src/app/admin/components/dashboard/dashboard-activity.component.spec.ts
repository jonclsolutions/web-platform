/**
 * @file dashboard-activity.component.spec.ts
 * @path src/app/admin/components/dashboard/dashboard-activity.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of DashboardActivityComponent: the request of the newest rows of the
 *   log, the filter chips as presets of the API, the rows grouped by day (Dnes, Včera, a date)
 *   with the labels of the log page, the colour of their action and a link to their detail, empty and
 *   error states.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';

import { DashboardActivityComponent } from './dashboard-activity.component';
import { ActivityLogRow } from './dashboard.models';
import { AuditLogPageConfig } from '../audit-log-page/audit-log-page.config';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('DashboardActivityComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<DashboardActivityComponent>;
  let component: DashboardActivityComponent;

  const LOG: AuditLogPageConfig = { endpoint: 'core/logs', section: 'core-logs', reportPermission: 'core-logs-view', eventTypes: [], modules: [] };

  /** @description A moment `days` days before now at a time of day (local). */
  function at(days: number, hour: number): string {
    const now = new Date();
    return new Date(now.getFullYear(), now.getMonth(), now.getDate() - days, hour, 5).toISOString();
  }

  /** Rows of the log - built for each test (a run that crosses midnight keeps "today" right). */
  let rows: ActivityLogRow[] = [];

  beforeEach(async () => {
    rows = [
      { id: 9, created_at: at(0, 9), event_type: 'login_success', module: 'Auth', description: 'User logged in', user_plain: 'eva@firma.cz' },
      { id: 8, created_at: at(0, 8), event_type: 'update', module: 'Role', description: 'Role updated', user_plain: 'deleted account #5' },
      { id: 7, created_at: at(1, 20), event_type: 'login_failed', module: 'Auth', description: 'Failed login', user_plain: null },
      { id: 6, created_at: at(5, 12), event_type: 'error', module: 'Role', description: 'Failure', user_plain: 'eva@firma.cz' },
    ];
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [DashboardActivityComponent], providers: ctx.providers }).compileComponents();
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(of(rows));
    fixture = TestBed.createComponent(DashboardActivityComponent);
    component = fixture.componentInstance;
    fixture.componentRef.setInput('log', LOG);
    fixture.componentRef.setInput('logsRoute', '/admin/core/logs');
    fixture.detectChanges();
  });

  /** @description Text contents of the elements of a selector. */
  function texts(selector: string): string[] {
    return Array.from(fixture.nativeElement.querySelectorAll(selector) as NodeListOf<HTMLElement>).map(el => el.textContent!.trim());
  }

  /**
   * @description The 15 newest rows are asked for and grouped by local day: today, yesterday, a
   *   date; each row has the label of the log page, its description, the author ("Smazaný účet"
   *   for a deleted one), the module, the action coloured by its kind and a link to its detail.
   * @input Rows today 9:05 and 8:05, yesterday 20:05, 5 days ago.
   * @output request core/logs?per_page=15&sort_by=created_at&sort_direction=desc; headings
   *   dashboard.day_today, dashboard.day_yesterday + a date; actions core-logs.event_login_success,
   *   core-logs.event_update …; first row href /admin/core/logs?record=9, no icon, action class
   *   auth; second author audit-log.deleted_account; third action warn (red); fourth error.
   */
  it('groups the newest rows by day with their labels and links', () => {
    expect(ctx.dataHandler.getInBackground).toHaveBeenCalledWith('core/logs?per_page=15&sort_by=created_at&sort_direction=desc');
    const days = texts('.dac-day');
    expect(days.slice(0, 2)).toEqual(['dashboard.day_today', 'dashboard.day_yesterday']);
    expect(days.length).toBe(3);
    expect(texts('.dac-action')).toEqual(['core-logs.event_login_success', 'core-logs.event_update', 'core-logs.event_login_failed', 'core-logs.event_error']);

    const links = fixture.nativeElement.querySelectorAll('a.dac-row') as NodeListOf<HTMLAnchorElement>;
    expect(links[0].getAttribute('href')).toBe('/admin/core/logs?record=9');
    expect(links[0].querySelector('app-admin-icon, svg')).toBeNull();
    expect(links[0].querySelector('.dac-action')!.classList).toContain('dac-action--auth');
    expect(links[1].querySelector('.dac-meta')!.textContent).toContain('audit-log.deleted_account');
    expect(links[2].querySelector('.dac-action')!.classList).toContain('dac-action--warn');
    expect(links[3].querySelector('.dac-action')!.classList).toContain('dac-action--error');
    expect(texts('.dac-time')[0]).toMatch(/09.05/);
  });

  /**
   * @description A filter chip asks for the rows of its preset; "Vše" for all again.
   * @input Click "Přihlášení" (auth), then "Vše".
   * @output request …&preset=auth with aria-pressed on it; then the request without a preset.
   */
  it('filters by the presets of the API', () => {
    const chips = fixture.nativeElement.querySelectorAll('.dac-filter') as NodeListOf<HTMLButtonElement>;
    expect(texts('.dac-filter')).toEqual(['dashboard.activity_filter_all', 'dashboard.activity_filter_auth', 'dashboard.activity_filter_changes', 'dashboard.activity_filter_errors']);
    chips[1].click();
    fixture.detectChanges();
    expect(ctx.dataHandler.getInBackground).toHaveBeenCalledWith('core/logs?per_page=15&sort_by=created_at&sort_direction=desc&preset=auth');
    expect(chips[1].getAttribute('aria-pressed')).toBe('true');

    chips[0].click();
    expect((ctx.dataHandler.getInBackground as jasmine.Spy).calls.mostRecent().args[0]).toBe('core/logs?per_page=15&sort_by=created_at&sort_direction=desc');
  });

  /**
   * @description No rows = a short text; a failed first load = an error text; a failed reload
   *   keeps the rows.
   * @input reload with []; a new component failing; reload of the first one failing.
   * @output rows kept with the note data_stale; dashboard.activity_empty_filtered;
   *   dashboard.activity_error.
   */
  it('shows the empty and error states', () => {
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(throwError(() => new Error('offline')));
    fixture.componentRef.setInput('reload', 1);
    fixture.detectChanges();
    expect(component.days!.length).toBe(3);
    expect(fixture.nativeElement.querySelector('.dac-empty').textContent.trim()).toBe('dashboard.data_stale');

    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(of([]));
    fixture.componentRef.setInput('reload', 2);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.dac-empty').textContent.trim()).toBe('dashboard.activity_empty_filtered');

    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(throwError(() => new Error('offline')));
    const second = TestBed.createComponent(DashboardActivityComponent);
    second.componentRef.setInput('log', LOG);
    second.componentRef.setInput('logsRoute', '/admin/core/logs');
    second.detectChanges();
    expect(second.nativeElement.querySelector('.dac-empty').textContent.trim()).toBe('dashboard.activity_error');
  });
  /**
   * @description Another filter keeps the shown rows (dimmed) until its answer - the page does not
   *   collapse to a skeleton and jump back; when it fails, the error replaces the rows of the
   *   other filter.
   * @input A pending answer of "Chyby"; then its rows; then "Přihlášení" failing.
   * @output while pending: the 3 days still shown, .dac-days--loading, no skeleton; then the new
   *   rows without the dimming; after the failure: no rows, dashboard.activity_error.
   */
  it('keeps the rows while another filter loads', () => {
    const answer = new Subject<ActivityLogRow[]>();
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(answer);
    const chips = fixture.nativeElement.querySelectorAll('.dac-filter') as NodeListOf<HTMLButtonElement>;
    chips[3].click();
    fixture.detectChanges();
    expect(component.days!.length).toBe(3);
    expect(fixture.nativeElement.querySelector('.dac-days--loading')).not.toBeNull();
    expect(fixture.nativeElement.querySelector('.dac-skeleton')).toBeNull();

    answer.next([rows[3]]);
    fixture.detectChanges();
    expect(component.days!.length).toBe(1);
    expect(fixture.nativeElement.querySelector('.dac-days--loading')).toBeNull();

    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(throwError(() => new Error('offline')));
    chips[1].click();
    fixture.detectChanges();
    expect(component.days).toBeNull();
    expect(fixture.nativeElement.querySelector('.dac-empty').textContent.trim()).toBe('dashboard.activity_error');
  });
});
