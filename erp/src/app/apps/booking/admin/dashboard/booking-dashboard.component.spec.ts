/**
 * @file booking-dashboard.component.spec.ts
 * @path src/app/apps/booking/admin/dashboard/booking-dashboard.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of BookingDashboardComponent: tiles requested only for the allowed
 *   pages, shortcuts by permission, the labels of the events of the log and the state of the
 *   public reservation pages in the header (status control of 'booking'), no distribution bar,
 *   today's reservations at the top (B7).
 * @dependencies src/testing/admin-test-helpers.ts (DataHandler spy, permission stub, i18n stub).
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { of, throwError } from 'rxjs';

import { BookingDashboardComponent, TODAY_SIGNAL_DEBOUNCE_MS } from './booking-dashboard.component';
import { AppStatusControlComponent } from '../../../../admin/components/app-status/app-status-control.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('BookingDashboardComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<BookingDashboardComponent>;
  let component: BookingDashboardComponent;
  const ACTIVITY_URL = 'booking/logs?per_page=8&sort_by=created_at&sort_direction=desc';
  const totals: Record<string, number> = {
    'booking/reservations?preset=today&per_page=1': 3,
    'booking/reservations?preset=upcoming&per_page=1': 12,
    'booking/events?status=active&per_page=1': 2,
    'booking/logs?per_page=1': 40,
  };
  const urls = () => (ctx.dataHandler as any).getPaginatedCollection.calls.allArgs().map((a: any[]) => a[0]);

  beforeEach(async () => {
    ctx = createAdminTestContext();
    (ctx.dataHandler as any).getPaginatedCollection.and.callFake((url: string) =>
      url === ACTIVITY_URL ? of({ data: [{ id: 1, event_type: 'reservation_created' }] }) : of({ data: [], meta: { total: totals[url] } }));
    (ctx.dataHandler as any).get.and.returnValue(of([]));
    (ctx.dataHandler as any).getCollection.and.returnValue(of([]));
    await TestBed.configureTestingModule({ imports: [BookingDashboardComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(BookingDashboardComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => fixture.destroy());

  /**
   * @description With all permissions every tile and the activity are loaded; the labels of the
   *   events: shared ones of the dashboard, own ones of the reservations, unknown ones as they are.
   * @input ngOnInit(), all permissions.
   * @output tiles today 3, upcoming 12, events 2, logs 40; 1 activity row; labels; badge classes;
   *   shortcuts reservations, events, texts (audit C8), settings, logs; a shared text taken from
   *   the own section when it has it (the title of the bars - audit C7), else from `dashboard`.
   */
  it('loads the tiles and the activity', () => {
    component.ngOnInit();
    expect(component.visibleNavSections.map(s => s.route)).toEqual([
      '/admin/booking/reservations', '/admin/booking/events', '/admin/booking/texts', '/admin/booking/settings', '/admin/booking/logs',
    ]);
    expect(component.t('bars_card_title')).toBe('dashboard.bars_card_title');
    ctx.i18n.findValue.and.callFake((path: string) => (path === 'booking-dashboard.bars_card_title' ? 'Rezervace v číslech' : null));
    expect(component.t('bars_card_title')).toBe('Rezervace v číslech');
    ctx.i18n.findValue.and.returnValue(null);
    expect(component.quickStats.map(s => [s.key, s.value])).toEqual([['today', 3], ['upcoming', 12], ['events', 2], ['logs', 40]]);
    expect(component.recentActivity.length).toBe(1);
    expect(component.eventTypeLabel('reservation_created')).toBe('dashboard.ev_label_create');
    expect(component.eventTypeLabel('reservation_cancelled')).toBe('booking-dashboard.ev_reservation_cancelled');
    expect(component.eventTypeLabel('export_csv')).toBe('dashboard.ev_label_export');
    expect(component.eventTypeLabel('something')).toBe('something');
    expect(component.eventTypeClass('reservations_bulk_cancelled')).toBe('ev-delete');
  });

  /**
   * @description Only the allowed tiles and shortcuts.
   * @input granted ['booking-reservations-view'].
   * @output two requests (today, upcoming); the shortcut of the reservations only.
   */
  it('respects the permissions', () => {
    ctx.permissions.granted = new Set(['booking-reservations-view']);
    component.ngOnInit();
    expect(urls()).toEqual(['booking/reservations?preset=today&per_page=1', 'booking/reservations?preset=upcoming&per_page=1']);
    expect(component.visibleNavSections.map(s => s.route)).toEqual(['/admin/booking/reservations']);
  });

  /**
   * @description Today's reservations: a list at the top (time, visitor, event with the persons
   *   of a persons event, a state other than confirmed), at most 12 with a link to all; the
   *   refresh reloads it; without the permission of the reservations nothing is asked; a failure
   *   gives an empty list.
   * @input getCollection → 13 rows (one attended of a persons event); render; refresh(); a failure;
   *   then without booking-reservations-view.
   * @output GET with preset today; 12 rows; the persons and the state; the link "today_more";
   *   another GET after refresh; []; no GET without the permission.
   */
  it('lists today\'s reservations at the top', () => {
    const rows = Array.from({ length: 13 }, (_, i) => ({
      id: i + 1, name: `Guest ${i + 1}`, starts_at: '2026-12-04T08:00:00Z', ends_at: '2026-12-04T09:00:00Z', persons: 2,
      status: i === 0 ? 'attended' : 'confirmed', event: { id: 1, name: 'Sauna', capacity_unit: i === 0 ? 'persons' : 'reservations' },
    }));
    const getCollection = (ctx.dataHandler as any).getCollection;
    getCollection.and.returnValue(of(rows));
    fixture.detectChanges();
    expect(getCollection).toHaveBeenCalledWith('booking/reservations', { preset: 'today', sort_by: 'starts_at', sort_direction: 'asc', no_pagination: 1 });
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelectorAll('.bd-today-row').length).toBe(12);
    expect(el.querySelector('.bd-today-row')!.textContent).toContain('booking-dashboard.today_persons');
    expect(el.querySelector('.bd-today-state')!.textContent).toContain('booking-dashboard.today_status_attended');
    expect(el.querySelector('.bd-today-more')).not.toBeNull();
    expect(component.timeOf(rows[0] as any)).toContain('–');
    expect(component.whenOf(rows[0] as any)).toContain('2026');
    component.refresh();
    expect(getCollection).toHaveBeenCalledTimes(2);
    getCollection.and.returnValue(throwError(() => new Error('x')));
    component.loadToday();
    expect(component.today).toEqual([]);
    getCollection.calls.reset();
    ctx.permissions.granted = new Set(['booking-view-dashboard']);
    component.loadToday();
    expect(getCollection).not.toHaveBeenCalled();
  });

  /**
   * @description An empty day and the loading state.
   * @input getCollection → []; before the answer.
   * @output the text 'today_empty'; the text 'today_loading' while null.
   */
  it('shows an empty day', () => {
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.bd-today-empty').textContent).toContain('booking-dashboard.today_empty');
    component.today = null;
    expect(component.todayShown).toEqual([]);
    (component as any).cd.markForCheck();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.bd-today-empty').textContent).toContain('booking-dashboard.today_loading');
    (ctx.dataHandler as any).getCollection.and.returnValue(of(null));
    component.loadToday();
    expect(component.today as unknown).toEqual([]);
  });

  /**
   * @description The header shows the state of the public reservation pages; no distribution bar.
   * @input render.
   * @output AppStatusControlComponent with appId 'booking'; showDistribution false.
   */
  it('shows the state of the public pages in the header', () => {
    fixture.detectChanges();
    const control = fixture.debugElement.query(By.directive(AppStatusControlComponent)).componentInstance as AppStatusControlComponent;
    expect(control.appId).toBe('booking');
    expect(component.showDistribution).toBeFalse();
    expect(fixture.nativeElement.querySelector('.cd-distribution-card')).toBeNull();
  });

  /**
   * @description Instant updates: a burst of signals of the reservations reloads the dashboard
   *   (the list of today, the tiles, the activity) once; a signal of the events does not.
   * @input ngOnInit(); two booking.reservations.changed and one booking.events.changed; the debounce.
   * @output refresh() called once.
   */
  it('reloads the dashboard on the signals of the reservations', fakeAsync(() => {
    component.ngOnInit();
    const load = spyOn(component, 'refresh');
    ctx.realtime.emit('booking.reservations.changed');
    ctx.realtime.emit('booking.reservations.changed');
    ctx.realtime.emit('booking.events.changed');
    tick(TODAY_SIGNAL_DEBOUNCE_MS);
    expect(load).toHaveBeenCalledTimes(1);
    component.ngOnDestroy();
  }));
});
