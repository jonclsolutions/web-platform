/**
 * @file event-detail.component.spec.ts
 * @path src/app/apps/booking/admin/event-detail/event-detail.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of EventDetailComponent: loading the event (also missing / failing),
 *   the form and its dirty state, the weekly times with the generator, copying and clearing a
 *   day, the change of the mode, the exceptions with their own times, the links (copy, a new
 *   secret link), the checks of the form, saving (also a taken address), discarding, deleting
 *   and leaving with unsaved changes.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles), ActivatedRoute (the id), Router
 *   (spy on navigate), navigator.clipboard (spy).
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { ActivatedRoute, Router, convertToParamMap } from '@angular/router';
import { HttpErrorResponse } from '@angular/common/http';
import { of, throwError } from 'rxjs';
import { EventDetailComponent } from './event-detail.component';
import { BookingEvent } from '../booking.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('EventDetailComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<EventDetailComponent>;
  let component: EventDetailComponent;
  let navigate: jasmine.Spy;

  /** A stored slots event with one Monday time and one closed exception. */
  const stored = (extra: Partial<BookingEvent> = {}): BookingEvent => ({
    id: 4, name: 'Masáž', description: null, location: null, slug: 'masaz', visibility: 'public', status: 'active',
    pause_message: null, mode: 'slots', capacity: 1, capacity_unit: 'reservations', max_persons: null, slot_step_minutes: null,
    durations: [], min_notice_minutes: 120, max_days_ahead: 60, allow_client_cancel: true, cancel_notice_minutes: 1440,
    max_active_per_email: 2, field_phone: 'optional', field_note: 'optional', note_health_warning: false, confirmation_note: null,
    public_url: 'https://x.cz/booking/masaz', link_url: 'https://x.cz/booking/link/abc', upcoming_count: 0,
    rules: [{ weekday: 1, start_time: '09:00', end_time: null, duration_minutes: 60 }],
    exceptions: [{ date: '2026-12-24', closed: true, rules: [], note: 'Vánoce' }],
    ...extra,
  });

  /** Languages of the reservations: Czech, English and German being prepared. */
  const languages = [{ code: 'cz', name: 'Čeština', active: true }, { code: 'en', name: 'English', active: true }, { code: 'de', name: 'Deutsch', active: false }];

  async function create(id = '4', answer: unknown = stored(), langs: unknown = languages): Promise<void> {
    ctx = createAdminTestContext();
    const getQuietly = (ctx.dataHandler as any).getQuietly;
    getQuietly.and.callFake((url: string) => {
      if (url === 'languages/booking') return langs instanceof Error ? throwError(() => langs) : of(langs);
      return answer instanceof HttpErrorResponse ? throwError(() => answer) : of(answer);
    });
    await TestBed.configureTestingModule({
      imports: [EventDetailComponent],
      providers: [...ctx.providers, { provide: ActivatedRoute, useValue: { snapshot: { paramMap: convertToParamMap({ id }) } } }],
    }).compileComponents();
    navigate = spyOn(TestBed.inject(Router), 'navigate').and.returnValue(Promise.resolve(true));
    fixture = TestBed.createComponent(EventDetailComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  }

  afterEach(() => fixture?.destroy());

  /**
   * @description The event is loaded into the form: spans as numbers with units, the times and the
   *   exceptions; the page shows its cards and is not dirty.
   * @input GET booking/events/4 → the stored event.
   * @output draft name, notice 2 hours, cancel 1 day; 1 rule, 1 exception; not dirty; 8 cards.
   */
  it('loads the event into the form', async () => {
    await create();
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith('booking/events/4');
    expect([component.draft.texts.name['cz'], component.draft.notice_value, component.draft.notice_unit, component.draft.cancel_value, component.draft.cancel_unit])
      .toEqual(['Masáž', 2, 'hours', 1, 'days']);
    expect([component.rules.length, component.exceptions.length, component.exceptionAdders.length]).toEqual([1, 1, 1]);
    expect(component.isDirty).toBeFalse();
    expect(fixture.nativeElement.querySelectorAll('.ed-card').length).toBe(8);
    expect(component.t('title')).toBe('booking-event-detail.title');
  });

  /**
   * @description A missing event: a wrong id, an empty answer, 404 - "not found"; another error
   *   goes to the error dialog. Missing values of an answer get defaults.
   * @input id 'x'; answer {}; 404; 500; an event with nulls.
   * @output notFound true ×3; reportError for 500; defaults in the draft.
   */
  it('handles a missing event', async () => {
    await create('x');
    expect(component.notFound).toBeTrue();
    expect((ctx.dataHandler as any).getQuietly).not.toHaveBeenCalledWith('booking/events/NaN');
    expect((ctx.dataHandler as any).getQuietly.calls.allArgs()).toEqual([['languages/booking']]);
    fixture.destroy(); TestBed.resetTestingModule();

    await create('4', {});
    expect(component.notFound).toBeTrue();
    expect(fixture.nativeElement.querySelector('.ed-state--error')).not.toBeNull();
    fixture.destroy(); TestBed.resetTestingModule();

    await create('4', new HttpErrorResponse({ status: 404 }));
    expect(component.notFound).toBeTrue();
    fixture.destroy(); TestBed.resetTestingModule();

    const failure = new HttpErrorResponse({ status: 500 });
    await create('4', failure);
    expect(component.notFound).toBeFalse();
    expect(ctx.dataHandler.reportError).toHaveBeenCalledWith(failure);
    fixture.destroy(); TestBed.resetTestingModule();

    await create('4', { id: 4, link_url: 'l', exceptions: [{ date: '2026-12-31', closed: true }] });
    expect(component.draft).toEqual(jasmine.objectContaining({
      texts: { name: {}, description: {}, location: {}, pause_message: {}, confirmation_note: {} }, visibility: 'public', status: 'active', mode: 'slots', capacity: 1, capacity_unit: 'reservations',
      max_days_ahead: 60, field_phone: 'optional', field_note: 'optional', notice_unit: 'hours',
      // no limits stored: both off, with the numbers offered for switching them on
      limit_email: false, max_active_per_email: 2, limit_ip: false, max_active_per_ip: 3,
    }));
    expect(component.rules).toEqual([]);
    expect(component.exceptions).toEqual([{ date: '2026-12-31', closed: true, note: '', rules: [] }]);
    (component as any).applyEvent({ id: 4, link_url: 'l' });
    expect(component.exceptions).toEqual([]);
  });

  /**
   * @description Labels of the times: a slot with its length, an opening interval; the days; the
   *   times of one day in order.
   * @input rulesOf(1) with 10:00 and 09:00; ruleLabel in both modes; weekdayLabel(3).
   * @output 09:00 first; "09:00 · …length_hours"; "10:00–12:00"; 'booking-event-detail.weekday_3'.
   */
  it('labels the times', async () => {
    await create();
    component.rules.push({ weekday: 1, start_time: '08:00', duration_minutes: 60 }, { weekday: 1, start_time: '09:00', duration_minutes: 30 },
      { weekday: 1, start_time: '09:00' }, { weekday: 2, start_time: '10:00', end_time: '12:00' }, { weekday: 2, start_time: '10:00', end_time: '11:00' });
    expect(component.rulesOf(1).map(r => `${r.start_time}/${r.duration_minutes ?? '-'}`)).toEqual(['08:00/60', '09:00/-', '09:00/30', '09:00/60']);
    expect(component.rulesOf(2).map(r => r.end_time)).toEqual(['11:00', '12:00']);
    const byStart = (EventDetailComponent as any).byStart;
    expect(byStart({ start_time: '09:00', duration_minutes: 30 }, { start_time: '09:00' })).toBe(30);
    expect(byStart({ start_time: '09:00' }, { start_time: '09:00', duration_minutes: 30 })).toBe(-30);
    component.rules = component.rules.filter(r => r.weekday === 1 && r.duration_minutes !== 30 && r.duration_minutes !== undefined);
    expect(component.ruleLabel({ start_time: '09:00', duration_minutes: 90 })).toBe('09:00 · booking-event-detail.length_hours booking-event-detail.length_minutes');
    expect(component.ruleLabel({ start_time: '09:00' })).toBe('09:00 · booking-event-detail.length_minutes');
    component.draft.mode = 'duration';
    expect(component.ruleLabel({ start_time: '10:00', end_time: '12:00' })).toBe('10:00–12:00');
    expect(component.ruleLabel({ start_time: '10:00' })).toBe('10:00–');
    expect(component.weekdayLabel(3)).toBe('booking-event-detail.weekday_3');
    expect(component.rulesCount).toBe(2);
  });

  /**
   * @description The generator adds slots to the chosen days without doubling them; no day / no
   *   time is refused with its text; a later success removes the text. Opening hours: one interval.
   * @input Mon+Tue 09:00–11:00 every 60 length 60; no day; a bad time; duration mode 10:00–12:00 / 12:00–10:00.
   * @output Monday 09:00 not doubled + 10:00; Tuesday 2; errors; one interval; [] for a wrong order.
   */
  it('generates the weekly times', async () => {
    await create();
    component.generator = { days: { 1: true, 2: true }, from: '09:00', to: '11:00', midnight: false, every: 60, length: 60 };
    expect(component.generatedTimes().length).toBe(2);
    component.addGenerated();
    expect(component.rulesOf(1).map(r => r.start_time)).toEqual(['09:00', '10:00']);
    expect(component.rulesOf(2).length).toBe(2);
    expect(component.isDirty).toBeTrue();

    component.generator.days = {};
    component.addGenerated();
    expect(component.errors['generator']).toBe('booking-event-detail.error_generator_days');
    component.generator.days = { 3: true };
    component.generator.to = '09:30';
    component.addGenerated();
    expect(component.errors['generator']).toBe('booking-event-detail.error_generator_times');
    component.generator.to = '10:00';
    component.addGenerated();
    expect(component.errors['generator']).toBeUndefined();
    expect(component.rulesOf(3).length).toBe(1);

    component.draft.mode = 'duration';
    component.generator.from = '10:00';
    component.generator.to = '12:00';
    expect(component.generatedTimes()).toEqual([{ start_time: '10:00', end_time: '12:00' }]);
    component.generator.to = '09:00';
    expect(component.generatedTimes()).toEqual([]);
    // until midnight: the end 24:00 (B16)
    component.generator.midnight = true;
    expect(component.generatedTimes()).toEqual([{ start_time: '10:00', end_time: '24:00' }]);
    component.draft.mode = 'slots';
    component.generator = { days: { 6: true }, from: '22:00', to: '', midnight: true, every: 60, length: 60 };
    component.addGenerated();
    expect(component.rulesOf(6).map(r => r.start_time)).toEqual(['22:00', '23:00']);
  });

  /**
   * @description Enter in the generator adds its times instead of saving the event (B28).
   * @input keydown Enter on a field of the generator.
   * @output preventDefault; the times added; no PUT.
   */
  it('adds the times on Enter in the generator', async () => {
    await create();
    const event = new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
    const before = component.rules.length;
    const input = fixture.nativeElement.querySelector('[name="gen_from"]') as HTMLInputElement;
    input.dispatchEvent(event);
    expect(event.defaultPrevented).toBeTrue();
    expect(component.rules.length).toBeGreaterThan(before);
    expect((ctx.dataHandler as any).putQuietly).not.toHaveBeenCalled();
  });

  /**
   * @description A time is removed alone, a day cleared, a day copied to the other days of the
   *   generator (replacing their times).
   * @input Monday 09:00 + 10:00, Tuesday 08:00; copy Monday to Mon–Wed; remove one; clear Tuesday.
   * @output Tuesday and Wednesday = Monday; one less; Tuesday empty.
   */
  it('copies, removes and clears times', async () => {
    await create();
    component.rules.push({ weekday: 1, start_time: '10:00', duration_minutes: 60 }, { weekday: 2, start_time: '08:00', duration_minutes: 30 });
    component.generator.days = { 1: true, 2: true, 3: true };
    component.copyDay(1);
    expect(component.rulesOf(2).map(r => r.start_time)).toEqual(['09:00', '10:00']);
    expect(component.rulesOf(3).map(r => r.start_time)).toEqual(['09:00', '10:00']);
    component.removeRule(component.rulesOf(3)[0]);
    expect(component.rulesOf(3).length).toBe(1);
    component.clearDay(2);
    expect(component.rulesOf(2)).toEqual([]);
  });

  /**
   * @description Another mode with times asks first: "no" keeps everything, "yes" removes the
   *   weekly times and the own times of the exceptions and gives the duration mode its defaults;
   *   the same mode or a mode without times changes without a question.
   * @input changeMode('slots'); 'duration' with confirm false / true; back to 'slots' without times.
   * @output nothing; unchanged; cleared + step 30 + "60"; no question.
   */
  it('changes the mode after a question', async () => {
    await create('4', stored({ exceptions: [{ date: '2026-12-31', closed: false, rules: [{ start_time: '09:00', duration_minutes: 60 }], note: null }] }));
    await component.changeMode('slots');
    expect(ctx.confirm.open).not.toHaveBeenCalled();
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.changeMode('duration');
    expect([component.draft.mode, component.rules.length]).toEqual(['slots', 1]);
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    await component.changeMode('duration');
    expect([component.draft.mode, component.rules.length, component.exceptions[0].rules.length]).toEqual(['duration', 0, 0]);
    expect([component.draft.slot_step_minutes, component.draft.durations]).toEqual([30, '60']);
    component.draft.durations = '90';
    await component.changeMode('slots');
    ctx.confirm.open.calls.reset();
    component.draft.slot_step_minutes = 15;
    await component.changeMode('duration');
    expect(ctx.confirm.open).not.toHaveBeenCalled();
    expect([component.draft.slot_step_minutes, component.draft.durations]).toEqual([15, '90']);
  });

  /**
   * @description Exceptions: a bad or doubled date is refused; a new one is closed and sorted by
   *   date; own times are added (not twice) and removed; a bad time is refused; removing one
   *   removes its adder too; past exceptions are recognised; a date is readable.
   * @input '', '2026-12-24' (exists), '2026-12-20'; times in both modes; removeException(0).
   * @output the errors; order 20., 24.; closed false after a time; one time; …
   */
  it('edits the exceptions', async () => {
    await create();
    component.newExceptionDate = '';
    component.addException();
    expect(component.errors['new_exception']).toBe('booking-event-detail.error_exception_date');
    component.newExceptionDate = '2026-12-24';
    component.addException();
    expect(component.errors['new_exception']).toBe('booking-event-detail.error_exception_duplicate');
    component.newExceptionDate = '2026-12-20';
    component.addException();
    expect(component.errors['new_exception']).toBeUndefined();
    expect(component.exceptions.map(e => e.date)).toEqual(['2026-12-20', '2026-12-24']);
    expect(component.exceptions[0].closed).toBeTrue();

    component.exceptionAdders[0] = { from: '10:00', to: '12:00', midnight: false, length: 45 };
    component.addExceptionTime(0);
    component.addExceptionTime(0);
    expect(component.exceptions[0]).toEqual(jasmine.objectContaining({ closed: false, rules: [{ start_time: '10:00', duration_minutes: 45 }] }));
    component.exceptionAdders[0].length = 2;
    component.addExceptionTime(0);
    expect(component.errors['exception_0']).toBe('booking-event-detail.error_exception_time');
    component.exceptionAdders[0].length = 30;
    component.exceptionAdders[0].from = '08:00';
    component.addExceptionTime(0);
    expect(component.errors['exception_0']).toBeUndefined();
    expect(component.exceptions[0].rules.map(r => r.start_time)).toEqual(['08:00', '10:00']);
    component.removeExceptionTime(0, component.exceptions[0].rules[0]);
    expect(component.exceptions[0].rules.length).toBe(1);

    component.draft.mode = 'duration';
    component.exceptionAdders[1] = { from: '12:00', to: '10:00', midnight: false, length: null };
    component.addExceptionTime(1);
    expect(component.errors['exception_1']).toBe('booking-event-detail.error_exception_time');
    component.exceptionAdders[1].to = '14:00';
    component.addExceptionTime(1);
    component.addExceptionTime(1);
    expect(component.exceptions[1].rules).toEqual([{ start_time: '12:00', end_time: '14:00' }]);
    component.exceptionAdders[1].midnight = true;
    component.addExceptionTime(1);
    expect(component.exceptions[1].rules[1]).toEqual({ start_time: '12:00', end_time: '24:00' });

    component.removeException(0);
    expect([component.exceptions.length, component.exceptionAdders.length]).toEqual([1, 1]);
    expect(component.isPastException('2000-01-01')).toBeTrue();
    expect(component.isPastException('2999-01-01')).toBeFalse();
    expect(component.exceptionDateLabel('2026-12-24')).toContain('24');
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelectorAll('.ed-exception').length).toBe(1);
  });

  /**
   * @description The header: the author with the history (B6), the reservations of the event and
   *   the page for the visitors (B25 - not of an archived event); past exceptions folded (B24).
   * @input A loaded event with a past exception; render; toggle the past ones; an archived event.
   * @output app-record-authorship; links to the reservations (?event_id=4) and the public URL
   *   (each with its text as the tooltip);
   *   the past exception hidden, then shown; visitorUrl the link without a public address, null
   *   without both; no link to the reservations without their permission.
   */
  it('shows the author, the links and folds old exceptions', async () => {
    await create('4', stored({ exceptions: [{ date: '2000-01-01', closed: true, rules: [], note: null }, { date: '2999-01-01', closed: true, rules: [], note: null }] }));
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('app-record-authorship')).not.toBeNull();
    const links = Array.from(el.querySelectorAll('a.ed-head-action')) as HTMLAnchorElement[];
    expect(links[0].getAttribute('href')).toBe('/admin/booking/reservations?event_id=4');
    expect(links[1].getAttribute('href')).toBe('https://x.cz/booking/masaz');
    // on a phone only the icon shows - the text stays as the name and the tooltip
    expect(links.every(link => !!link.title && link.querySelector('.ed-head-label')!.textContent!.trim() === link.title)).toBeTrue();
    expect(component.pastExceptionsCount).toBe(1);
    expect(el.querySelectorAll('.ed-exception').length).toBe(1);
    component.showPastExceptions = true;
    fixture.componentRef.changeDetectorRef.markForCheck();
    fixture.detectChanges();
    expect(el.querySelectorAll('.ed-exception').length).toBe(2);
    expect(component.showsException('2000-01-01')).toBeTrue();
    component.event = { ...component.event!, public_url: null };
    expect(component.visitorUrl).toBe('https://x.cz/booking/link/abc');
    component.event = { ...component.event!, link_url: '' };
    expect(component.visitorUrl).toBeNull();
    // without the permission of the reservations no link to them
    ctx.permissions.granted = new Set(['booking-events-manage']);
    (component as any).cd.markForCheck();
    fixture.detectChanges();
    expect(component.canSeeReservations).toBeFalse();
    expect(el.querySelectorAll('a.ed-head-action').length).toBe(0);
  });

  /**
   * @description A mistake of a folded old exception (its times removed by a change of the mode)
   *   unfolds the old exceptions, so the red field is visible.
   * @input An old exception with own times; change of the mode (yes); save.
   * @output the warning; showPastExceptions true; no PUT.
   */
  it('unfolds an old exception with a mistake', async () => {
    await create('4', stored({ exceptions: [{ date: '2000-01-01', closed: false, rules: [{ start_time: '09:00', duration_minutes: 60 }], note: null }] }));
    expect(component.showPastExceptions).toBeFalse();
    await component.changeMode('duration');
    component.save();
    expect(component.errors['exception_0']).toBe('booking-event-detail.error_exception_empty');
    expect(component.showPastExceptions).toBeTrue();
    expect((ctx.dataHandler as any).putQuietly).not.toHaveBeenCalled();
  });

  /**
   * @description Copying a link: done (a short confirmation that goes away), refused or without a
   *   clipboard (an error text); nothing without an address.
   * @input copyLink('public') resolves; 'link' rejects; no clipboard; no public address.
   * @output copied 'public' then null after 2 s; error alerts ×2; no write.
   */
  it('copies the links', fakeAsync(() => {
    create();
    tick();
    const write = spyOn(navigator.clipboard, 'writeText').and.returnValue(Promise.resolve());
    component.copyLink('public');
    tick();
    expect(write).toHaveBeenCalledWith('https://x.cz/booking/masaz');
    expect(component.copied).toBe('public');
    tick(2000);
    expect(component.copied).toBeNull();

    write.and.returnValue(Promise.reject(new Error('denied')));
    component.copyLink('link');
    tick();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'booking-event-detail.copy_failed', 'danger');

    const clipboard = spyOnProperty(navigator, 'clipboard', 'get').and.returnValue(undefined as any);
    component.copyLink('link');
    expect(ctx.alert.open).toHaveBeenCalledTimes(2);
    clipboard.and.callThrough();

    write.calls.reset();
    component.event = { ...component.event!, public_url: null };
    component.copyLink('public');
    expect(write).not.toHaveBeenCalled();
  }));

  /**
   * @description A new secret link after a question; "no" does nothing; the new link replaces the
   *   old one in the page without touching the form.
   * @input confirm false; confirm true → {link_url: 'new'}.
   * @output no POST; POST booking/events/4/link; link_url 'new'; success alert.
   */
  it('creates a new secret link', async () => {
    await create();
    const post = (ctx.dataHandler as any).post;
    post.and.returnValue(of({ link_url: 'new' }));
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.regenerateLink();
    expect(post).not.toHaveBeenCalled();
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    component.draft.texts.name['cz'] = 'Changed';
    await component.regenerateLink();
    expect(post).toHaveBeenCalledWith('booking/events/4/link', {});
    expect(component.event?.link_url).toBe('new');
    expect(component.draft.texts.name['cz']).toBe('Changed');
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'booking-event-detail.link_new_done', 'success');
    post.and.returnValue(of({}));
    await component.regenerateLink();
    expect(component.event?.link_url).toBe('new');
    post.and.returnValue(throwError(() => new Error('x')));
    await component.regenerateLink();
    expect(component.event?.link_url).toBe('new');
  });

  /**
   * @description The payload: slots send no step / lengths, persons only with their unit, spans in
   *   minutes, closed exceptions without times, the health warning only with a shown note;
   *   opening hours send the step and the parsed lengths.
   * @input The loaded event; then duration mode, persons, hidden note.
   * @output the fields of the payload.
   */
  it('builds the payload', async () => {
    await create();
    let payload = component.payload();
    expect(payload).toEqual(jasmine.objectContaining({
      slot_step_minutes: null, durations: [], max_persons: null, min_notice_minutes: 120, cancel_notice_minutes: 1440,
      rules: [{ weekday: 1, start_time: '09:00', duration_minutes: 60 }],
      exceptions: [{ date: '2026-12-24', closed: true, note: 'Vánoce', rules: [] }],
    }));
    component.draft.mode = 'duration';
    component.draft.slot_step_minutes = 30;
    component.draft.durations = '120, 60';
    component.draft.capacity_unit = 'persons';
    component.draft.max_persons = 4;
    component.draft.field_note = 'hidden';
    component.draft.note_health_warning = true;
    component.rules = [{ weekday: 2, start_time: '10:00', end_time: '12:00' }, { weekday: 1, start_time: '10:00', end_time: '12:00' }];
    component.exceptions = [{ date: '2026-12-31', closed: false, note: null, rules: [{ start_time: '10:00', end_time: '11:00' }] }];
    payload = component.payload();
    expect(payload).toEqual(jasmine.objectContaining({
      slot_step_minutes: 30, durations: [60, 120], max_persons: 4, note_health_warning: false,
      rules: [{ weekday: 1, start_time: '10:00', end_time: '12:00' }, { weekday: 2, start_time: '10:00', end_time: '12:00' }],
      exceptions: [{ date: '2026-12-31', closed: false, note: null, rules: [{ start_time: '10:00', end_time: '11:00' }] }],
    }));
    component.draft.durations = 'x';
    expect(component.payload()['durations']).toEqual([]);
    component.draft.mode = 'slots';
    component.rules = [{ weekday: 3, start_time: '08:00' }];
    expect(component.payload()['rules']).toEqual([{ weekday: 3, start_time: '08:00', duration_minutes: null }]);
  });

  /**
   * @description The limits per e-mail and per IP are switches with a number: on, the number is
   *   shown and sent (1-100); off, the number is hidden and 0 is sent (a wrong hidden number is no
   *   mistake); a stored limit per IP comes in switched on.
   * @input stored limit per e-mail 2, per IP 4; switch the IP limit off; the e-mail limit off with
   *   a wrong number; the e-mail limit on with 0.
   * @output both switches on, two number fields; payload 2 / 4; IP off → payload 0, its field
   *   hidden, dirty; e-mail off → 0, no error; on with 0 → error_per_limit.
   */
  it('switches the limits per e-mail and per IP', async () => {
    await create('4', stored({ max_active_per_email: 2, max_active_per_ip: 4 }));
    const el = fixture.nativeElement as HTMLElement;
    expect([component.draft.limit_email, component.draft.limit_ip]).toEqual([true, true]);
    expect(el.querySelectorAll('.ed-limit-value').length).toBe(2);
    expect([component.payload()['max_active_per_email'], component.payload()['max_active_per_ip']]).toEqual([2, 4]);

    component.draft.limit_ip = false;
    fixture.detectChanges();
    expect(component.payload()['max_active_per_ip']).toBe(0);
    expect(el.querySelector('[name="max_active_per_ip"]')).toBeNull();
    expect(component.isDirty).toBeTrue();

    Object.assign(component.draft, { limit_email: false, max_active_per_email: 500 });
    expect(component.payload()['max_active_per_email']).toBe(0);
    expect(component.validate()['max_active_per_email']).toBeUndefined();
    Object.assign(component.draft, { limit_email: true, max_active_per_email: 0 });
    expect(component.validate()['max_active_per_email']).toBe('booking-event-detail.error_per_limit');
  });

  /**
   * @description The texts per language: the language bar (more languages, a switched off one
   *   muted) with the number of the texts missing in each language; the fields follow the language;
   *   another language shows the Czech text as its placeholder and marks a missing text; the pause
   *   text counts only while paused; an older answer without texts per language takes the Czech
   *   copies; one language or failing languages give no bar.
   * @input stored texts cz + en name, cz description; render; en; paused; an answer without
   *   `*_i18n`; languages [cz]; failing languages.
   * @output 3 tabs, counts [null, 1, 2], de muted; the name required in cz, not in en; the
   *   placeholder of the description "Hodina klidu." in en; description missing in en; pause counted when paused;
   *   texts {cz: 'Masáž'}; no bar ×2.
   */
  it('edits the texts per language', async () => {
    await create('4', stored({
      name_i18n: { cz: 'Masáž', en: 'Massage' }, description_i18n: { cz: 'Hodina klidu.' },
      pause_message_i18n: { cz: 'Pauza', en: 'Pause' }, pause_message: 'Pauza',
    }));
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.ed-lang-bar')).not.toBeNull();
    expect(component.langItems.map(item => [item.value, item.count, !!item.muted])).toEqual([['cz', null, false], ['en', 1, false], ['de', 2, true]]);
    expect((el.querySelector('[name="name"]') as HTMLInputElement).required).toBeTrue();
    expect(component.placeholderOf('description', 'x')).toBe('x');

    component.switchLang('en');
    fixture.detectChanges();
    await fixture.whenStable();
    expect((el.querySelector('[name="name"]') as HTMLInputElement).required).toBeFalse();
    expect(component.placeholderOf('description')).toBe('Hodina klidu.');
    expect(component.placeholderOf('location', 'ph')).toBe('ph');
    expect(component.isMissing('name')).toBeFalse();
    expect(component.isMissing('description')).toBeTrue();
    expect(component.isMissing('location')).toBeFalse();
    expect(el.querySelector('[name="description"]')?.classList).toContain('ed-input--missing');
    // the pause text counts only while paused
    expect(component.missingIn('de')).toBe(2);
    component.draft.status = 'paused';
    expect(component.missingIn('de')).toBe(3);
    expect(component.t('lang_label')).toBe('booking-event-detail.lang_label');

    (component as any).applyEvent({ ...stored(), name_i18n: undefined });
    expect(component.draft.texts.name).toEqual({ cz: 'Masáž' });
    expect(component.draft.texts.description).toEqual({});
    fixture.destroy(); TestBed.resetTestingModule();

    await create('4', stored(), [languages[0]]);
    expect(fixture.nativeElement.querySelector('.ed-lang-bar')).toBeNull();
    fixture.destroy(); TestBed.resetTestingModule();

    await create('4', stored(), new Error('x'));
    expect(component.languages.map(language => language.code)).toEqual(['cz']);
    expect(fixture.nativeElement.querySelector('.ed-lang-bar')).toBeNull();
    fixture.destroy(); TestBed.resetTestingModule();

    // a language no longer offered falls back to Czech
    await create();
    component.switchLang('pl');
    (component as any).loadLanguages();
    expect(component.lang).toBe('cz');
  });

  /**
   * @description The checks name each wrong field; a good form has none.
   * @input Valid form; then every field wrong in turn.
   * @output {}; the keys of the errors.
   */
  it('checks the form', async () => {
    await create();
    expect(component.validate()).toEqual({});
    component.draft.texts.name = { cz: ' ', en: 'Massage' };
    Object.assign(component.draft, {
      slug: 'Bad Slug', capacity: 0, capacity_unit: 'persons', max_persons: 200, mode: 'duration',
      slot_step_minutes: null, durations: '', notice_value: -1, max_days_ahead: 0, allow_client_cancel: true, cancel_value: null,
      max_active_per_email: 101, limit_ip: true, max_active_per_ip: 0,
    });
    component.exceptions = [{ date: '2026-12-31', closed: false, rules: [], note: '' }];
    expect(Object.keys(component.validate()).sort()).toEqual([
      'cancel', 'capacity', 'days_ahead', 'durations', 'exception_0', 'max_active_per_email', 'max_active_per_ip', 'max_persons', 'name', 'notice', 'slot_step_minutes', 'slug',
    ].map(k => k === 'days_ahead' ? 'max_days_ahead' : k).sort());
    Object.assign(component.draft, { capacity: 2, max_persons: 3, slug: '0123456789abcdef0123456789abcdef', durations: '60, 2000' });
    const errors = component.validate();
    expect(errors['max_persons']).toBe('booking-event-detail.error_max_persons_capacity');
    expect(errors['slug']).toBe('booking-event-detail.error_slug');
    expect(errors['durations']).toBe('booking-event-detail.error_durations');
    component.draft.max_persons = null;
    expect(component.validate()['max_persons']).toBeUndefined();
    component.draft.capacity = 'abc' as any;
    expect(component.validate()['capacity']).toBe('booking-event-detail.error_capacity');
  });

  /**
   * @description Saving: a wrong form is not sent (a warning); a good one is saved as one whole and
   *   the answer becomes the saved state; a taken address is shown at its field; another refusal
   *   goes to the error dialog; nothing while saving.
   * @input name ''; then a change → PUT ok; 422 slug; 500; saving true.
   * @output warning; PUT booking/events/4; not dirty + success + the cached pages of the events and
   *   reservations dropped; errors.slug; reportError; no PUT.
   */
  it('saves the event', async () => {
    await create();
    const put = (ctx.dataHandler as any).putQuietly;
    component.switchLang('en');
    component.draft.texts.name['cz'] = '';
    component.save();
    expect(put).not.toHaveBeenCalled();
    expect(ctx.alert.open).toHaveBeenCalledWith('booking-event-detail.error_title', 'booking-event-detail.error_message', 'warning');
    // the missing name is Czech - its field is shown in Czech
    expect(component.lang).toBe('cz');

    component.draft.texts.name = { cz: ' Nová masáž ', en: 'New massage', de: '' };
    put.and.callFake((_url: string, body: any) => of({ ...stored(), ...body, name: body.name_i18n.cz }));
    component.save();
    expect(put).toHaveBeenCalledWith('booking/events/4', jasmine.objectContaining({ name_i18n: { cz: 'Nová masáž', en: 'New massage' } }));
    expect(component.isDirty).toBeFalse();
    expect(component.event?.name).toBe('Nová masáž');
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'booking-event-detail.saved', 'success');
    // the lists showing the event load fresh rows on their next opening
    expect(ctx.genericTable.invalidateEndpoint.calls.allArgs()).toEqual([['booking/events'], ['booking/reservations']]);

    component.draft.slug = 'jina';
    put.and.returnValue(throwError(() => new HttpErrorResponse({ status: 422, error: { errors: { slug: ['taken'] } } })));
    component.save();
    expect(component.errors).toEqual({ slug: 'booking-event-detail.error_slug_taken' });
    const failure = new HttpErrorResponse({ status: 500 });
    put.and.returnValue(throwError(() => failure));
    component.save();
    expect(ctx.dataHandler.reportError).toHaveBeenCalledWith(failure);
    expect(component.saving).toBeFalse();

    put.calls.reset();
    component.saving = true;
    component.save();
    expect(put).not.toHaveBeenCalled();
  });

  /**
   * @description Discarding asks and returns the saved values; nothing to discard without changes.
   * @input not dirty; a change with confirm false / true.
   * @output no question; the change stays; the saved name back.
   */
  it('discards the changes after a question', async () => {
    await create();
    await component.discard();
    expect(ctx.confirm.open).not.toHaveBeenCalled();
    component.draft.texts.name['cz'] = 'X';
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.discard();
    expect(component.draft.texts.name['cz']).toBe('X');
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    await component.discard();
    expect(component.draft.texts.name['cz']).toBe('Masáž');
  });

  /**
   * @description Deleting asks; "yes" deletes and goes back to the list (without the leave
   *   question - the changes are gone with the event); the upcoming count is shown.
   * @input upcoming_count 2 rendered; remove() with confirm false / true; a failure.
   * @output the warning note; no DELETE; DELETE booking/events/4 + the cached pages of the events
   *   and reservations dropped + navigate; nothing after a failure.
   */
  it('deletes the event after a question', async () => {
    await create('4', stored({ upcoming_count: 2 }));
    expect(fixture.nativeElement.querySelector('.ed-card--danger .ed-note--warn')).not.toBeNull();
    expect(fixture.nativeElement.querySelector('.ed-card--danger .ed-btn--danger').disabled).toBeTrue();
    const del = (ctx.dataHandler as any).delete;
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.remove();
    expect(del).not.toHaveBeenCalled();
    expect(ctx.genericTable.invalidateEndpoint).not.toHaveBeenCalled();
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    component.draft.texts.name['cz'] = 'Changed';
    await component.remove();
    expect(del).toHaveBeenCalledWith('booking/events/4');
    expect(component.isDirty).toBeFalse();
    expect(navigate).toHaveBeenCalledWith(['/admin/booking/events']);
    // the deleted event does not come back from the cached pages of the lists
    expect(ctx.genericTable.invalidateEndpoint.calls.allArgs()).toEqual([['booking/events'], ['booking/reservations']]);
    navigate.calls.reset();
    del.and.returnValue(throwError(() => new Error('409')));
    await component.remove();
    expect(navigate).not.toHaveBeenCalled();
  });

  /**
   * @description Leaving: back to the list; without changes at once, with changes the question;
   *   the browser asks on closing the tab only with changes; nothing to delete or discard
   *   without a loaded event.
   * @input goBack(); confirmLeave clean / dirty; beforeunload clean / dirty.
   * @output navigate; true; the promise of the question; preventDefault once.
   */
  it('asks before leaving with unsaved changes', async () => {
    await create();
    component.goBack();
    expect(navigate).toHaveBeenCalledWith(['/admin/booking/events']);
    expect(component.confirmLeave()).toBeTrue();
    const event = { preventDefault: jasmine.createSpy('preventDefault') } as unknown as BeforeUnloadEvent;
    component.onBeforeUnload(event);
    component.draft.texts.location['cz'] = 'Praha';
    expect(await component.confirmLeave()).toBeTrue();
    expect(ctx.confirm.open).toHaveBeenCalledWith('booking-event-detail.leave_title', 'booking-event-detail.leave_message', jasmine.any(Object));
    component.onBeforeUnload(event);
    expect(event.preventDefault).toHaveBeenCalledTimes(1);

    component.event = null;
    ctx.confirm.open.calls.reset();
    await component.remove();
    await component.discard();
    component.save();
    expect(ctx.confirm.open).not.toHaveBeenCalled();
  });

  /**
   * @description The page in the duration mode with persons, a paused state, a hidden note, an
   *   exception with own times and errors at the fields renders its parts.
   * @input Such an event; errors set; render.
   * @output the lengths field, the pause message, the max persons, the error texts, no public URL.
   */
  it('renders the parts of the duration mode', async () => {
    await create('4', stored({
      mode: 'duration', status: 'paused', capacity_unit: 'persons', max_persons: 3, slot_step_minutes: 30, durations: [60],
      visibility: 'link', public_url: null, field_note: 'hidden', rules: [{ weekday: 1, start_time: '10:00', end_time: '12:00' }],
      exceptions: [{ date: '2000-01-01', closed: false, rules: [{ start_time: '10:00', end_time: '11:00' }], note: null }],
    }));
    component.showPastExceptions = true;
    component.errors = { name: 'e1', slug: 'e2', durations: 'e3', slot_step_minutes: 'e4', capacity: 'e5', max_persons: 'e6', notice: 'e7', max_days_ahead: 'e8', max_active_per_email: 'e9', cancel: 'e10', exception_0: 'e11', generator: 'e12', new_exception: 'e13', max_active_per_ip: 'e14' };
    component.draft.limit_ip = true;
    component.draft.slug = 'changed';
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('[name="durations"]')).not.toBeNull();
    expect(el.querySelector('[name="pause_message"]')).not.toBeNull();
    expect(el.querySelector('[name="max_persons"]')).not.toBeNull();
    expect(el.querySelector('[name="note_health_warning"]')).toBeNull();
    expect(el.querySelectorAll('.ed-error').length).toBe(14);
    expect(el.querySelector('.ed-exception--past')).not.toBeNull();
    expect(el.textContent).toContain('booking-event-detail.links_after_save');
  });
});
