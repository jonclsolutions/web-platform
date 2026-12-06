/**
 * @file reservation-dialog.component.spec.ts
 * @path src/app/apps/booking/admin/reservation-dialog/reservation-dialog.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ReservationDialogComponent: the first event and its times, the
 *   length and the persons, moving the day, the note of another zone, choosing a time, the checks,
 *   creating (also over the capacity after a question) and the refusals of the API.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { of, throwError } from 'rxjs';
import { FIRST_FREE_DAYS, ReservationDialogComponent } from './reservation-dialog.component';
import { BookingEvent, BookingSlot, localDay } from '../booking.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ReservationDialogComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ReservationDialogComponent>;
  let component: ReservationDialogComponent;
  let closed: boolean[];

  const event = (extra: Partial<BookingEvent>): BookingEvent => ({ id: 1, name: 'Masáž', mode: 'slots', capacity: 2, capacity_unit: 'reservations', max_persons: null, durations: [], status: 'active', ...extra } as BookingEvent);
  const slot = (start: string, free = true): BookingSlot => ({ start, end: '10:00', starts_at: `2999-01-04T${start}:00Z`, ends_at: '2999-01-04T10:00:00Z', available: free ? 2 : 0, free });

  async function create(events: BookingEvent[], initialEventId: number | null = null, zone = 'Europe/Prague', languages: unknown = {}): Promise<void> {
    ctx = createAdminTestContext();
    (ctx.dataHandler as any).getQuietly.and.callFake(() => languages instanceof Error ? throwError(() => languages) : of(languages));
    (ctx.dataHandler as any).get.and.callFake((url: string) => of({ zone, days: [{ date: url.match(/from=([\d-]+)/)?.[1], slots: [slot('09:00'), slot('11:00', false)] }] }));
    await TestBed.configureTestingModule({ imports: [ReservationDialogComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(ReservationDialogComponent);
    component = fixture.componentInstance;
    component.events = events;
    component.initialEventId = initialEventId;
    closed = [];
    component.closed.subscribe(value => closed.push(value));
    fixture.detectChanges();
  }

  afterEach(() => fixture?.destroy());

  /**
   * @description The chosen event (or the first one) loads the times of today; a duration event
   *   asks for its length; a persons event counts persons up to its limit; the day moves.
   * @input events [slots, duration persons], initial 2; selectEvent(1); shiftDay(1).
   * @output GET of the coming month (today + 30 days, the most one request of the API takes) with duration 60 and persons (the first free day today);
   *   countsPersons, maxPersons 3; 2 slots; next day loaded (only that day from now on).
   */
  it('loads the times of the chosen event', async () => {
    await create([event({}), event({ id: 2, name: 'Sauna', mode: 'duration', durations: [60, 90], capacity_unit: 'persons', capacity: 8, max_persons: 3 })], 2);
    const get = (ctx.dataHandler as any).get;
    // until a day is chosen: the first day with a free time of the coming month (audit C2)
    expect(get.calls.mostRecent().args[0]).toBe(`booking/events/2/availability?from=${localDay()}&to=${localDay(FIRST_FREE_DAYS)}&persons=1&duration=60`);
    expect(component.day).toBe(localDay());
    // the API takes less than 31 days in one request (booking.availability_max_days)
    expect(FIRST_FREE_DAYS).toBeLessThan(31);
    expect([component.countsPersons, component.maxPersons, component.slots?.length]).toEqual([true, 3, 2]);
    expect(component.lengthLabel(90)).toBe('booking-reservations.length_hours booking-reservations.length_minutes');
    component.selectEvent('1');
    expect(get.calls.mostRecent().args[0]).not.toContain('duration');
    expect([component.countsPersons, component.maxPersons, component.duration]).toEqual([false, 2, null]);
    component.shiftDay(1);
    expect(component.day).toBe(localDay(1));
    expect(get.calls.mostRecent().args[0]).toContain(`from=${localDay(1)}&to=${localDay(1)}`);
    expect(fixture.nativeElement.querySelectorAll('.rd-slot').length).toBe(2);
    component.selectEvent(2);
    component.persons = '' as any;
    component.loadSlots();
    expect(get.calls.mostRecent().args[0]).toContain('persons=1');
    component.events = [...component.events, event({ id: 3, mode: 'duration', durations: [] })];
    component.selectEvent(3);
    expect(component.duration).toBeNull();
    component.selectEvent(99);
    expect([component.event, component.duration, component.slots]).toEqual([null, null, []]);
  });

  /**
   * @description A popup opened when today has no free time starts on the first day with one
   *   (audit C2); a day chosen in the date field is kept for the next loads; nothing free in the
   *   coming weeks - today with its message.
   * @input availability: today only full, the day after tomorrow free; chooseDay with another day;
   *   then no free day at all.
   * @output day = the day after tomorrow, its slots; the chosen day loaded alone; today.
   */
  it('starts on the first day with a free time', async () => {
    await create([event({})]);
    const get = (ctx.dataHandler as any).get;
    get.and.callFake(() => of({ zone: 'Europe/Prague', days: [
      { date: localDay(), slots: [slot('09:00', false)] }, { date: localDay(2), slots: [slot('10:00'), slot('11:00')] },
    ] }));
    component.selectEvent(1);
    expect(component.day).toBe(localDay(2));
    expect(component.slots!.length).toBe(2);

    component.day = localDay(5);
    component.chooseDay();
    expect(get.calls.mostRecent().args[0]).toContain(`from=${localDay(5)}&to=${localDay(5)}`);
    component.selectEvent(1);
    expect(component.day).toBe(localDay(5));
    fixture.destroy(); TestBed.resetTestingModule();

    await create([event({})]);
    (ctx.dataHandler as any).get.and.callFake(() => of({ days: [{ date: localDay(), slots: [] }] }));
    component.selectEvent(1);
    expect(component.day).toBe(localDay());
    (ctx.dataHandler as any).get.and.callFake(() => of(null));
    component.selectEvent(1);
    expect(component.day).toBe(localDay());
  });

  /**
   * @description No events: a note and no request; a wrong day: no times; a failed request: no
   *   times; a day the answer does not have: no times; another zone than the browser is noted.
   * @input []; day 'x'; GET fails; GET without the day; zone 'Asia/Tokyo'.
   * @output no GET; slots []; []; []; otherZone true (unless the browser is in Tokyo).
   */
  it('handles missing times', async () => {
    await create([]);
    expect((ctx.dataHandler as any).get).not.toHaveBeenCalled();
    expect(component.event).toBeNull();
    expect(component.maxPersons).toBe(1);
    expect(fixture.nativeElement.querySelector('.rd-note--warn')).not.toBeNull();
    fixture.destroy(); TestBed.resetTestingModule();

    await create([event({})], null, 'Asia/Tokyo');
    expect(component.otherZone).toBe(Intl.DateTimeFormat().resolvedOptions().timeZone !== 'Asia/Tokyo');
    component.day = 'x';
    component.loadSlots();
    expect(component.slots).toEqual([]);
    component.day = localDay();
    (ctx.dataHandler as any).get.and.returnValue(throwError(() => new Error('x')));
    component.loadSlots();
    expect([component.slots, component.loadingSlots]).toEqual([[], false]);
    (ctx.dataHandler as any).get.and.returnValue(of(null));
    component.loadSlots();
    expect([component.slots, component.zone]).toEqual([[], '']);
    expect(component.otherZone).toBeFalse();
  });

  /**
   * @description Choosing a time removes its error; begun times are recognised; the free places
   *   are labelled; the checks name the missing time, name, e-mail and wrong persons.
   * @input validate() empty; pick; past slot; persons 5 of 3.
   * @output errors slot/name/email; then persons; pick clears the slot error; labels.
   */
  it('checks the form', async () => {
    await create([event({ capacity_unit: 'persons', max_persons: 3 })]);
    component.email = 'wrong';
    expect(Object.keys(component.validate()).sort()).toEqual(['email', 'name', 'slot']);
    component.errors = component.validate();
    component.pick(component.slots![0]);
    expect(component.errors['slot']).toBeUndefined();
    component.name = 'Eva';
    component.email = 'eva@x.cz';
    component.persons = 5;
    expect(component.validate()).toEqual({ persons: 'booking-reservations.error_persons' });
    component.persons = 2;
    expect(component.validate()).toEqual({});
    expect([component.freeLabel(slot('09:00')), component.freeLabel(slot('09:00', false))]).toEqual(['booking-reservations.slot_free', 'booking-reservations.slot_full']);
  });

  /**
   * @description Creating sends the reservation and closes with "created"; a wrong form sends
   *   nothing; nothing while saving; closing without saving says "nothing".
   * @input a filled form → POST; then empty name; saving; close().
   * @output POST booking/reservations with the fields (language cz by default); closed [true];
   *   no POST; closed [true, false].
   */
  it('creates the reservation', async () => {
    await create([event({ mode: 'duration', durations: [60] })]);
    const post = (ctx.dataHandler as any).postQuietly;
    post.and.returnValue(of({}));
    component.pick(component.slots![1]);
    Object.assign(component, { name: ' Eva ', email: 'eva@x.cz ', phone: '', note: ' n ', adminNote: '', sendEmail: false });
    component.save();
    expect(post).toHaveBeenCalledWith('booking/reservations', {
      event_id: 1, starts_at: '2999-01-04T11:00:00Z', persons: 1, name: 'Eva', email: 'eva@x.cz', phone: null, note: 'n',
      admin_note: null, send_email: false, lang: 'cz', over_capacity: false, duration: 60,
    });
    expect(closed).toEqual([true]);
    post.calls.reset();
    component.name = '';
    component.save();
    expect(post).not.toHaveBeenCalled();
    component.name = 'Eva';
    component.saving = true;
    component.save();
    component.close();
    expect(post).not.toHaveBeenCalled();
    component.saving = false;
    component.close();
    expect(closed).toEqual([true, false]);
    expect(component.i18nCancel).toBe('shared.cancel');
  });

  /**
   * @description With more languages of the reservations the language of the visitor is chosen
   *   (his e-mails and cancel link) and sent; one language or failing languages give no choice.
   * @input languages cz + en; pick en; save; then [cz]; then an error.
   * @output the select with 2 options; POST lang en; no select ×2.
   */
  it('chooses the language of the visitor', async () => {
    await create([event({})], null, 'Europe/Prague', [{ code: 'cz', name: 'Čeština' }, { code: 'en', name: 'English' }]);
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelectorAll('select[name="lang"] option').length).toBe(2);
    const post = (ctx.dataHandler as any).postQuietly;
    post.and.returnValue(of({}));
    component.pick(component.slots![0]);
    Object.assign(component, { name: 'Eva', email: 'eva@x.cz', lang: 'en' });
    component.save();
    expect(post.calls.mostRecent().args[1].lang).toBe('en');
    fixture.destroy(); TestBed.resetTestingModule();

    await create([event({})], null, 'Europe/Prague', [{ code: 'cz', name: 'Čeština' }]);
    expect(fixture.nativeElement.querySelector('select[name="lang"]')).toBeNull();
    fixture.destroy(); TestBed.resetTestingModule();

    await create([event({})], null, 'Europe/Prague', new Error('x'));
    expect(component.languages).toEqual([]);
  });

  /**
   * @description The e-mail is off by default (decision #7); the times are a radio group: arrows
   *   move the choice and the focus, Home / End go to the ends, other keys do nothing; one time
   *   takes the Tab focus; a day without times: today's text vs. another day's.
   * @input render; ArrowRight, ArrowLeft, End, Home, 'a'; slots []; day today / tomorrow.
   * @output sendEmail false; the chosen time and focus follow; tabIndex 0 only on the chosen one.
   */
  it('moves the choice of the time by the keyboard', async () => {
    await create([event({})]);
    expect(component.sendEmail).toBeFalse();
    const group = fixture.nativeElement.querySelector('.rd-slots') as HTMLElement;
    const key = (name: string) => group.dispatchEvent(new KeyboardEvent('keydown', { key: name, bubbles: true, cancelable: true }));
    expect(component.slotTabIndex(0)).toBe(0);
    key('ArrowRight');
    expect(component.slot?.start).toBe('09:00');
    key('ArrowDown');
    expect(component.slot?.start).toBe('11:00');
    fixture.componentRef.changeDetectorRef.markForCheck();
    fixture.detectChanges();
    expect(document.activeElement?.textContent).toContain('11:00');
    expect([component.slotTabIndex(0), component.slotTabIndex(1)]).toEqual([-1, 0]);
    key('ArrowLeft');
    expect(component.slot?.start).toBe('09:00');
    key('End');
    expect(component.slot?.start).toBe('11:00');
    key('Home');
    expect(component.slot?.start).toBe('09:00');
    key('a');
    expect(component.slot?.start).toBe('09:00');
    component.slots = [];
    component.onSlotKey(new KeyboardEvent('keydown', { key: 'ArrowRight' }));
    component.slots = null;
    component.onSlotKey(new KeyboardEvent('keydown', { key: 'ArrowRight' }));
    expect(component.slotTabIndex(0)).toBe(0);
    expect(component.isToday).toBeTrue();
    component.day = localDay(1);
    expect(component.isToday).toBeFalse();
  });

  /**
   * @description An event counting persons sends their number.
   * @input persons event; persons 3; save.
   * @output POST with persons 3.
   */
  it('sends the persons of a persons event', async () => {
    await create([event({ capacity_unit: 'persons', capacity: 5 })]);
    const post = (ctx.dataHandler as any).postQuietly;
    post.and.returnValue(of({}));
    component.pick(component.slots![0]);
    Object.assign(component, { name: 'Eva', email: 'eva@x.cz', persons: '3' });
    component.save();
    expect(post.calls.mostRecent().args[1].persons).toBe(3);
  });

  /**
   * @description A full time asks: "yes" books it over the capacity, "no" reloads the times; a time
   *   no longer offered reloads them with its text; wrong e-mail / phone at their fields; anything
   *   else to the error dialog.
   * @input 409 SLOT_TAKEN available 0 (confirm true, then false); 422 SLOT_INVALID; 422 email; 422 phone; 500.
   * @output second POST with over_capacity true; times reloaded; the errors; reportError.
   */
  it('handles the refusals', async () => {
    await create([event({})]);
    const post = (ctx.dataHandler as any).postQuietly;
    const get = (ctx.dataHandler as any).get;
    const fill = () => { component.pick(component.slots![0]); Object.assign(component, { name: 'Eva', email: 'eva@x.cz' }); };
    const fail = (status: number, error: unknown) => throwError(() => new HttpErrorResponse({ status, error }));

    fill();
    post.and.returnValues(fail(409, { error_code: 'SLOT_TAKEN', available: 0 }), of({}));
    component.save();
    await fixture.whenStable();
    expect(post.calls.mostRecent().args[1].over_capacity).toBeTrue();
    expect(closed).toEqual([true]);

    fill();
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    post.and.returnValue(fail(409, { error_code: 'SLOT_TAKEN' }));
    get.calls.reset();
    component.save();
    await fixture.whenStable();
    expect(get).toHaveBeenCalled();

    fill();
    post.and.returnValue(fail(422, { error_code: 'SLOT_INVALID' }));
    component.save();
    await fixture.whenStable();
    expect(component.errors['slot']).toBe('booking-reservations.error_slot_invalid');

    for (const [field, text] of [['email', 'booking-reservations.field_email_error'], ['phone', 'booking-reservations.error_phone']]) {
      fill();
      post.and.returnValue(fail(422, { errors: { [field]: ['x'] } }));
      component.save();
      await fixture.whenStable();
      expect(component.errors).toEqual({ [field]: text });
    }

    fill();
    post.and.returnValue(fail(500, null));
    component.save();
    await fixture.whenStable();
    expect(ctx.dataHandler.reportError).toHaveBeenCalled();
    expect(component.saving).toBeFalse();
  });
});
