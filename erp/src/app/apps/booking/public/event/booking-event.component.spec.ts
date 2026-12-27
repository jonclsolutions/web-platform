/**
 * @file booking-event.component.spec.ts
 * @path src/app/apps/booking/public/event/booking-event.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of BookingEventComponent (the page of a reservation event): the event in
 *   the language of the page (and again after a switch, the choice kept), the secret link, the
 *   pause, the missing event; the choice of the time - length, persons, the month calendar (moving,
 *   states of the days, the first free day chosen, moving on by itself), the free and full times;
 *   the form (fields the event asks for, the texts under wrong fields, the privacy policy dialog),
 *   the submission with the captcha fields and every refusal of the API, the summary of a finished
 *   reservation and another reservation.
 * @dependencies createPublicPageContext (PublicDataService / LocalizationService / Turnstile stubs);
 *   an ActivatedRoute stub with the parameters of the address; the captcha token spied.
 */

import { TestBed, ComponentFixture } from '@angular/core/testing';
import { BookingPublicService } from '../booking-public.service';
import { BOOKING_EMBED_PATHS, BOOKING_FROM_LIST_STATE, BOOKING_PATHS } from '../booking-paths';
import { ActivatedRoute, ParamMap, Router, TitleStrategy, convertToParamMap } from '@angular/router';
import { PageTitleStrategy } from '../../../../shared/services/page-title.strategy.service';
import { BehaviorSubject, NEVER, Observable, Subject, of, throwError } from 'rxjs';
import { BookingEventComponent } from './booking-event.component';
import { PublicPageContext, createPublicPageContext, textOf } from '../../../../../testing/public-test-helpers';
import { PUBLIC_AREA_DATA } from '../../../../public/public-area';
import { BOOKING_PUBLIC_AREA } from '../booking-public.routes';
import { PublicBookingEvent, PublicBookingSlot } from '../booking-public.models';

describe('BookingEventComponent', () => {
  const TEXTS = {
    list: { loading: 'Načítám', retry: 'Znovu' },
    event: {
      back: 'Všechny rezervace', not_found_heading: 'Nenalezeno', not_found_text: 'Neexistuje', paused_heading: 'Pozastaveno',
      paused_event_default: 'Událost stojí', paused_all_default: 'Vše stojí', step_time: 'Termín', step_details: 'Údaje',
      duration_label: 'Délka', persons_label: 'Osob', prev_month: 'Zpět', next_month: 'Dál', calendar_label: 'Kalendář',
      day_free: 'volno', day_none: 'plno', times_heading: 'Časy – {day}', pick_day: 'Vyberte den', no_times_day: 'Nic',
      no_times_month: 'Měsíc plný', full: 'obsazeno', places_left: 'zbývá {count}', loading_times: 'Načítám časy',
      zone_note: 'Pásmo {zone}', selected: 'Vybráno', change: 'Změnit', hours: 'h', minutes: 'min',
    },
    form: {
      name: 'Jméno', email: 'E-mail', phone: 'Telefon', note: 'Poznámka', optional: 'nepovinné', health_warning: 'Bez zdraví',
      privacy_ack: 'Beru na vědomí', privacy_link: 'zásady', submit: 'Rezervovat', submitting: 'Odesílám', required: 'Povinné',
      invalid_email: 'Špatný e-mail', invalid_phone: 'Špatný telefon', invalid_value: 'Špatně', privacy_required: 'Souhlas chybí',
    },
    success: { heading: 'Hotovo', text: 'Poslali jsme na {email}', cancel_until: 'Zrušit do {deadline}', no_cancel: 'Nejde zrušit', another: 'Další' },
    summary: { event_label: 'Rezervace', when_label: 'Termín', location_label: 'Místo', persons_label: 'Osob' },
    errors: {
      generic: 'Chyba', slot_taken: 'Obsazeno mezitím', email_limit: 'Limit e-mailu', captcha: 'Captcha', check_fields: 'Pole',
      ip_limit: 'Limit IP', captcha_load: 'Captcha nejde',
    },
    cancel: { back: 'Na rezervace' },
  };

  /** @description An event in the mode duration with capacity in persons. */
  const EVENT: PublicBookingEvent = {
    ref: 'kurz', name: 'Kurz', description: 'Popis', location: 'Praha', accepting: true, mode: 'duration', capacity_unit: 'persons',
    max_persons: 3, durations: [60, 90], fields: { phone: 'required', note: 'optional' }, note_health_warning: true,
    allow_client_cancel: true, public_ref: null, first_day: '2026-12-04', last_day: '2027-01-20', max_range_days: 31, zone: 'Europe/Prague',
    paused: null, pause_message: null,
  };

  /** @description A time 09:00 of a day (UTC +1 in December). */
  const slot = (date: string, hour: number, free: boolean, available = free ? 2 : 0): PublicBookingSlot => ({
    start: `${String(hour).padStart(2, '0')}:00`, end: `${String(hour + 1).padStart(2, '0')}:00`,
    starts_at: `${date}T${String(hour - 1).padStart(2, '0')}:00:00Z`, ends_at: `${date}T${String(hour).padStart(2, '0')}:00:00Z`,
    available, free,
  });

  /** @description Default times: 7 Dec free 09:00 + full 10:00, 8 Dec only full, 5 Jan free. */
  const DAYS: Record<string, PublicBookingSlot[]> = {
    '2026-12-07': [slot('2026-12-07', 9, true), slot('2026-12-07', 10, false)],
    '2026-12-08': [slot('2026-12-08', 9, false)],
    '2027-01-05': [slot('2027-01-05', 9, true)],
  };

  let ctx: PublicPageContext;
  let params$: BehaviorSubject<ParamMap>;
  let fixture: ComponentFixture<BookingEventComponent>;
  let component: BookingEventComponent;
  let event: PublicBookingEvent | (() => Observable<PublicBookingEvent>);
  let days: Record<string, PublicBookingSlot[]>;
  let availability: (params: any) => Observable<any> | null;

  /** @description Renders again after a change made by the test (OnPush). */
  const redraw = () => {
    (component as any).cdr.markForCheck();
    fixture.detectChanges();
  };
  const el = () => fixture.nativeElement as HTMLElement;
  const calls = (part: string) => ctx.publicData.get.calls.allArgs().filter(args => String(args[0]).endsWith(part));

  beforeEach(() => {
    ctx = createPublicPageContext({ translations: TEXTS });
    params$ = new BehaviorSubject(convertToParamMap({ slug: 'kurz' }));
    const route = {
      snapshot: { data: { [PUBLIC_AREA_DATA]: BOOKING_PUBLIC_AREA }, parent: null, paramMap: convertToParamMap({}), queryParamMap: convertToParamMap({}) },
      paramMap: params$,
    };
    TestBed.configureTestingModule({ imports: [BookingEventComponent], providers: [...ctx.providers, { provide: ActivatedRoute, useValue: route }] });
    event = EVENT;
    days = DAYS;
    availability = () => null;
    ctx.publicData.get.and.callFake(((endpoint: string, params: any) => {
      if (endpoint.endsWith('/availability')) {
        const own = availability(params);
        if (own) return own;
        const list = Object.keys(days).filter(date => date >= params.from && date <= params.to).sort().map(date => ({ date, slots: days[date] }));
        return of({ accepting: true, days: list });
      }
      return typeof event === 'function' ? event() : of(event);
    }) as any);
  });

  /** @description Creates the page. */
  const create = () => {
    fixture = TestBed.createComponent(BookingEventComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  };

  /** @description Chooses the free 09:00 of 7 December. */
  const chooseSlot = () => {
    el().querySelector<HTMLButtonElement>('.be-slot:not([disabled])')!.click();
    fixture.detectChanges();
  };

  /** @description Fills the form validly. */
  const fill = () => {
    // (an e-mail input never holds spaces around the address - the browser strips them)
    component.form.setValue({ name: ' Jana ', email: 'jana@example.com', phone: '+420 777 123 456', note: ' Ahoj ', privacy: true });
    // the ticked privacy policy enables the button to book
    redraw();
  };

  /** @description Gives the captcha of the form a token. */
  const captchaToken = () => {
    spyOn(component.captcha!, 'nextToken').and.returnValue(of('tok'));
    spyOn(component.captcha!, 'reset');
  };

  /**
   * @description The page of a public event: heading, back link, length and persons, the month of
   *   the first day with the first free day chosen, its free and full times, the zone note; the
   *   API asked in the language of the page with the length and the persons.
   * @input Slug 'kurz'; times of DAYS.
   * @output h1 'Kurz', place chip, back link, 2 selects and no length chip, 'prosinec 2026', 7 Dec
   *   chosen, step 1 numbered, '09:00–10:00' + 'zbývá 2', '10:00–11:00' disabled, marked full
   *   (.be-slot--full) with 'obsazeno'; availability from 2026-12-04 to 2026-12-31,
   *   duration 60, persons 1.
   */
  it('shows the event and the free times of the first free day', () => {
    create();

    expect(ctx.publicData.get.calls.first().args.slice(0, 2)).toEqual(['booking/public/events/kurz', { lang: 'cz' }]);
    expect(textOf(el(), 'h1')).toBe('Kurz');
    expect(textOf(el(), '.be-location')).toContain('Praha');
    expect(el().querySelector('.bk-back')).not.toBeNull();
    expect(el().querySelectorAll('.be-options select').length).toBe(2);
    expect(el().querySelector('.be-fixed')).toBeNull();
    expect(textOf(el(), '.be-step-num')).toBe('1');
    expect(textOf(el(), '.be-month-title')).toBe('prosinec 2026');
    expect(calls('/availability')[0][1]).toEqual({ from: '2026-12-04', to: '2026-12-31', persons: '1', duration: '60' });
    expect(component.selectedDay).toBe('2026-12-07');
    expect(textOf(el(), '.be-times-heading')).toBe('Časy – pondělí 7. prosince');
    const buttons = el().querySelectorAll<HTMLButtonElement>('.be-slot');
    expect(buttons.length).toBe(2);
    expect(textOf(buttons[0], '.be-slot-time')).toBe('09:00–10:00');
    expect(textOf(buttons[0], '.be-slot-note')).toBe('zbývá 2');
    expect(buttons[0].classList).not.toContain('be-slot--full');
    expect(buttons[1].disabled).toBeTrue();
    expect(buttons[1].classList).toContain('be-slot--full');
    expect(textOf(buttons[1], '.be-slot-note')).toBe('obsazeno');
    expect(el().querySelector('.be-day--selected')!.textContent!.trim()).toBe('7');
    const own = Intl.DateTimeFormat().resolvedOptions().timeZone;
    expect(component.zoneNote).toBe(own === 'Europe/Prague' ? '' : 'Pásmo Europe/Prague');
    component.event = { ...EVENT, zone: own };
    expect(component.zoneNote).toBe('');
    const other = own === 'Asia/Tokyo' ? 'Europe/Prague' : 'Asia/Tokyo';
    component.event = { ...EVENT, zone: other };
    expect(component.zoneNote).toBe(`Pásmo ${other}`);
  });

  /**
   * @description The days of the calendar: outside the bookable days, without a free time, with
   *   one, being loaded; their accessible names; only a free day can be chosen (another day drops
   *   the chosen time).
   * @input 1 Dec (before first_day), 8 Dec (full), 7 Dec (free); times forgotten and held back while loading.
   * @output out / none / free / loading; labels with 'plno' / 'volno'; selectDay of 8 Dec ignored.
   */
  it('tells the states of the days', () => {
    create();
    expect(component.dayState('2026-12-01')).toBe('out');
    expect(component.dayState('2026-12-08')).toBe('none');
    expect(component.dayState('2026-12-07')).toBe('free');
    expect(component.dayLabel('2026-12-07')).toBe('pondělí 7. prosince – volno');
    expect(component.dayLabel('2026-12-08')).toBe('úterý 8. prosince – plno');
    expect(component.dayLabel('2026-12-01')).toBe('úterý 1. prosince');
    component.selectDay('2026-12-08');
    expect(component.selectedDay).toBe('2026-12-07');

    days = { ...DAYS, '2026-12-09': [slot('2026-12-09', 9, true)] };
    component.setPersons('2');
    redraw();
    component.selectSlot(component.slotsOfDay[0]);
    component.selectDay('2026-12-09');
    expect(component.selectedDay).toBe('2026-12-09');
    expect(component.selectedSlot).toBeNull();
    component.selectDay('2026-12-09');
    expect(component.selectedDay).toBe('2026-12-09');

    // times not remembered (e.g. after a sent reservation) are loaded with the spinner
    TestBed.inject(BookingPublicService).forgetAvailability('kurz');
    const pending = new Subject<any>();
    availability = () => pending;
    component.retryTimes();
    expect(component.dayState('2026-12-07')).toBe('loading');
    expect(component.slotsOfDay).toEqual([]);
    expect(component.dayLabel('2026-12-07')).toBe('pondělí 7. prosince');
    redraw();
    expect(el().querySelector('.be-times .bk-spinner')).not.toBeNull();
  });

  /**
   * @description Moving the calendar: not before the month of the first day nor after the month
   *   of the last one; the times of the new month are loaded and its first free day chosen.
   * @input moveMonth(-1) in December; moveMonth(1); moveMonth(1) in January; the buttons.
   * @output still December; January with 5 Jan chosen (from 2027-01-01 to 2027-01-20); still
   *   January; back in December.
   */
  it('moves the calendar within the bookable months', () => {
    create();
    expect(component.canPrev).toBeFalse();
    component.moveMonth(-1);
    expect(component.month).toBe('2026-12');

    el().querySelectorAll<HTMLButtonElement>('.be-nav')[1].click();
    fixture.detectChanges();
    expect(component.month).toBe('2027-01');
    expect(calls('/availability').pop()![1]).toEqual(jasmine.objectContaining({ from: '2027-01-01', to: '2027-01-20' }));
    expect(component.selectedDay).toBe('2027-01-05');
    expect(component.canNext).toBeFalse();
    component.moveMonth(1);
    expect(component.month).toBe('2027-01');

    el().querySelectorAll<HTMLButtonElement>('.be-nav')[0].click();
    fixture.detectChanges();
    expect(component.month).toBe('2026-12');
  });

  /**
   * @description A month without a free time moves on by itself (before the visitor moved the
   *   calendar); a calendar without any free time says so; the visitor's own move stops it.
   * @input Only 5 Jan free; then nothing free at all.
   * @output January with 5 Jan; 'Měsíc plný' with no day chosen in the last month.
   */
  it('moves on to the first month with a free time', () => {
    days = { '2027-01-05': [slot('2027-01-05', 9, true)] };
    create();
    expect(component.month).toBe('2027-01');
    expect(component.selectedDay).toBe('2027-01-05');

    days = {};
    component.moveMonth(-1);
    redraw();
    expect(component.month).toBe('2026-12');
    expect(component.monthEmpty).toBeTrue();
    expect(component.selectedDay).toBeNull();
    expect(textOf(el(), '.be-times')).toContain('Měsíc plný');
  });

  /**
   * @description A new length / number of persons loads the times again and drops the chosen
   *   time; the chosen day stays while it is still free, otherwise the first free day; empty
   *   values fall back.
   * @input setDuration('90'); 7 Dec full for 2 persons + 9 Dec free → setPersons('2');
   *   setDuration(''); setPersons('x').
   * @output duration 90 asked; 7 Dec kept; then 9 Dec chosen; duration null; persons 1.
   */
  it('loads the times again for another length or number of persons', () => {
    create();
    chooseSlot();
    component.setDuration('90');
    expect(component.selectedSlot).toBeNull();
    expect(calls('/availability').pop()![1].duration).toBe('90');
    expect(component.selectedDay).toBe('2026-12-07');

    days = { ...DAYS, '2026-12-07': [slot('2026-12-07', 9, false, 1)], '2026-12-09': [slot('2026-12-09', 9, true)] };
    component.setPersons('2');
    expect(calls('/availability').pop()![1].persons).toBe('2');
    expect(component.selectedDay).toBe('2026-12-09');

    component.setDuration('');
    expect(component.duration).toBeNull();
    expect(calls('/availability').pop()![1].duration).toBeUndefined();
    component.setPersons('x');
    expect(component.persons).toBe(1);
  });

  /**
   * @description Times that could not be loaded: the error with "try again".
   * @input availability fails once; a chunk without a body.
   * @output timesFailed, .be-retry; after retry the times again; a null chunk counts as no days.
   */
  it('offers another try when the times could not be loaded', () => {
    availability = () => throwError(() => ({ status: 500 }));
    create();
    expect(component.timesFailed).toBeTrue();
    expect(component.monthEmpty).toBeFalse();
    expect(el().querySelector('.be-retry')).not.toBeNull();

    availability = () => null;
    el().querySelector<HTMLButtonElement>('.be-retry')!.click();
    fixture.detectChanges();
    expect(component.timesFailed).toBeFalse();
    expect(component.selectedDay).toBe('2026-12-07');

    availability = () => of(null);
    component.retryTimes();
    expect(component.days.size).toBe(0);
  });

  /**
   * @description Choosing a time opens the form with the chosen time; a full one cannot be chosen;
   *   "Změnit" goes back to the calendar.
   * @input selectSlot(full); click the free time; click "Změnit".
   * @output no slot; .be-chosen-when 'pondělí 7. prosince 2026, 09:00–10:00' + form; the picker again.
   */
  it('opens the form for a chosen time', () => {
    create();
    component.selectSlot(DAYS['2026-12-07'][1]);
    expect(component.selectedSlot).toBeNull();
    chooseSlot();
    expect(textOf(el(), '.be-chosen-when')).toBe('pondělí 7. prosince 2026, 09:00–10:00');
    expect(el().querySelector('form.be-form')).not.toBeNull();
    expect(el().querySelector('input[name="phone"]')).not.toBeNull();
    expect(textOf(el(), '.be-health')).toBe('Bez zdraví');
    expect(el().querySelector('app-captcha')).not.toBeNull();

    el().querySelector<HTMLButtonElement>('.be-change')!.click();
    fixture.detectChanges();
    expect(el().querySelector('form.be-form')).toBeNull();
    expect(el().querySelector('.be-calendar')).not.toBeNull();
  });

  /**
   * @description The button to book works only after the privacy policy is acknowledged; a wrong
   *   form is not sent: every field touched with its text (required, e-mail, phone, privacy
   *   policy, too long note).
   * @input Empty form; tick / untick the privacy box; submit() of the empty form; then e-mail
   *   'x', phone 'abc', note of 2001 characters.
   * @output Button disabled, enabled when ticked, disabled again; no POST; 'Povinné' ×3 +
   *   'Souhlas chybí'; 'Špatný e-mail', 'Špatný telefon', 'Špatně'.
   */
  it('marks the wrong fields instead of sending', () => {
    create();
    chooseSlot();
    const button = () => el().querySelector<HTMLButtonElement>('.be-submit')!;
    const box = el().querySelector<HTMLInputElement>('input[name="privacy"]')!;
    expect(button().disabled).toBeTrue();
    box.click();
    fixture.detectChanges();
    expect(component.canSubmit).toBeTrue();
    expect(button().disabled).toBeFalse();
    box.click();
    fixture.detectChanges();
    expect(button().disabled).toBeTrue();

    component.submit();
    fixture.detectChanges();
    expect(ctx.publicData.post).not.toHaveBeenCalled();
    expect(Array.from(el().querySelectorAll('.bk-error')).map(e => e.textContent!.trim())).toEqual(['Povinné', 'Povinné', 'Povinné', 'Souhlas chybí']);
    expect(component.fieldError('note')).toBe('');

    component.form.patchValue({ email: 'x', phone: 'abc', note: 'a'.repeat(2001) });
    component.form.controls.note.markAsTouched();
    expect(component.fieldError('email')).toBe('Špatný e-mail');
    expect(component.fieldError('phone')).toBe('Špatný telefon');
    expect(component.fieldError('note')).toBe('Špatně');
    component.form.patchValue({ phone: '1'.repeat(30) });
    expect(component.fieldError('phone')).toBe('Špatně');
  });

  /**
   * @description A valid form is sent with the time, the length, the persons, the trimmed fields
   *   and the captcha fields; the summary of the reservation follows; "Další" starts again with
   *   the name and the e-mail kept.
   * @input Filled form, 2 persons; answer with cancel_until.
   * @output POST body {starts_at, name 'Jana', email, privacy_ack, duration 60, persons 2, phone,
   *   note 'Ahoj', captcha_token 'tok', jsw_hp ''}; 'Poslali jsme na jana@example.com',
   *   'Zrušit do 6. prosince 2026 …', no tick and no calendar sentence; after "Další" the calendar, note and privacy cleared.
   */
  it('sends the reservation and shows its summary', () => {
    create();
    component.setPersons(2);
    fixture.detectChanges();
    chooseSlot();
    fill();
    captchaToken();
    ctx.publicData.post.and.returnValue(of({
      event: 'Kurz', location: 'Praha', starts_at: '2026-12-07T08:00:00Z', ends_at: '2026-12-07T09:00:00Z', persons: 2,
      cancel_until: '2026-12-06T08:00:00Z',
    }));
    el().querySelector<HTMLButtonElement>('.be-submit')!.click();
    fixture.detectChanges();

    const [endpoint, body] = ctx.publicData.post.calls.mostRecent().args;
    expect(endpoint).toBe('booking/public/events/kurz/reservations');
    expect(body).toEqual({
      starts_at: '2026-12-07T08:00:00Z', name: 'Jana', email: 'jana@example.com', privacy_ack: true, duration: 60, persons: 2,
      phone: '+420 777 123 456', note: 'Ahoj', captcha_token: 'tok', jsw_hp: '', lang: 'cz',
    });
    expect(textOf(el(), '.be-done')).toContain('Poslali jsme na jana@example.com');
    expect(textOf(el(), '.be-done')).toContain('pondělí 7. prosince 2026, 09:00–10:00');
    expect(textOf(el(), '.be-done')).toContain('Zrušit do 6. prosince 2026');
    expect(el().querySelector('.be-done-icon')).toBeNull();
    expect(el().querySelectorAll('.be-done > p').length).toBe(2);
    expect(component.submitting).toBeFalse();

    el().querySelector<HTMLButtonElement>('.be-done button')!.click();
    fixture.detectChanges();
    expect(component.done).toBeNull();
    expect(component.form.getRawValue()).toEqual(jasmine.objectContaining({ name: ' Jana ', note: '', privacy: false }));
    expect(el().querySelector('.be-calendar')).not.toBeNull();
  });

  /**
   * @description An answer without a body (the honeypot) still ends with the summary of the
   *   choice; a hidden phone and an empty note are not sent; without a reference nothing is sent.
   * @input Event in the mode slots, capacity in reservations, phone hidden; answer null.
   * @output Optional note marked '(nepovinné)'; body without duration / persons / phone / note; summary 'Kurz', 'Nejde zrušit', no persons row.
   */
  it('finishes after an answer without a body', () => {
    event = { ...EVENT, mode: 'slots', capacity_unit: 'reservations', max_persons: 1, durations: [], fields: { phone: 'hidden', note: 'optional' } };
    create();
    expect(el().querySelector('.be-options')).toBeNull();
    expect(component.placesLeft(DAYS['2026-12-07'][0])).toBe('');
    chooseSlot();
    expect(el().querySelector('input[name="phone"]')).toBeNull();
    expect(textOf(el(), '.bk-optional')).toBe('(nepovinné)');
    component.form.setValue({ name: 'Jana', email: 'jana@example.com', phone: '777', note: ' ', privacy: true });
    captchaToken();
    ctx.publicData.post.and.returnValue(of(null));
    component.submit();
    fixture.detectChanges();

    expect(Object.keys(ctx.publicData.post.calls.mostRecent().args[1]).sort())
      .toEqual(['captcha_token', 'email', 'jsw_hp', 'lang', 'name', 'privacy_ack', 'starts_at']);
    expect(textOf(el(), '.be-done')).toContain('Kurz');
    expect(textOf(el(), '.be-done')).toContain('Nejde zrušit');
    expect(component.done!.location).toBe('Praha');
    expect(el().querySelectorAll('.be-done .bk-summary > div').length).toBe(3);
  });

  /**
   * @description Refusals: a taken time back to the calendar (loaded again) with the notice; the
   *   limit of the e-mail says it at the e-mail (never "invalid e-mail" - audit A1) and a change of
   *   the e-mail clears it; refused fields are marked; unknown refused fields and other errors say
   *   "Chyba"; a captcha refusal is not repeated when the protection did not load (its own notice -
   *   audit A7, the button off); every refusal renews the captcha.
   * @input SLOT_TAKEN; EMAIL_LIMIT; another e-mail; 422 {errors.name}; 422 {errors.starts_at only,
   *   no code}; IP_LIMIT; a captcha refusal with the protection loaded, then not loaded.
   * @output noticeKey slot_taken + no slot + times loaded; 'Limit e-mailu' at the e-mail + 'Pole';
   *   no error after the change; name 'Špatně' + 'Pole'; 'Chyba'; 'Limit IP'; 'Captcha', then no
   *   message and canSubmit false; every captcha renewed (1 + 5).
   */
  it('tells why a reservation was refused', () => {
    create();
    chooseSlot();
    fill();
    captchaToken();
    const first = component.captcha!;
    const refuse = (err: any) => {
      ctx.publicData.post.and.returnValue(throwError(() => err));
      component.submit();
      fixture.detectChanges();
    };

    const before = calls('/availability').length;
    refuse({ status: 409, error: { error_code: 'SLOT_TAKEN' } });
    expect(component.noticeKey).toBe('slot_taken');
    expect(component.selectedSlot).toBeNull();
    expect(calls('/availability').length).toBe(before + 1);
    expect(textOf(el(), '.be-notice')).toBe('Obsazeno mezitím');

    // the form (and its captcha) was closed with the time - a new one opens with the next time
    expect(component.captcha).toBeUndefined();
    chooseSlot();
    expect(component.noticeKey).toBeNull();
    captchaToken();
    refuse({ status: 422, error: { error_code: 'EMAIL_LIMIT', errors: { email: ['x'] } } });
    expect(component.form.controls.email.errors).toEqual({ limit: true });
    expect(component.fieldError('email')).toBe('Limit e-mailu');
    expect(textOf(el(), '.be-error')).toBe('Pole');
    component.form.controls.email.setValue('jiny@example.com');
    expect(component.fieldError('email')).toBe('');

    fill();
    refuse({ status: 422, error: { errors: { name: ['x'] } } });
    expect(component.fieldError('name')).toBe('Špatně');
    expect(component.errorKey).toBe('check_fields');

    fill();
    refuse({ status: 422, error: { errors: { duration: ['x'] } } });
    expect(component.errorKey).toBe('generic');

    refuse({ status: 422, error: { error_code: 'IP_LIMIT' } });
    expect(textOf(el(), '.be-error')).toBe('Limit IP');

    refuse({ status: 422, error: { captcha_required: true } });
    expect(component.errorKey).toBe('captcha');
    expect(textOf(el(), '.be-error')).toBe('Captcha');
    component.captcha!.loadFailed.set(true);
    fixture.detectChanges();
    expect(component.shownError).toBeNull();
    expect(el().querySelector('.be-error')).toBeNull();
    expect(component.canSubmit).toBeFalse();
    expect(first.reset).toHaveBeenCalledTimes(1);
    expect(component.captcha!.reset).toHaveBeenCalledTimes(5);
  });

  /**
   * @description A pause meanwhile shows the pause (the event loaded again); a deleted event the
   *   missing page.
   * @input PAUSED (event now paused 'all' without own text); then 404 of the submission.
   * @output 'Vše stojí' in the pause card; then 'Nenalezeno'.
   */
  it('shows the pause or the missing event after a refusal', () => {
    create();
    chooseSlot();
    fill();
    captchaToken();
    event = { ...EVENT, accepting: false, paused: 'all' };
    ctx.publicData.post.and.returnValue(throwError(() => ({ status: 409, error: { error_code: 'PAUSED' } })));
    component.submit();
    fixture.detectChanges();
    expect(textOf(el(), '.be-paused')).toContain('Vše stojí');

    event = EVENT;
    params$.next(convertToParamMap({ slug: 'jiny' }));
    fixture.detectChanges();
    chooseSlot();
    fill();
    captchaToken();
    ctx.publicData.post.and.returnValue(throwError(() => ({ status: 404 })));
    component.submit();
    fixture.detectChanges();
    expect(component.state).toBe('not_found');
    expect(textOf(el(), 'h1')).toBe('Nenalezeno');
  });

  /**
   * @description The pause: the own text of the administration, the default of the page for the
   *   pause of the event.
   * @input accepting false, paused 'event' with ' Zavřeno '; without own text.
   * @output 'Zavřeno'; 'Událost stojí'.
   */
  it('shows the text of the pause', () => {
    event = { ...EVENT, accepting: false, paused: 'event', pause_message: ' Zavřeno ' };
    create();
    expect(textOf(el(), '.be-paused .bk-alert')).toBe('Zavřeno');
    expect(el().querySelector('.be-calendar')).toBeNull();
    component.event = { ...EVENT, accepting: false, paused: 'event' };
    expect(component.pauseText).toBe('Událost stojí');
  });

  /**
   * @description The name of the event in front of the title of the browser tab (the title
   *   strategy of the public pages): the event of the slug, of the secret link, none for a missing
   *   event.
   * @input Slug kurz; the secret link of 'c'×32; a slug answering 404.
   * @output setSubject('Kurz', '/booking/kurz'); setSubject('Kurz', '/booking/link/ccc…');
   *   setSubject(null, '/booking/jiny').
   */
  it('puts the name of the event into the title of the tab', () => {
    const strategy = Object.create(PageTitleStrategy.prototype) as PageTitleStrategy;
    const setSubject = spyOn(strategy, 'setSubject');
    TestBed.overrideProvider(TitleStrategy, { useValue: strategy });
    create();
    expect(setSubject).toHaveBeenCalledWith('Kurz', '/booking/kurz');

    const token = 'c'.repeat(32);
    params$.next(convertToParamMap({ token }));
    fixture.detectChanges();
    expect(setSubject).toHaveBeenCalledWith('Kurz', `/booking/link/${token}`);

    event = () => throwError(() => ({ status: 404 }));
    params$.next(convertToParamMap({ slug: 'jiny' }));
    fixture.detectChanges();
    expect(setSubject).toHaveBeenCalledWith(null, '/booking/jiny');
  });

  /**
   * @description A secret token in the address of a public event (/booking/<token> - a slug never
   *   looks like one) goes to the address of the secret link (noindex) instead of loading.
   * @input slug = 32 hex.
   * @output navigate(['/booking/link', token], {replaceUrl}); no request; still loading.
   */
  it('moves a secret token in the address of a public event to the secret link', () => {
    const navigate = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
    const token = 'b'.repeat(32);
    params$.next(convertToParamMap({ slug: token }));
    create();
    expect(navigate).toHaveBeenCalledWith(['/booking/link', token], { replaceUrl: true });
    expect(ctx.publicData.get).not.toHaveBeenCalled();
    expect(component.state).toBe('loading');
  });

  /**
   * @description The secret link: the token asked, no link back to the list; another language
   *   loads the texts again and keeps the choice; an error then keeps the page; a 404 then shows
   *   the missing event.
   * @input token 'ab…'; language en; language de with 500; language cz with 404.
   * @output GET events/<token>; no .bk-back; lang en asked, day kept; event kept; 'Nenalezeno'.
   */
  it('works through the secret link and in another language', () => {
    const token = 'a'.repeat(32);
    params$.next(convertToParamMap({ token }));
    create();
    expect(ctx.publicData.get.calls.first().args[0]).toBe(`booking/public/events/${token}`);
    expect(component.viaLink).toBeTrue();
    expect(el().querySelector('.bk-back')).toBeNull();
    component.selectDay('2026-12-07');

    event = { ...EVENT, name: 'Course' };
    ctx.localization.setLanguage('en');
    fixture.detectChanges();
    expect(ctx.publicData.get.calls.allArgs().some(args => args[0] === `booking/public/events/${token}` && args[1].lang === 'en')).toBeTrue();
    expect(textOf(el(), 'h1')).toBe('Course');
    expect(component.selectedDay).toBe('2026-12-07');

    event = () => throwError(() => ({ status: 500 }));
    ctx.localization.setLanguage('de');
    fixture.detectChanges();
    expect(component.state).toBe('ready');
    expect(textOf(el(), 'h1')).toBe('Course');

    event = () => throwError(() => ({ status: 404 }));
    ctx.localization.setLanguage('cz');
    fixture.detectChanges();
    expect(component.state).toBe('not_found');
  });

  /**
   * @description A missing event, an error of the API (loaded again after a switch of the
   *   language), an address without a reference.
   * @input 404; 500 then OK after language en; no parameters.
   * @output 'Nenalezeno' with the link to the list; 'Chyba'; the event; GET events/ with ''.
   */
  it('shows a missing event and an error', () => {
    event = () => throwError(() => ({ status: 404 }));
    create();
    expect(textOf(el(), '.bk-missing h1')).toBe('Nenalezeno');
    expect(textOf(el(), '.bk-missing a')).toBe('Na rezervace');

    event = () => throwError(() => ({ status: 500 }));
    params$.next(convertToParamMap({ slug: 'jiny' }));
    fixture.detectChanges();
    expect(component.state).toBe('error');
    expect(textOf(el(), '.bk-alert')).toBe('Chyba');

    event = EVENT;
    ctx.localization.setLanguage('en');
    fixture.detectChanges();
    expect(component.state).toBe('ready');

    params$.next(convertToParamMap({}));
    fixture.detectChanges();
    expect(component.ref).toBe('');
    expect(ctx.publicData.get.calls.allArgs().some(args => args[0] === 'booking/public/events/')).toBeTrue();
  });

  /**
   * @description One length only is shown as a chip in the heading (its label for the screen
   *   readers only, no colon without the label); an event in the mode duration without lengths
   *   asks without one and shows no chip.
   * @input durations [45]; srLabel of '' / undefined; durations [].
   * @output 'Délka: 45 min', no select; srLabel '' twice, 'Místo: '; duration null, no chip.
   */
  it('shows a single length as text', () => {
    event = { ...EVENT, durations: [45], capacity_unit: 'reservations', max_persons: 1 };
    create();
    expect(textOf(el(), '.be-fixed')).toBe('Délka: 45 min');
    expect(el().querySelector('.be-fixed .bk-sr')!.textContent).toBe('Délka: ');
    expect(el().querySelector('select')).toBeNull();
    expect(component.srLabel('')).toBe('');
    expect(component.srLabel(undefined)).toBe('');
    expect(component.srLabel('Místo')).toBe('Místo: ');

    event = { ...EVENT, durations: [] };
    params$.next(convertToParamMap({ slug: 'jiny' }));
    fixture.detectChanges();
    expect(component.duration).toBeNull();
    expect(component.fixedDuration).toBeNull();
    expect(el().querySelector('.be-fixed')).toBeNull();
  });

  /**
   * @description The focus follows the view (the clicked control is gone): the details after a
   *   time, the chosen day after "Změnit", the notice after a taken time, the confirmation after
   *   the reservation and the first step after "Další" - the last three also brought into view.
   * @input Choose a time; Změnit; choose again and submit refused SLOT_TAKEN; choose, submit OK;
   *   "Další". After every step the timers run.
   * @output Focus #be-details; .be-day--selected; .be-notice (scrolled); #be-done (scrolled);
   *   #be-time (scrolled).
   */
  it('moves the focus with the view', async () => {
    const settle = async () => {
      fixture.detectChanges();
      await new Promise(resolve => setTimeout(resolve));
    };
    const scrolled = spyOn(HTMLElement.prototype, 'scrollIntoView');
    create();
    chooseSlot();
    await settle();
    expect(document.activeElement?.id).toBe('be-details');

    el().querySelector<HTMLButtonElement>('.be-change')!.click();
    await settle();
    expect(document.activeElement?.classList).toContain('be-day--selected');
    expect(scrolled).not.toHaveBeenCalled();

    chooseSlot();
    fill();
    captchaToken();
    ctx.publicData.post.and.returnValue(throwError(() => ({ status: 409, error: { error_code: 'SLOT_TAKEN' } })));
    component.submit();
    await settle();
    expect(document.activeElement?.classList).toContain('be-notice');
    expect(scrolled).toHaveBeenCalledTimes(1);

    chooseSlot();
    fill();
    captchaToken();
    ctx.publicData.post.and.returnValue(of(null));
    component.submit();
    await settle();
    expect(document.activeElement?.id).toBe('be-done');
    expect(scrolled).toHaveBeenCalledTimes(2);

    el().querySelector<HTMLButtonElement>('.be-done button')!.click();
    await settle();
    expect(document.activeElement?.id).toBe('be-time');
    expect(scrolled).toHaveBeenCalledTimes(3);

    // a view without the element (the page left meanwhile): nothing to focus
    (component as any).focusSoon('#nothing', true);
    await settle();
    expect(scrolled).toHaveBeenCalledTimes(3);
  });

  /**
   * @description Back on an event seen before in the tab: shown at once with its calendar and
   *   free times (no spinner) while the answers are on their way; a failed refresh keeps them, a
   *   404 says the event is gone; a sent reservation forgets the times.
   * @input First visit answers EVENT and the times; second visit: no answer comes; third: errors
   *   500 for the event and the times; the times forgotten (as after a reservation); fourth: times never come; fifth: 404.
   * @output Second: state ready, h1 'Kurz', no spinner, 7 Dec chosen with 2 times; third: still
   *   ready with the times, no error; fourth: the times loading again; fifth: not_found.
   */
  it('shows a remembered event at once on the way back', () => {
    create();
    fixture.destroy();

    event = () => NEVER;
    availability = () => NEVER;
    create();
    expect(component.state).toBe('ready');
    expect(textOf(el(), 'h1')).toBe('Kurz');
    expect(el().querySelector('.bk-spinner')).toBeNull();
    expect(component.loadingTimes).toBeFalse();
    expect(component.selectedDay).toBe('2026-12-07');
    expect(el().querySelectorAll('.be-slot').length).toBe(2);
    fixture.destroy();

    event = () => throwError(() => ({ status: 500 }));
    availability = () => throwError(() => ({ status: 500 }));
    create();
    expect(component.state).toBe('ready');
    expect(component.timesFailed).toBeFalse();
    expect(el().querySelectorAll('.be-slot').length).toBe(2);
    fixture.destroy();

    TestBed.inject(BookingPublicService).forgetAvailability('kurz');
    availability = () => NEVER;
    create();
    expect(component.loadingTimes).toBeTrue();
    fixture.destroy();

    event = () => throwError(() => ({ status: 404 }));
    create();
    expect(component.state).toBe('not_found');
  });

  /**
   * @description An embedded event: its way back only when it was opened from the embedded list
   *   (leading to the list for embedding); an event embedded alone has none.
   * @input BOOKING_PATHS = BOOKING_EMBED_PATHS; opened without a state; then with bookingFromList.
   * @output No .bk-back; then .bk-back to …/booking/embed.
   */
  it('shows the way back of an embedded event only from the embedded list', () => {
    TestBed.overrideProvider(BOOKING_PATHS, { useValue: BOOKING_EMBED_PATHS });
    create();
    expect(el().querySelector('.bk-back')).toBeNull();
    expect(component.paths.embedded).toBeTrue();
    fixture.destroy();

    spyOn(TestBed.inject(Router), 'getCurrentNavigation').and.returnValue({ extras: { state: { [BOOKING_FROM_LIST_STATE]: true } } } as any);
    create();
    expect(el().querySelector('.bk-back')!.getAttribute('href')).toMatch(/\/booking\/embed$/);
  });

  /**
   * @description The privacy policy is a link to the page of the reservations on a new tab (the
   *   filled form stays); no dialog; the first step keeps its number after the choice and the
   *   chosen time has no icon.
   * @input Choose a time.
   * @output .be-privacy href …/booking/privacy-policy, target _blank, rel noopener; no
   *   app-legal-document-dialog; step number '1'; no svg in .be-chosen.
   */
  it('links the privacy policy to a new tab', () => {
    create();
    chooseSlot();
    const link = el().querySelector<HTMLAnchorElement>('a.be-privacy')!;
    expect(link.getAttribute('href')).toContain('/booking/privacy-policy');
    expect(link.target).toBe('_blank');
    expect(link.rel).toBe('noopener');
    expect(el().querySelector('app-legal-document-dialog')).toBeNull();
    expect(textOf(el(), '.be-step-num')).toBe('1');
    expect(el().querySelector('.be-chosen svg')).toBeNull();
  });

  /**
   * @description Values without the event and the texts (before the first answer) and the guards
   *   of the submission.
   * @input A page whose event never arrives; submit without a time / while sending / without the event.
   * @output Empty calendar texts, 'out', defaults; no POST.
   */
  it('has safe values before the event arrives', () => {
    event = () => new Subject<PublicBookingEvent>();
    fixture = TestBed.createComponent(BookingEventComponent);
    component = fixture.componentInstance;
    expect(component.durationLabel(90)).toBe('1 h 30 min');
    expect(component.pauseText).toBe('');
    fixture.detectChanges();
    expect(component.state).toBe('loading');
    expect(component.weeks).toEqual([]);
    expect(component.monthLabel).toBe('');
    expect(component.timesHeading).toBe('');
    expect(component.selectedWhen).toBe('');
    expect(component.slotsOfDay).toEqual([]);
    expect(component.canPrev).toBeFalse();
    expect(component.canNext).toBeFalse();
    expect(component.dayState('2026-12-07')).toBe('out');
    expect(component.zoneNote).toBe('');
    expect(component.personOptions).toEqual([1]);
    expect(component.shows('phone')).toBeTrue();
    expect(component.requires('phone')).toBeFalse();
    expect(component.tx('missing', 'key')).toBe('');
    (component as any).fetchMonth().subscribe((result: Map<string, unknown>) => expect(result.size).toBe(0));

    component.submit();
    component.selectedSlot = DAYS['2026-12-07'][0];
    component.submit();
    component.event = EVENT;
    component.submitting = true;
    component.submit();
    expect(ctx.publicData.post).not.toHaveBeenCalled();
  });
});
