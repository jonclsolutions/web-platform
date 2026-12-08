/**
 * @file booking-dashboard.component.spec.ts
 * @path src/app/apps/booking/admin/dashboard/booking-dashboard.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of BookingDashboardComponent: the shared module dashboard for the module
 *   booking (state of the public pages in the header, the log with the filters all / errors),
 *   today's reservations right after the attention (B7 - time, visitor, event, persons, a state
 *   badge, the link to all of them), reloaded with every reload of the dashboard, hidden without
 *   the reservations, and a burst of signals of the reservations reloading the dashboard once.
 * @dependencies src/testing/admin-test-helpers.ts (DataHandler spy, permission stub, i18n stub, realtime stub).
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { of, throwError } from 'rxjs';

import { BookingDashboardComponent, TODAY_LIST_LIMIT, TODAY_SIGNAL_DEBOUNCE_MS } from './booking-dashboard.component';
import { ModuleDashboardComponent } from '../../../../admin/components/dashboard/module-dashboard.component';
import { DashboardActivityComponent } from '../../../../admin/components/dashboard/dashboard-activity.component';
import { DashboardListComponent } from '../../../../admin/components/dashboard/dashboard-list.component';
import { AppStatusControlComponent } from '../../../../admin/components/app-status/app-status-control.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('BookingDashboardComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<BookingDashboardComponent>;
  let component: BookingDashboardComponent;
  let getCollection: jasmine.Spy;

  /** @description 13 reservations of today, the first one attended of an event counted in persons. */
  const rows = Array.from({ length: 13 }, (_, i) => ({
    id: i + 1, name: `Guest ${i + 1}`, starts_at: '2026-12-04T08:00:00Z', ends_at: '2026-12-04T09:00:00Z', persons: 2,
    status: i === 0 ? 'attended' : 'confirmed', event: { id: 1, name: 'Sauna', capacity_unit: i === 0 ? 'persons' : 'reservations' },
  }));

  /** @description Creates the dashboard with the granted permissions. */
  async function create(granted: string[] | 'all' = 'all'): Promise<void> {
    ctx = createAdminTestContext({ granted });
    // the state of the application (AppStatusService - the header): no application listed
    (ctx.dataHandler as any).get.and.returnValue(of([]));
    (ctx.dataHandler.getQuietly as jasmine.Spy).and.callFake((url: string) =>
      of(url.startsWith('core/dashboard/trends') ? { metrics: [], labels: [] } : url.startsWith('core/dashboard/attention') ? { items: [] } : []));
    getCollection = (ctx.dataHandler as any).getCollection.and.returnValue(of(rows));
    await TestBed.configureTestingModule({ imports: [BookingDashboardComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(BookingDashboardComponent);
    component = fixture.componentInstance;
  }

  /**
   * @description The shared dashboard of the module booking: the state of the public pages in the
   *   header, the log with the filters all / errors (its own event types are no "changes").
   * @input All permissions; render.
   * @output module booking, section booking-dashboard; AppStatusControl of 'booking'; activity
   *   of booking/logs with ['all', 'errors'].
   */
  it('shows the shared dashboard of the reservations', async () => {
    await create();
    fixture.detectChanges();
    const dashboard = fixture.debugElement.query(By.directive(ModuleDashboardComponent)).componentInstance as ModuleDashboardComponent;
    expect([dashboard.module, dashboard.section, dashboard.appId]).toEqual(['booking', 'booking-dashboard', 'booking']);
    expect((fixture.debugElement.query(By.directive(AppStatusControlComponent)).componentInstance as AppStatusControlComponent).appId).toBe('booking');
    const activity = fixture.debugElement.query(By.directive(DashboardActivityComponent)).componentInstance as DashboardActivityComponent;
    expect([activity.log.endpoint, activity.filters]).toEqual(['booking/logs', ['all', 'errors']]);
  });

  /**
   * @description Today's reservations right after the attention: at most TODAY_LIST_LIMIT rows with
   *   the time, the visitor, the event (with the persons of an event counted in persons) and a
   *   state other than confirmed; the link names the count when some are not listed; every
   *   reload of the dashboard loads the list again; a failure shows the error.
   * @input 13 rows; render; reloaded of the dashboard; a failure of the next load.
   * @output GET preset today; the list right after app-dashboard-attention; 12 rows; the first:
   *   lead with "–", text "Sauna · today_persons", badge today_status_attended (good), link query
   *   preset today + record 1; allLabel today_more; another GET on reload; todayFailed.
   */
  it('lists today\'s reservations at the top', async () => {
    await create();
    fixture.detectChanges();
    expect(getCollection).toHaveBeenCalledWith('booking/reservations', { preset: 'today', sort_by: 'starts_at', sort_direction: 'asc', no_pagination: 1 });
    const list = fixture.nativeElement.querySelector('app-dashboard-list') as HTMLElement;
    expect(list.previousElementSibling!.tagName.toLowerCase()).toBe('app-dashboard-attention');
    expect(component.todayRows!.length).toBe(TODAY_LIST_LIMIT);
    expect(list.querySelectorAll('.dls-row').length).toBe(TODAY_LIST_LIMIT);
    const first = component.todayRows![0];
    expect(first.lead).toContain('–');
    expect(first.text).toBe('Sauna · booking-dashboard.today_persons');
    expect(first.badge).toEqual({ label: 'booking-dashboard.today_status_attended', tone: 'good' });
    expect(first.query).toEqual({ preset: 'today', record: 1 });
    expect(component.todayRows![1].badge).toBeUndefined();
    expect(component.todayAllLabel).toBe('booking-dashboard.today_more');

    fixture.debugElement.query(By.directive(ModuleDashboardComponent)).componentInstance.reload();
    expect(getCollection).toHaveBeenCalledTimes(2);
    getCollection.and.returnValue(throwError(() => new Error('x')));
    component.loadToday();
    expect(component.todayFailed).toBeTrue();
  });

  /**
   * @description Without the reservations there is no list and no request of it.
   * @input Granted view-booking + booking-view-dashboard.
   * @output No app-dashboard-list; getCollection not called.
   */
  it('hides today\'s list without the reservations', async () => {
    await create(['view-booking', 'booking-view-dashboard']);
    fixture.detectChanges();
    expect(fixture.debugElement.query(By.directive(DashboardListComponent))).toBeNull();
    expect(getCollection).not.toHaveBeenCalled();
  });

  /**
   * @description Instant updates: a burst of signals of the reservations reloads the dashboard
   *   once; a signal of the events does not.
   * @input Render; two booking.reservations.changed and one booking.events.changed; the debounce.
   * @output ModuleDashboardComponent.reload() called once.
   */
  it('reloads the dashboard on the signals of the reservations', fakeAsync(() => {
    create();
    tick();
    fixture.detectChanges();
    const reload = spyOn(component.dashboard!, 'reload');
    ctx.realtime.emit('booking.reservations.changed');
    ctx.realtime.emit('booking.reservations.changed');
    ctx.realtime.emit('booking.events.changed');
    tick(TODAY_SIGNAL_DEBOUNCE_MS);
    expect(reload).toHaveBeenCalledTimes(1);
    fixture.destroy();
  }));
  /**
   * @description The other cases of today's list: a no-show (red), a reservation without its
   *   event, fewer than the limit (the link without a count), an empty answer.
   * @input Two rows (no_show of an event counted in reservations; one without an event); then null.
   * @output badge today_status_no_show (bad); text '' and a neutral badge for the row without an
   *   event in an unknown state; allLabel today_all (also before the load); [] for null.
   */
  it('lists the other cases of today', async () => {
    await create();
    getCollection.and.returnValue(of([
      { ...rows[1], id: 21, status: 'no_show' },
      { ...rows[1], id: 22, event: undefined, status: 'unknown' },
    ]));
    component.today = null;
    expect(component.todayAllLabel).toBe('booking-dashboard.today_all');
    component.loadToday();
    expect(component.todayRows![0].badge).toEqual({ label: 'booking-dashboard.today_status_no_show', tone: 'bad' });
    expect(component.todayRows![0].text).toBe('Sauna');
    expect(component.todayRows![1].text).toBe('');
    expect(component.todayRows![1].badge!.tone).toBe('neutral');
    expect(component.todayAllLabel).toBe('booking-dashboard.today_all');
    getCollection.and.returnValue(of(null));
    component.loadToday();
    expect(component.today as unknown).toEqual([]);
    expect(component.todayRows).toEqual([]);
  });
});
