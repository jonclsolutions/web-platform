/**
 * @file booking-event.component.ts
 * @path src/app/apps/booking/public/event/booking-event.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page of one reservation event - /<language>/booking/<slug> (a public event) and
 *   /<language>/booking/link/<token> (the secret link of any event; the address stays the secret
 *   link, it never turns into the slug; a token in the address of a public event moves to the
 *   address of the secret link). The texts of the event in the language of the page, the
 *   pause (own text or the default text of the page), the choice of the time - length (mode
 *   duration), number of persons (capacity in persons), a month calendar of the days that can be
 *   booked and the free times of the chosen day - and the form: name, e-mail, phone and note as
 *   the event asks for them (a warning not to write health data into the note), the privacy
 *   policy acknowledged (the policy opens on a new tab - the filled form stays; the
 *   button to book works only once it is acknowledged), the captcha of the public forms. A refusal is told in
 *   the language of the page (time taken meanwhile, limits of one e-mail / connection, quota of
 *   the recipient, captcha, fields); a successful reservation shows its summary and when it can be
 *   cancelled. Switching the language reloads the texts of the event and keeps the choice. An
 *   event and its free times seen before in the tab are shown at once and refreshed (no spinner
 *   on the way back). The
 *   name of the event goes in front of the title of the browser tab.
 * @note Times: the API gives the start / end of a time in the zone of the reservations ("09:00")
 *   and as a UTC moment; the page shows the zone times and sends the moment back.
 * @dependencies BasePublicComponent (texts of the module `booking`), BookingPublicService,
 *   CaptchaComponent (Turnstile token + honeypot), the page /booking/privacy-policy (legalPageRoute),
 *   booking-public.models (dates in the language, calendar, error keys), phone-number validator.
 */

import { ChangeDetectionStrategy, Component, ElementRef, ViewChild, inject } from '@angular/core';
import { ActivatedRoute, ParamMap, Router, RouterLink, TitleStrategy } from '@angular/router';
import { FormControl, FormGroup, ReactiveFormsModule, ValidatorFn, Validators } from '@angular/forms';
import {
  EMPTY, Observable, Subject, catchError, combineLatest, distinctUntilChanged, finalize, forkJoin, map, of, startWith,
  switchMap, takeUntil,
} from 'rxjs';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { CaptchaComponent } from '../../../../shared/components/captcha/captcha.component';
import { markServerFieldErrors } from '../../../../shared/utils/public-form-errors';
import { PHONE_MAX_LENGTH, phoneNumberValidator } from '../../../../shared/utils/phone-number';
import { BookingPublicService } from '../booking-public.service';
import { BOOKING_FROM_LIST_STATE, BOOKING_PATHS } from '../booking-paths';
import { PageTitleStrategy } from '../../../../shared/services/page-title.strategy.service';
import {
  BOOKING_LINK_TOKEN, BookingCalendarCell, PublicBookingAvailability, PublicBookingConfirmation, PublicBookingEvent, PublicBookingSlot, addMonths, bookingErrorKey, fillText,
  formatDay, formatDuration, formatMoment, formatRange, localeOf, monthGrid, monthOf, monthRange, monthTitle, rangeChunks,
  weekdayNames,
} from '../booking-public.models';

/** @description Longest name / e-mail / note (the limits of the API). */
const NAME_MAX = 160;
const EMAIL_MAX = 190;
const NOTE_MAX = 2000;

/** @description Months the page moves on by itself when the first one has no free time. */
const AUTO_ADVANCE_MONTHS = 3;

/** @description API field → control of the form (fields refused by the API). */
const SERVER_FIELDS: Record<string, string> = { name: 'name', email: 'email', phone: 'phone', note: 'note', privacy_ack: 'privacy' };

/** @description State of a day of the calendar. */
export type BookingDayState = 'out' | 'loading' | 'free' | 'none';

/** @description What the page shows after a successful reservation. */
export interface BookingDone {
  event: string;
  location: string | null;
  when: string;
  persons: number;
  cancelUntil: string | null;
  email: string;
}

/**
 * @description Days of the answers of the availability (ranges of one month) as one map.
 * @param parts Answers (a missing one adds nothing).
 * @returns date → its times.
 */
function daysOf(parts: (PublicBookingAvailability | null)[]): Map<string, PublicBookingSlot[]> {
  return new Map(parts.flatMap(part => part?.days ?? []).map(day => [day.date, day.slots] as [string, PublicBookingSlot[]]));
}

@Component({
  selector: 'app-booking-event',
  standalone: true,
  imports: [ReactiveFormsModule, RouterLink, CaptchaComponent],
  templateUrl: './booking-event.component.html',
  styleUrls: ['../booking-theme.css', './booking-event.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class BookingEventComponent extends BasePublicComponent {
  protected readonly translationKey = 'event';
  private readonly booking = inject(BookingPublicService);
  /** Links of the standalone pages or of the pages for embedding. */
  readonly paths = inject(BOOKING_PATHS);
  /** Opened from the embedded list (its navigation state) - the way back is shown in the frame. */
  private readonly fromList = inject(Router).getCurrentNavigation()?.extras.state?.[BOOKING_FROM_LIST_STATE] === true;
  /** Element of the page (focus after a change of the view). */
  private readonly host = inject(ElementRef<HTMLElement>);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly titleStrategy = inject(TitleStrategy);

  @ViewChild(CaptchaComponent) captcha?: CaptchaComponent;

  /** All texts of the module (sections form, errors, success, summary). */
  texts: Record<string, any> = {};
  /** Slug or secret token of the event. */
  ref = '';
  /** Opened through the secret link (no link back to the public list). */
  viaLink = false;
  /** The event; null while loading or when missing. */
  event: PublicBookingEvent | null = null;
  /** State of the page. */
  state: 'loading' | 'ready' | 'not_found' | 'error' = 'loading';

  /** Chosen length (mode duration). */
  duration: number | null = null;
  /** Chosen number of persons. */
  persons = 1;
  /** Month of the calendar ("Y-m"). */
  month = '';
  /** Times of the loaded days of the month. */
  days = new Map<string, PublicBookingSlot[]>();
  /** The times of the month are being loaded. */
  loadingTimes = false;
  /** The times could not be loaded. */
  timesFailed = false;
  /** The times shown are the remembered ones, their refresh is on its way. */
  private showingRemembered = false;
  /** Chosen day and time. */
  selectedDay: string | null = null;
  selectedSlot: PublicBookingSlot | null = null;
  /** Notice above the calendar (key of `errors` - e.g. the time was taken meanwhile). */
  noticeKey: string | null = null;

  /** The form of the visitor. */
  readonly form = new FormGroup({
    name: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.maxLength(NAME_MAX)] }),
    email: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.email, Validators.maxLength(EMAIL_MAX)] }),
    phone: new FormControl('', { nonNullable: true }),
    note: new FormControl('', { nonNullable: true }),
    privacy: new FormControl(false, { nonNullable: true, validators: [Validators.requiredTrue] }),
  });
  readonly phoneMax = PHONE_MAX_LENGTH;
  readonly noteMax = NOTE_MAX;
  /** The reservation is being sent. */
  submitting = false;
  /** Key (section `errors`) of the refusal of the last submission. */
  errorKey: string | null = null;
  /** Summary of the finished reservation. */
  done: BookingDone | null = null;

  private readonly reload$ = new Subject<void>();
  private readonly loadTimes$ = new Subject<void>();
  private autoAdvance = 0;
  private gridCache: { month: string; weeks: BookingCalendarCell[][] } = { month: '', weeks: [] };
  private weekdayCache: { locale: string; names: string[] } = { locale: '', names: [] };

  /** @description Keeps every section of the texts. */
  protected override onTranslationsLoaded(translations: any): void {
    this.texts = translations;
  }

  /**
   * @description Loads the event for the address and the language (again after a change of
   *   either, and after a refusal "paused"); loads the times of the month on request.
   */
  protected override onInit(): void {
    // first the times: a loaded event asks for them at once (even when it arrives synchronously)
    this.loadTimes$.pipe(
      switchMap(() => this.fetchMonth()),
      takeUntil(this.destroy$),
    ).subscribe(days => this.monthLoaded(days));

    combineLatest([
      this.route.paramMap,
      this.localizationService.currentLanguage$.pipe(distinctUntilChanged()),
      this.reload$.pipe(startWith(undefined)),
    ]).pipe(
      switchMap(([params]) => this.loadEvent(params)),
      takeUntil(this.destroy$),
    ).subscribe();
  }

  /**
   * @description Loads the event of the route; a new event starts a new choice, the same event in
   *   another language keeps it. A remembered event (BookingPublicService) is shown at once with
   *   its choice; the answer refreshes it, an error other than 404 then keeps it.
   * @param params Parameters of the route (slug / token).
   */
  private loadEvent(params: ParamMap): Observable<unknown> {
    const token = params.get('token');
    const ref = token ?? params.get('slug') ?? '';
    // a secret token in the address of a public event (/booking/<token>): the address of the
    // secret link instead (noindex, not in the sitemap) - a slug never looks like a token
    if (token === null && BOOKING_LINK_TOKEN.test(ref)) {
      this.router.navigate(['/booking/link', ref], { replaceUrl: true });
      return EMPTY;
    }
    const fresh = ref !== this.ref || !this.event;
    this.viaLink = token !== null;
    // a remembered event is shown at once (no spinner on the way back); the answer refreshes it
    // and keeps the choice
    const remembered = fresh ? this.booking.cachedEvent(ref) : null;
    if (fresh) {
      this.ref = ref;
      this.state = remembered ? 'ready' : 'loading';
      this.event = remembered;
      if (remembered) {
        this.showSubject(remembered.name);
        this.applyFieldRules(remembered);
        this.startChoice(remembered);
      }
      this.cdr.markForCheck();
    }
    return this.booking.event(ref).pipe(
      map(event => {
        this.event = event;
        this.state = 'ready';
        this.showSubject(event.name);
        this.applyFieldRules(event);
        if (fresh && !remembered) this.startChoice(event);
        this.cdr.markForCheck();
        return event;
      }),
      catchError(err => {
        if ((fresh && !remembered) || err?.status === 404) {
          this.event = null;
          this.state = err?.status === 404 ? 'not_found' : 'error';
          this.showSubject(null);
        }
        this.cdr.markForCheck();
        return of(null);
      }),
    );
  }

  /**
   * @description The name of the event in front of the title of the browser tab (the title of the
   *   page from Názvy stránek stays) - only with the title strategy of the public pages.
   * @param name Name of the event in the language of the page; null = none.
   */
  private showSubject(name: string | null): void {
    if (this.titleStrategy instanceof PageTitleStrategy) {
      this.titleStrategy.setSubject(name, this.viaLink ? `/booking/link/${this.ref}` : `/booking/${this.ref}`);
    }
  }

  /**
   * @description A new choice for an event: the first length, one person, the month of the first
   *   day that can be booked.
   * @param event The event.
   */
  private startChoice(event: PublicBookingEvent): void {
    this.duration = event.mode === 'duration' ? event.durations[0] ?? null : null;
    this.persons = 1;
    this.month = monthOf(event.first_day);
    this.selectedDay = null;
    this.selectedSlot = null;
    this.noticeKey = null;
    this.done = null;
    this.autoAdvance = 0;
    this.requestTimes();
  }

  /**
   * @description Required / optional / hidden phone and note of the event (a hidden field is not
   *   checked - it is not sent).
   * @param event The event.
   */
  private applyFieldRules(event: PublicBookingEvent): void {
    const rules = (state: string, extra: ValidatorFn[]): ValidatorFn[] =>
      (state === 'hidden' ? [] : state === 'required' ? [Validators.required, ...extra] : extra);
    this.form.controls.phone.setValidators(rules(event.fields.phone, [Validators.maxLength(PHONE_MAX_LENGTH), phoneNumberValidator]));
    this.form.controls.note.setValidators(rules(event.fields.note, [Validators.maxLength(NOTE_MAX)]));
    this.form.controls.phone.updateValueAndValidity({ emitEvent: false });
    this.form.controls.note.updateValueAndValidity({ emitEvent: false });
  }

  /**
   * @description Loads the times of the current month (the choice of the day kept if still free).
   *   Times remembered from this tab are shown at once (no spinner) and the answer refreshes them.
   */
  private requestTimes(): void {
    const remembered = this.rememberedMonth();
    this.timesFailed = false;
    this.showingRemembered = remembered !== null;
    this.loadingTimes = remembered === null;
    this.days = remembered ?? new Map();
    if (remembered) this.chooseDay();
    this.loadTimes$.next();
  }

  /** @description Ranges of the current month the API is asked for (null without the event or bookable days). */
  private monthChunks(): [string, string][] | null {
    const event = this.event;
    const range = event ? monthRange(this.month, event.first_day, event.last_day) : null;
    return event && range ? rangeChunks(range[0], range[1], event.max_range_days) : null;
  }

  /** @description The remembered times of the whole current month (null when any part is missing). */
  private rememberedMonth(): Map<string, PublicBookingSlot[]> | null {
    const parts = (this.monthChunks() ?? [])
      .map(([from, to]) => this.booking.cachedAvailability(this.ref, from, to, this.duration, this.persons));
    return parts.length && parts.every(part => part !== null) ? daysOf(parts) : null;
  }

  /**
   * @description Times of the days of the month that can be booked (in the ranges the API allows).
   * @returns The days, or null after an error.
   */
  private fetchMonth(): Observable<Map<string, PublicBookingSlot[]> | null> {
    const chunks = this.monthChunks();
    if (!chunks) return of(new Map());
    return forkJoin(chunks.map(([from, to]) => this.booking.availability(this.ref, from, to, this.duration, this.persons))).pipe(
      map(parts => daysOf(parts)),
      catchError(() => of(null)),
    );
  }

  /** @description The chosen day stays while it still has a free time, else the first free day. */
  private chooseDay(): void {
    const free = [...this.days.keys()].filter(date => this.dayState(date) === 'free').sort();
    if (!this.selectedDay || !free.includes(this.selectedDay)) {
      this.selectedDay = free[0] ?? null;
    }
  }

  /**
   * @description The times of the month arrived: the chosen day kept or the first free day
   *   chosen; a month without a free time moves on by itself (a few months, only before the
   *   visitor moved the calendar).
   * @param days The days, null after an error.
   */
  private monthLoaded(days: Map<string, PublicBookingSlot[]> | null): void {
    // a failed refresh keeps the remembered times (the server checks the reservation anyway)
    const keep = days === null && this.showingRemembered;
    this.showingRemembered = false;
    if (keep) {
      this.cdr.markForCheck();
      return;
    }
    this.loadingTimes = false;
    this.timesFailed = days === null;
    this.days = days ?? new Map();
    const free = [...this.days.keys()].filter(date => this.dayState(date) === 'free').sort();
    if (!free.length && days && this.autoAdvance < AUTO_ADVANCE_MONTHS && this.canNext) {
      this.autoAdvance++;
      this.month = addMonths(this.month, 1);
      this.requestTimes();
      this.cdr.markForCheck();
      return;
    }
    // the chosen day stays while it still has a free time (another length / number of persons)
    this.chooseDay();
    this.cdr.markForCheck();
  }

  // ── Texts ────────────────────────────────────────────────────

  /**
   * @description A text of a section of the module with its placeholders.
   * @param section Section (`form`, `errors` …).
   * @param key Key.
   * @param params Placeholders.
   */
  tx(section: string, key: string, params: Record<string, string | number> = {}): string {
    return fillText(this.texts?.[section]?.[key], params);
  }

  /** @description Locale of the page (dates and times). */
  get locale(): string {
    return localeOf(this.localizationService.getCurrentLanguage());
  }

  /** @description Text of the pause: the own one of the administration or the default of the page. */
  get pauseText(): string {
    const own = this.event?.pause_message?.trim();
    if (own) return own;
    return this.t?.[this.event?.paused === 'all' ? 'paused_all_default' : 'paused_event_default'] ?? '';
  }

  /** @description Note about the zone of the times (only when the visitor's zone differs). */
  get zoneNote(): string {
    const zone = this.event?.zone;
    const own = Intl.DateTimeFormat().resolvedOptions().timeZone;
    return zone && zone !== own ? fillText(this.t?.zone_note, { zone }) : '';
  }

  // ── Calendar ─────────────────────────────────────────────────

  /** @description Weeks of the month of the calendar (none before the event arrives - month ''). */
  get weeks(): BookingCalendarCell[][] {
    if (this.gridCache.month !== this.month) {
      this.gridCache = { month: this.month, weeks: monthGrid(this.month) };
    }
    return this.gridCache.weeks;
  }

  /** @description Names of the days of the week (Monday first). */
  get weekdays(): string[] {
    const locale = this.locale;
    if (this.weekdayCache.locale !== locale) {
      this.weekdayCache = { locale, names: weekdayNames(locale) };
    }
    return this.weekdayCache.names;
  }

  /** @description Heading of the month. */
  get monthLabel(): string {
    return this.month ? monthTitle(this.month, this.locale) : '';
  }

  /** @description The calendar can go back (the month after the one of the first day). */
  get canPrev(): boolean {
    return !!this.event && this.month > monthOf(this.event.first_day);
  }

  /** @description The calendar can go forward (the month before the one of the last day). */
  get canNext(): boolean {
    return !!this.event && this.month < monthOf(this.event.last_day);
  }

  /**
   * @description Moves the calendar by a month.
   * @param delta -1 / +1.
   */
  moveMonth(delta: number): void {
    if (delta < 0 ? !this.canPrev : !this.canNext) return;
    this.month = addMonths(this.month, delta);
    // the visitor moves the calendar himself now
    this.autoAdvance = AUTO_ADVANCE_MONTHS;
    this.selectedDay = null;
    this.selectedSlot = null;
    this.requestTimes();
  }

  /**
   * @description State of a day: outside the days that can be booked, being loaded, with a free
   *   time, without one.
   * @param date "Y-m-d".
   */
  dayState(date: string): BookingDayState {
    const event = this.event;
    if (!event || date < event.first_day || date > event.last_day) return 'out';
    if (this.loadingTimes) return 'loading';
    return (this.days.get(date) ?? []).some(slot => slot.free) ? 'free' : 'none';
  }

  /**
   * @description Accessible name of a day: the date and whether it has a free time.
   * @param date "Y-m-d".
   */
  dayLabel(date: string): string {
    const state = this.dayState(date);
    const suffix = state === 'free' ? this.t?.day_free : state === 'none' ? this.t?.day_none : '';
    return suffix ? `${formatDay(date, this.locale)} – ${suffix}` : formatDay(date, this.locale);
  }

  /**
   * @description Chooses a day with a free time.
   * @param date "Y-m-d".
   */
  selectDay(date: string): void {
    if (this.dayState(date) !== 'free') return;
    if (this.selectedDay !== date) this.selectedSlot = null;
    this.selectedDay = date;
  }

  /** @description Times of the chosen day. */
  get slotsOfDay(): PublicBookingSlot[] {
    return this.selectedDay ? this.days.get(this.selectedDay) ?? [] : [];
  }

  /** @description Heading of the times of the chosen day. */
  get timesHeading(): string {
    return this.selectedDay ? fillText(this.t?.times_heading, { day: formatDay(this.selectedDay, this.locale) }) : '';
  }

  /** @description Whether the month has no free time at all. */
  get monthEmpty(): boolean {
    return !this.loadingTimes && !this.timesFailed && ![...this.days.values()].some(slots => slots.some(slot => slot.free));
  }

  /**
   * @description Chooses a free time (the form opens).
   * @param slot The time.
   */
  selectSlot(slot: PublicBookingSlot): void {
    if (!slot.free) return;
    this.selectedSlot = slot;
    this.noticeKey = null;
    this.errorKey = null;
    // the clicked time is gone from the page: the focus goes on to the step of the details
    this.focusSoon('#be-details', false);
  }

  /** @description Back to the choice of the time (the focus on the chosen day). */
  changeSlot(): void {
    this.selectedSlot = null;
    this.focusSoon('.be-day--selected', false);
  }

  /**
   * @description Places left of a time (capacity in persons).
   * @param slot The time.
   */
  placesLeft(slot: PublicBookingSlot): string {
    return this.event?.capacity_unit === 'persons' ? fillText(this.t?.places_left, { count: slot.available }) : '';
  }

  /**
   * @description Text of a length ("1 h 30 min").
   * @param minutes Minutes.
   */
  durationLabel(minutes: number): string {
    return formatDuration(minutes, this.t?.hours ?? 'h', this.t?.minutes ?? 'min');
  }

  /** @description The one length of an event with a single choice (null otherwise - a select or slots). */
  get fixedDuration(): number | null {
    const event = this.event;
    return event?.mode === 'duration' && event.durations.length === 1 ? event.durations[0] : null;
  }

  /**
   * @description Label for the screen readers in front of a chip ("Místo: "); '' without the text,
   *   so no lonely colon is ever read.
   * @param label Label from the texts (may be missing).
   */
  srLabel(label: string | null | undefined): string {
    return label ? `${label}: ` : '';
  }

  /** @description Numbers of persons the event takes at once (1 … max). */
  get personOptions(): number[] {
    const max = Math.max(1, this.event?.max_persons ?? 1);
    return Array.from({ length: max }, (_, i) => i + 1);
  }

  /**
   * @description A new length: the times are loaded again.
   * @param value Minutes (value of the select).
   */
  setDuration(value: string | number): void {
    this.duration = Number(value) || null;
    this.selectedSlot = null;
    this.requestTimes();
  }

  /**
   * @description A new number of persons: the times are loaded again.
   * @param value Number (value of the select).
   */
  setPersons(value: string | number): void {
    this.persons = Math.max(1, Number(value) || 1);
    this.selectedSlot = null;
    this.requestTimes();
  }

  /** @description Loads the times again after an error. */
  retryTimes(): void {
    this.requestTimes();
  }

  /** @description The chosen time written out. */
  get selectedWhen(): string {
    return this.selectedSlot && this.event ? formatRange(this.selectedSlot.starts_at, this.selectedSlot.ends_at, this.event.zone, this.locale) : '';
  }

  // ── Form ─────────────────────────────────────────────────────

  /**
   * @description The phone / note is asked for.
   * @param field phone / note.
   */
  shows(field: 'phone' | 'note'): boolean {
    return this.event?.fields[field] !== 'hidden';
  }

  /**
   * @description The phone / note is required.
   * @param field phone / note.
   */
  requires(field: 'phone' | 'note'): boolean {
    return this.event?.fields[field] === 'required';
  }

  /**
   * @description Text under a field the visitor got wrong ('' = none / not touched yet).
   * @param name Control.
   */
  fieldError(name: keyof BookingEventComponent['form']['controls']): string {
    const control = this.form.controls[name];
    if (!control.touched || !control.errors) return '';
    const errors = control.errors;
    if (errors['required']) return this.tx('form', name === 'privacy' ? 'privacy_required' : 'required');
    // the e-mail is valid but has the most reservations of the event - its own message (audit A1)
    if (name === 'email' && errors['limit']) return this.tx('errors', 'email_limit');
    if (name === 'email' && (errors['email'] || errors['server'])) return this.tx('form', 'invalid_email');
    if (name === 'phone' && !errors['maxlength']) return this.tx('form', 'invalid_phone');
    return this.tx('form', 'invalid_value');
  }

  /**
   * @description The link back to the list: never for a secret link; on an embedded page only when
   *   the event was opened from the embedded list (an event embedded alone has nowhere to go back).
   */
  get showBack(): boolean {
    return !this.viaLink && (!this.paths.embedded || this.fromList);
  }

  /**
   * @description The button to book works: the privacy policy is acknowledged, nothing is being
   *   sent and the protection of the form loaded (else only its notice - audit A7).
   */
  get canSubmit(): boolean {
    return !this.submitting && this.form.controls.privacy.value === true && !this.captcha?.loadFailed();
  }

  /**
   * @description The message of a refusal under the form - not the captcha one when the
   *   protection did not load (its own notice says it - audit A7).
   */
  get shownError(): string | null {
    return this.errorKey === 'captcha' && this.captcha?.loadFailed() ? null : this.errorKey;
  }

  /**
   * @description Sends the reservation: waits for the token of the captcha, posts the time, the
   *   length / persons and the fields the event asks for (in the language of the page).
   */
  submit(): void {
    if (this.submitting || !this.selectedSlot || !this.event) return;
    if (this.form.invalid) {
      this.form.markAllAsTouched();
      return;
    }
    const slot = this.selectedSlot;
    const value = this.form.getRawValue();
    const body: Record<string, unknown> = {
      starts_at: slot.starts_at,
      name: value.name.trim(),
      email: value.email.trim(),
      privacy_ack: true,
    };
    if (this.event.mode === 'duration' && this.duration) body['duration'] = this.duration;
    if (this.event.capacity_unit === 'persons') body['persons'] = this.persons;
    if (this.shows('phone') && value.phone.trim()) body['phone'] = value.phone.trim();
    if (this.shows('note') && value.note.trim()) body['note'] = value.note.trim();

    this.submitting = true;
    this.errorKey = null;
    const captcha = this.captcha!;
    captcha.nextToken().pipe(
      switchMap(token => this.booking.book(this.ref, { ...body, ...captcha.fields(token) })),
      finalize(() => {
        this.submitting = false;
        this.cdr.markForCheck();
      }),
      takeUntil(this.destroy$),
    ).subscribe({
      next: confirmation => this.finished(confirmation, slot, value.email.trim()),
      error: err => this.refused(err, captcha),
    });
  }

  /**
   * @description The reservation is made: its summary (the answer of the API; after the honeypot
   *   only the choice).
   * @param confirmation Answer of the API or null.
   * @param slot The chosen time.
   * @param email E-mail of the visitor.
   */
  private finished(confirmation: PublicBookingConfirmation | null, slot: PublicBookingSlot, email: string): void {
    const event = this.event!;
    this.done = {
      event: confirmation?.event ?? event.name,
      location: confirmation ? confirmation.location : event.location,
      when: formatRange(confirmation?.starts_at ?? slot.starts_at, confirmation?.ends_at ?? slot.ends_at, event.zone, this.locale),
      persons: confirmation?.persons ?? this.persons,
      cancelUntil: confirmation?.cancel_until ? formatMoment(confirmation.cancel_until, event.zone, this.locale) : null,
      email,
    };
    this.cdr.markForCheck();
    // the form was long - the confirmation is brought to the top of the page and announced
    this.focusSoon('#be-done', true);
  }

  /**
   * @description A refused reservation: the text of the reason; a taken / invalid time sends the
   *   visitor back to the calendar (loaded again), a pause shows the pause, fields are marked.
   * @param err Error of the request.
   * @param captcha The captcha of the submission (its token is used up).
   */
  private refused(err: any, captcha: CaptchaComponent): void {
    captcha.reset();
    if (err?.status === 404) {
      this.state = 'not_found';
      this.event = null;
      return;
    }
    const key = bookingErrorKey(err);
    if (key === 'paused') {
      this.reload$.next();
      return;
    }
    if (key === 'slot_taken' || key === 'slot_invalid') {
      this.noticeKey = key;
      this.selectedSlot = null;
      this.requestTimes();
      // the form is gone - the notice above the calendar is brought into view
      this.focusSoon('.be-notice', true);
      return;
    }
    if (key === 'email_limit') {
      // the message is at the e-mail (a valid address - never "Zadejte platný e-mail", audit A1);
      // a change of the e-mail clears it
      this.form.controls.email.setErrors({ limit: true });
      this.form.controls.email.markAsTouched();
      this.errorKey = 'check_fields';
      return;
    }
    if (key === 'check_fields' && markServerFieldErrors(err, this.form, SERVER_FIELDS) === 0) {
      this.errorKey = 'generic';
      return;
    }
    this.errorKey = key;
  }

  /** @description Another reservation: the calendar again (name, e-mail and phone kept). */
  another(): void {
    this.done = null;
    this.selectedSlot = null;
    this.form.patchValue({ note: '', privacy: false });
    this.form.markAsUntouched();
    this.requestTimes();
    this.focusSoon('#be-time', true);
  }

  /**
   * @description Moves the focus to an element of the next view (after the render) - the clicked
   *   control is often gone and the focus would fall back to the page; with `scroll` the element
   *   is brought to the top of the page too (under the fixed header - scroll-margin-top).
   * @param selector Element in the page (a heading has tabindex -1).
   * @param scroll Bring it into view.
   */
  private focusSoon(selector: string, scroll: boolean): void {
    setTimeout(() => {
      const target = this.host.nativeElement.querySelector(selector) as HTMLElement | null;
      if (!target) return;
      if (scroll) {
        const calm = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;
        target.scrollIntoView({ block: 'start', behavior: calm ? 'auto' : 'smooth' });
      }
      target.focus({ preventScroll: true });
    });
  }
}
