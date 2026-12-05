/**
 * @file cancel-dialog.component.spec.ts
 * @path src/app/apps/booking/admin/cancel-dialog/cancel-dialog.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of CancelDialogComponent: cancelling one reservation, cancelling a whole
 *   day (its confirmed reservations listed first), the reason and the e-mail, a reservation
 *   cancelled meanwhile and other refusals.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { of, throwError } from 'rxjs';
import { CancelDialogComponent } from './cancel-dialog.component';
import { BookingEvent, BookingReservation, localDay } from '../booking.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('CancelDialogComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<CancelDialogComponent>;
  let component: CancelDialogComponent;
  let closed: boolean[];

  const reservation = (id: number): BookingReservation => ({
    id, event_id: 2, event: { id: 2, name: 'Sauna', capacity_unit: 'reservations' }, starts_at: '2026-12-07T08:00:00Z', ends_at: '2026-12-07T09:00:00Z',
    persons: 1, name: `Guest ${id}`, email: `g${id}@x.cz`, phone: null, note: null, status: 'confirmed', source: 'public',
    cancelled_at: null, cancel_reason: null, admin_note: null, outside_schedule: false,
  });
  const events = [{ id: 2, name: 'Sauna' }, { id: 3, name: 'Masáž' }] as BookingEvent[];

  async function create(one: BookingReservation | null, initialEventId: number | null = null, list: BookingReservation[] | null = [reservation(1), reservation(2)]): Promise<void> {
    ctx = createAdminTestContext();
    (ctx.dataHandler as any).getCollection.and.returnValue(of(list));
    await TestBed.configureTestingModule({ imports: [CancelDialogComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(CancelDialogComponent);
    component = fixture.componentInstance;
    component.reservation = one;
    component.events = events;
    component.initialEventId = initialEventId;
    closed = [];
    component.closed.subscribe(value => closed.push(value));
    fixture.detectChanges();
  }

  afterEach(() => fixture?.destroy());

  /**
   * @description One reservation: no list is loaded; the reason and the e-mail are sent; the
   *   result is reported and the popup closes with "changed".
   * @input reservation 5; reason ' Nemoc '; sendEmail true.
   * @output no GET; e-mail off by default; POST booking/reservations/5/cancel {reason: 'Nemoc',
   *   send_email: true} after ticking it; alert; closed [true].
   */
  it('cancels one reservation', async () => {
    await create(reservation(5));
    expect((ctx.dataHandler as any).getCollection).not.toHaveBeenCalled();
    expect([component.dayMode, component.count]).toEqual([false, 1]);
    expect(component.when(reservation(5))).toContain('2026');
    const post = (ctx.dataHandler as any).postQuietly;
    post.and.returnValue(of({}));
    component.reason = ' Nemoc ';
    expect(component.sendEmail).toBeFalse();
    expect(component.submitLabel).toBe('booking-reservations.cancel_button');
    component.sendEmail = true;
    component.submit();
    expect(post).toHaveBeenCalledWith('booking/reservations/5/cancel', { reason: 'Nemoc', send_email: true });
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'booking-reservations.cancel_done', 'success');
    expect(closed).toEqual([true]);
    expect(fixture.nativeElement.querySelector('.cd-item--single')).not.toBeNull();
  });

  /**
   * @description A whole day: the confirmed reservations of the chosen event and day are listed
   *   and all of them cancelled at once; a day without reservations cannot be submitted.
   * @input initial event 3; GET → 2 rows; submit; then a day without rows.
   * @output GET with event_id 3, today, upcoming; POST bulk-cancel ids [1, 2] + the day closed
   *   (default) with its note in the result; a day without reservations: only closed (ids []);
   *   without closing nothing to submit; then without the closing fields.
   */
  it('cancels a whole day', async () => {
    await create(null, 3);
    expect((ctx.dataHandler as any).getCollection).toHaveBeenCalledWith('booking/reservations', {
      event_id: 3, day: localDay(), preset: 'upcoming', no_pagination: 1, sort_by: 'starts_at', sort_direction: 'asc',
    });
    expect([component.dayMode, component.count]).toEqual([true, 2]);
    Object.assign(component, { dayReservations: null });
    expect(component.count).toBe(0);
    component.loadDay();
    expect(fixture.nativeElement.querySelectorAll('.cd-list .cd-item').length).toBe(2);
    const post = (ctx.dataHandler as any).postQuietly;
    post.and.returnValue(of({ cancelled: 2, day_closed: true }));
    expect(component.submitLabel).toBe('booking-reservations.cancel_day_button');
    component.submit();
    expect(post).toHaveBeenCalledWith('booking/reservations/bulk-cancel', {
      reason: null, send_email: false, ids: [1, 2], close_event_id: 3, close_date: localDay(),
    });
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'booking-reservations.cancel_done booking-reservations.cancel_day_closed', 'success');
    expect(closed).toEqual([true]);
    post.calls.reset();
    // a day without reservations: only closed (no ids); without closing nothing to do
    (ctx.dataHandler as any).getCollection.and.returnValue(of(null));
    component.loadDay();
    expect(component.dayReservations).toEqual([]);
    expect([component.canSubmit, component.submitLabel]).toEqual([true, 'booking-reservations.close_day_button']);
    post.and.returnValue(of({ cancelled: 0, day_closed: true }));
    component.submit();
    expect(post.calls.mostRecent().args[1]).toEqual(jasmine.objectContaining({ ids: [], close_event_id: 3 }));
    post.calls.reset();
    component.closeDay = false;
    expect(component.canSubmit).toBeFalse();
    component.submit();
    expect(post).not.toHaveBeenCalled();
    post.and.returnValue(of(null));
    component.dayReservations = [reservation(1)];
    component.submit();
    expect(post.calls.mostRecent().args[1]).toEqual({ reason: null, send_email: false, ids: [1] });
    expect(ctx.alert.open).toHaveBeenCalledTimes(3);
  });

  /**
   * @description Without an event or with a wrong day nothing is loaded; a failed load gives an
   *   empty list; the first event is chosen without an initial one.
   * @input events []; first event; day 'x'; GET fails.
   * @output dayReservations [] without GET; eventId 2; []; [].
   */
  it('handles a day without data', async () => {
    await create(null);
    expect(component.eventId).toBe(2);
    (ctx.dataHandler as any).getCollection.calls.reset();
    component.day = 'x';
    component.loadDay();
    expect((ctx.dataHandler as any).getCollection).not.toHaveBeenCalled();
    expect(component.dayReservations).toEqual([]);
    component.day = localDay();
    (ctx.dataHandler as any).getCollection.and.returnValue(throwError(() => new Error('x')));
    component.loadDay();
    expect(component.dayReservations).toEqual([]);
    component.eventId = null;
    component.loadDay();
    expect(component.dayReservations).toEqual([]);
    fixture.destroy(); TestBed.resetTestingModule();

    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [CancelDialogComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(CancelDialogComponent);
    fixture.componentInstance.events = [];
    fixture.detectChanges();
    expect(fixture.componentInstance.eventId).toBeNull();
  });

  /**
   * @description A reservation cancelled meanwhile counts as done (info); another refusal goes to
   *   the error dialog and keeps the popup; nothing while saving; closing says "nothing".
   * @input 409 BOOKING_CANCELLED; 500; saving; close().
   * @output info alert + closed [true]; reportError; no second POST; closed [true, false].
   */
  it('handles the refusals', async () => {
    await create(reservation(5));
    const post = (ctx.dataHandler as any).postQuietly;
    post.and.returnValue(throwError(() => new HttpErrorResponse({ status: 409, error: { error_code: 'BOOKING_CANCELLED' } })));
    component.submit();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'booking-reservations.cancel_already', 'info');
    expect(closed).toEqual([true]);
    const failure = new HttpErrorResponse({ status: 500 });
    post.and.returnValue(throwError(() => failure));
    component.submit();
    expect(ctx.dataHandler.reportError).toHaveBeenCalledWith(failure);
    expect(component.saving).toBeFalse();
    post.calls.reset();
    component.saving = true;
    component.submit();
    component.close();
    expect(post).not.toHaveBeenCalled();
    component.saving = false;
    component.close();
    expect(closed).toEqual([true, false]);
    expect(component.closeLabel).toBe('shared.close');
  });
});
