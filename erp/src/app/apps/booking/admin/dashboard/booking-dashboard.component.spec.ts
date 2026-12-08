/**
 * @file booking-dashboard.component.spec.ts
 * @path src/app/apps/booking/admin/dashboard/booking-dashboard.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of BookingDashboardComponent: the shared module dashboard for the module
 *   booking (state of the public pages in the header, the log with the filters all / errors),
 *   today's reservations right under the header (with the attention) (B7 - time, visitor, event, persons, a state
 *   badge, the link to all of them), reloaded with every reload of the dashboard, hidden without
 *   the reservations, and a burst of signals of the reservations reloading the dashboard once.
 * @dependencies src/testing/admin-test-helpers.ts (DataHandler spy - getInBackground, permission stub, i18n stub, realtime stub).
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { Observable, Subject, of, throwError } from 'rxjs';

import { BookingDashboardComponent, TODAY_LIST_LIMIT, TODAY_SIGNAL_DEBOUNCE_MS, TODAY_URL } from './booking-dashboard.component';
import { ModuleDashboardComponent } from '../../../../admin/components/dashboard/module-dashboard.component';
import { DashboardActivityComponent } from '../../../../admin/components/dashboard/dashboard-activity.component';
import { DashboardListComponent } from '../../../../admin/components/dashboard/dashboard-list.component';
import { AppStatusControlComponent } from '../../../../admin/components/app-status/app-status-control.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('BookingDashboardComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<BookingDashboardComponent>;
  let component: BookingDashboardComponent;
  /** Answer of today's reservations (a test may change it). */
  let todayAnswer: Observable<unknown>;

  /** @description 12 reservations of today (of 13), the first one attended of an event counted in persons. */
  const rows = Array.from({ length: 12 }, (_, i) => ({
    id: i + 1, name: `Guest ${i + 1}`, starts_at: '2026-12-04T08:00:00Z', ends_at: '2026-12-04T09:00:00Z', persons: 2,
    status: i === 0 ? 'attended' : 'confirmed', event: { id: 1, name: 'Sauna', capacity_unit: i === 0 ? 'persons' : 'reservations' },
  }));

  /** @description Requests of today's reservations (the background GET of the dashboard). */
  function todayCalls(): number {
    return (ctx.dataHandler.getInBackground as jasmine.Spy).calls.allArgs().filter(args => args[0] === TODAY_URL).length;
  }

  /** @description Creates the dashboard with the granted permissions. */
  async function create(granted: string[] | 'all' = 'all'): Promise<void> {
    ctx = createAdminTestContext({ granted });
    // the state of the application (AppStatusService - the header): no application listed
    (ctx.dataHandler as any).get.and.returnValue(of([]));
    todayAnswer = of({ items: rows, total: 13 });
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.callFake((url: string) =>
      url === TODAY_URL ? todayAnswer
        : of(url.startsWith('core/dashboard/trends') ? { metrics: [], labels: [] } : url.startsWith('core/dashboard/attention') ? { items: [] } : []));
    await TestBed.configureTestingModule({ imports: [BookingDashboardComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(BookingDashboardComponent);
    component = fixture.componentInstance;
  }

  /**
   * @description The shared dashboard of the module booking: the state of the public pages in the
   *   header, the log with the filters of an application log (all / changes / errors).
   * @input All permissions; render.
   * @output module booking, section booking-dashboard; AppStatusControl of 'booking'; activity
   *   of booking/logs with ['all', 'changes', 'errors'].
   */
  it('shows the shared dashboard of the reservations', async () => {
    await create();
    fixture.detectChanges();
    const dashboard = fixture.debugElement.query(By.directive(ModuleDashboardComponent)).componentInstance as ModuleDashboardComponent;
    expect([dashboard.module, dashboard.section, dashboard.appId]).toEqual(['booking', 'booking-dashboard', 'booking']);
    expect((fixture.debugElement.query(By.directive(AppStatusControlComponent)).componentInstance as AppStatusControlComponent).appId).toBe('booking');
    const activity = fixture.debugElement.query(By.directive(DashboardActivityComponent)).componentInstance as DashboardActivityComponent;
    expect([activity.log.endpoint, activity.filters]).toEqual(['booking/logs', ['all', 'changes', 'errors']]);
  });

  /**
   * @description Today's reservations right under the header (with the attention): at most TODAY_LIST_LIMIT rows with
   *   the time, the visitor, the event (with the persons of an event counted in persons) and a
   *   state other than confirmed; the link names the count when some are not listed; every
   *   reload of the dashboard loads the list again; a failure shows the error.
   * @input 12 rows of 13; render; reloaded of the dashboard; a failure of the next load.
   * @output a background GET of booking/dashboard/today; the list right after app-page-header; 12 rows; the first:
   *   lead with "–", text "Sauna · today_persons", badge today_status_attended (good), link query
   *   preset today + record 1; allLabel today_more; another GET on reload; todayFailed.
   */
  it('lists today\'s reservations at the top', async () => {
    await create();
    fixture.detectChanges();
    expect(todayCalls()).toBe(1);
    const list = fixture.nativeElement.querySelector('app-dashboard-list') as HTMLElement;
    // right under the header (what needs attention sits in the header itself)
    expect(list.previousElementSibling!.tagName.toLowerCase()).toBe('app-page-header');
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
    expect(todayCalls()).toBe(2);
    todayAnswer = throwError(() => new Error('x'));
    component.loadToday();
    expect(component.todayFailed).toBeTrue();
  });

  /**
   * @description Without the reservations there is no list and no request of it.
   * @input Granted view-booking + booking-view-dashboard.
   * @output No app-dashboard-list; no request of today's reservations.
   */
  it('hides today\'s list without the reservations', async () => {
    await create(['view-booking', 'booking-view-dashboard']);
    fixture.detectChanges();
    expect(fixture.debugElement.query(By.directive(DashboardListComponent))).toBeNull();
    expect(todayCalls()).toBe(0);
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
    todayAnswer = of({ items: [
      { ...rows[1], id: 21, status: 'no_show' },
      { ...rows[1], id: 22, event: null, status: 'unknown' },
    ], total: 2 });
    component.today = null;
    expect(component.todayAllLabel).toBe('booking-dashboard.today_all');
    component.loadToday();
    expect(component.todayRows![0].badge).toEqual({ label: 'booking-dashboard.today_status_no_show', tone: 'bad' });
    expect(component.todayRows![0].text).toBe('Sauna');
    expect(component.todayRows![1].text).toBe('');
    expect(component.todayRows![1].badge!.tone).toBe('neutral');
    expect(component.todayAllLabel).toBe('booking-dashboard.today_all');
    todayAnswer = of(null);
    component.loadToday();
    expect(component.today as unknown).toEqual([]);
    expect(component.todayRows).toEqual([]);
  });

  /**
   * @description A newer load replaces the one in flight - a late answer of the older one never
   *   overwrites the newer rows (audit D2).
   * @input A load that does not answer yet; another load answering one row; then the late answer
   *   of the first with two rows.
   * @output The first is no longer listened to; the list keeps the one row of the newer load.
   */
  it('lets a newer load replace the one in flight', async () => {
    await create();
    const slow = new Subject<unknown>();
    todayAnswer = slow;
    component.loadToday();
    expect(slow.observed).toBeTrue();
    todayAnswer = of({ items: [rows[1]], total: 1 });
    component.loadToday();
    expect(slow.observed).toBeFalse();
    slow.next({ items: [rows[1], rows[2]], total: 2 });
    expect(component.todayRows!.length).toBe(1);
    expect(component.todayTotal).toBe(1);
  });
});
