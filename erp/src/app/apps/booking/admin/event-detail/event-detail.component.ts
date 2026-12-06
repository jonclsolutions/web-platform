/**
 * @file event-detail.component.ts
 * @path src/app/apps/booking/admin/event-detail/event-detail.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Settings of one reservation event (/admin/booking/events/:id, permission
 *   `booking-events-manage`) on one page: the basic data and the state, the publication with the
 *   public address and the secret link, the times (weekly slots or opening hours with the lengths
 *   of stay, a generator for many days at once), the exceptions of single dates, the capacity and
 *   the limits, the cancellation by the visitor, the fields of the form and deleting the event.
 *   Everything is saved at once by the save bar; leaving with unsaved changes asks first. The
 *   header names the author and opens the history (audit 2026-12-04 B6) and links the public
 *   page and the reservations of the event (B25); old exceptions are folded away (B24); a time
 *   "until midnight" is a tick (B16 - the time field cannot hold 24:00).
 *   The texts for the visitors (name, description, place, pause text, note of the confirmation)
 *   are edited per language of the reservations (languages/booking - a language bar like the
 *   other texts of the admin: flag, code, the number of the texts missing in the language); the
 *   Czech name is required, an empty text of another language shows the Czech one to the visitors
 *   (and is marked orange while the text is written in some language).
 * @dependencies
 * - DataHandler: booking/events/:id (GET / PUT / DELETE), booking/events/:id/link (POST),
 *   languages/booking (the languages, cached by ResourceCacheService).
 * - RowButtonBuilderComponent: the language bar.
 * - ConfirmDialogService / AlertDialogService: questions and results.
 * - unsavedTextsGuard (route): `confirmLeave()` before leaving with unsaved changes.
 * - booking.models.ts: shapes and helpers of the times.
 * @note The times are the wall times of the place of the event (the zone of the installation);
 *   the API checks everything again (SaveBookingEventRequest) - the page checks first so the
 *   person sees the mistakes at their fields in their language.
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, HostListener, OnInit, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { HttpErrorResponse } from '@angular/common/http';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { GenericTableService } from '../../../../core/services/generic-table.service';
import { LeaveConfirmable } from '../../../../admin/components/translation-editor/unsaved-texts.guard';
import { StickyBarDirective } from '../../../../shared/directives/sticky-bar.directive';
import { RecordAuthorshipComponent } from '../../../../admin/components/record-history/record-authorship.component';
import { RowButtonBuilderComponent } from '../../../../admin/components/builders/row-button-builder/row-button-builder.component';
import { RowButton, RowButtonItems, RowButtonLanguage, languageRowButtons } from '../../../../admin/components/builders/row-button-builder/row-button';
import { ResourceCacheService } from '../../../../core/services/resource-cache.service';
import {
  BookingEvent, BookingEventStatus, BookingException, BookingExceptionRule, BookingFieldState, BookingMode,
  BookingRule, SpanUnit, WEEKDAYS, pluralText, filledTexts, formatLength, generateStarts, joinSpan, languagesOf, localDay, minutesOf, parseDurations,
  splitSpan, trimText,
} from '../booking.models';

/** Allowed address of an event (BookingEvent::SLUG_PATTERN of the API). */
const SLUG_PATTERN = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
/** A link token - never an address (BookingEvent::TOKEN_PATTERN). */
const TOKEN_PATTERN = /^[0-9a-f]{32}$/;
/** Steps of the starts of the duration mode (minutes). */
export const SLOT_STEPS: readonly number[] = [5, 10, 15, 20, 30, 45, 60, 90, 120];

/** Texts of an event for the visitors, edited per language (`<field>_i18n` of the API). */
export const EVENT_TEXT_FIELDS = ['name', 'description', 'location', 'pause_message', 'confirmation_note'] as const;
export type EventTextField = typeof EVENT_TEXT_FIELDS[number];

/** The primary language: the Czech name is required, every missing text falls back to Czech. */
export const PRIMARY_LANG = 'cz';

/** Languages of the bar while the languages of the reservations cannot be loaded. */
const FALLBACK_LANGUAGES: RowButtonLanguage[] = [{ code: PRIMARY_LANG, name: 'Čeština', active: true }];

/** The editable values of an event (the form of the page). */
export interface EventDraft {
  /** Texts for the visitors: field → language → text. */
  texts: Record<EventTextField, Record<string, string>>;
  slug: string;
  visibility: 'public' | 'link';
  status: BookingEventStatus;
  mode: BookingMode;
  capacity: number | null;
  capacity_unit: 'reservations' | 'persons';
  max_persons: number | null;
  slot_step_minutes: number | null;
  durations: string;
  notice_value: number | null;
  notice_unit: SpanUnit;
  max_days_ahead: number | null;
  allow_client_cancel: boolean;
  cancel_value: number | null;
  cancel_unit: SpanUnit;
  /** The limit per e-mail is on (off = 0 to the API). */
  limit_email: boolean;
  max_active_per_email: number | null;
  /** The optional limit per IP address is on (off = 0 to the API, the default). */
  limit_ip: boolean;
  max_active_per_ip: number | null;
  field_phone: BookingFieldState;
  field_note: BookingFieldState;
  note_health_warning: boolean;
}

/** The generator of the times: the days, from, to and (slots) the step and the length. */
export interface TimeGenerator {
  days: Record<number, boolean>;
  from: string;
  to: string;
  /** Until midnight (the end "24:00", which a time field cannot hold). */
  midnight: boolean;
  every: number | null;
  length: number | null;
}

/** The adder of the own times of one exception. */
export interface ExceptionAdder {
  from: string;
  to: string;
  /** Until midnight (the end "24:00"). */
  midnight: boolean;
  length: number | null;
}

@Component({
  selector: 'app-booking-event-detail',
  standalone: true,
  imports: [FormsModule, RouterLink, PageHeaderComponent, StickyBarDirective, RecordAuthorshipComponent, RowButtonBuilderComponent],
  templateUrl: './event-detail.component.html',
  styleUrl: './event-detail.component.css',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class EventDetailComponent implements OnInit, LeaveConfirmable {
  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly alert = inject(AlertDialogService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly permissions = inject(PermissionService);
  private readonly tables = inject(GenericTableService);
  private readonly resourceCache = inject(ResourceCacheService);

  readonly weekdays = WEEKDAYS;
  readonly slotSteps = SLOT_STEPS;
  readonly spanUnits: readonly SpanUnit[] = ['minutes', 'hours', 'days'];
  readonly fieldStates: readonly BookingFieldState[] = ['required', 'optional', 'hidden'];

  /** Id of the event of the address. */
  eventId = 0;
  /** The stored event (null while loading / not found). */
  event: BookingEvent | null = null;
  loading = true;
  notFound = false;
  saving = false;

  /** The form of the page. */
  draft: EventDraft = EventDetailComponent.emptyDraft();
  /** Weekly times of the form. */
  rules: BookingRule[] = [];
  /** Exceptions of the form. */
  exceptions: BookingException[] = [];
  /** The adders of the own times of the exceptions (the same order). */
  exceptionAdders: ExceptionAdder[] = [];

  /** Generator of the weekly times. */
  generator: TimeGenerator = { days: { 1: true, 2: true, 3: true, 4: true, 5: true }, from: '09:00', to: '17:00', midnight: false, every: 60, length: 60 };
  /** The exceptions of past days are shown (folded away by default). */
  showPastExceptions = false;
  /** Date of a new exception. */
  newExceptionDate = localDay(1);

  /** Languages of the reservations (the language bar of the texts). */
  languages: RowButtonLanguage[] = FALLBACK_LANGUAGES;
  /** The language of the edited texts. */
  lang = PRIMARY_LANG;
  readonly primaryLang = PRIMARY_LANG;
  /** Stable buttons of the language bar. */
  private readonly langButtons = new RowButtonItems();

  /** Mistakes of the form by field (shown at the fields). */
  errors: Record<string, string> = {};
  /** The link was just copied (a short confirmation at its button). */
  copied: 'public' | 'link' | null = null;

  /** The saved state of the form (dirty = the current payload differs). */
  private savedPayload = '';

  /**
   * @description Text of the page section.
   * @param key Key in `booking-event-detail`.
   */
  t(key: string): string {
    return this.i18n.getValue(`booking-event-detail.${key}`);
  }

  /**
   * @description A text with a number in the right form of the language ("1 nadcházející
   *   rezervaci", "5 nadcházejících rezervací" - audit C4).
   * @param key Key without the form (`delete_has_upcoming`).
   * @param count The number.
   */
  tn(key: string, count: number): string {
    return pluralText(this.i18n, `booking-event-detail.${key}`, count);
  }

  /**
   * @description Name of a unit of a span in the form of the number beside it ("1 hodinu",
   *   "2 hodiny", "5 hodin").
   * @param unit The unit.
   * @param value The number of the field (a missing / wrong one counts as many).
   */
  spanLabel(unit: SpanUnit, value: unknown): string {
    const count = Number(value);
    return this.tn(`span_${unit}`, Number.isFinite(count) ? count : 5);
  }

  /** @description What the generator adds: "Přidá 8 časů do 5 dnů" in the forms of the numbers. */
  get generatorPreview(): string {
    const times = this.tn(this.isSlots ? 'gen_times' : 'gen_intervals', this.generatedTimes().length);
    return this.t(this.isSlots ? 'gen_preview' : 'gen_preview_duration').replace('{times}', times).replace('{days}', this.tn('gen_days', this.generatorDays.length));
  }

  ngOnInit(): void {
    this.eventId = Number(this.route.snapshot.paramMap.get('id'));
    this.loadLanguages();
    this.load();
  }

  /**
   * @description Loads the languages of the reservations (switched off ones too - they are
   *   prepared before they are switched on); a failure keeps Czech only.
   */
  private loadLanguages(): void {
    this.resourceCache.get('booking:languages', () => this.dataHandler.getQuietly<RowButtonLanguage[]>('languages/booking'), 60_000).subscribe({
      next: languages => {
        this.languages = languagesOf(languages, FALLBACK_LANGUAGES);
        if (!this.languages.some(language => language.code === this.lang)) this.lang = PRIMARY_LANG;
        this.cd.markForCheck();
      },
      error: () => { /* Czech only */ },
    });
  }

  /** @description The language bar: flag, code and the number of the texts missing in the language. */
  get langItems(): RowButton[] {
    return this.langButtons.update(languageRowButtons(this.languages, {
      inactiveTitle: this.i18n.getValue('shared.inactive_language_title'),
      count: code => this.missingIn(code),
      title: code => (this.missingIn(code) ? this.t('lang_missing_title') : ''),
    }));
  }

  /**
   * @description Switches the language of the edited texts.
   * @param code Language code.
   */
  switchLang(code: string): void {
    this.lang = code;
    this.cd.markForCheck();
  }

  /**
   * @description Whether a text is missing in a language: the name always (Czech required, the
   *   others show Czech), another text when it is written in some other language.
   * @param field Text field.
   * @param code Language code (the edited one by default).
   */
  isMissing(field: EventTextField, code: string = this.lang): boolean {
    const texts = this.draft.texts[field];
    if (trimText(texts[code]) !== '') return false;
    return field === 'name' || Object.values(texts).some(text => trimText(text) !== '');
  }

  /**
   * @description Number of the texts missing in a language (the number of its tab); the pause
   *   text counts only while the event is paused.
   * @param code Language code.
   */
  missingIn(code: string): number {
    return EVENT_TEXT_FIELDS.filter(field => (field !== 'pause_message' || this.draft.status === 'paused') && this.isMissing(field, code)).length;
  }

  /**
   * @description Placeholder of a text in another language than Czech: the Czech text (what the
   *   visitors see while it is empty), otherwise the placeholder of the field.
   * @param field Text field.
   * @param fallback Placeholder of the field (Czech / no Czech text).
   */
  placeholderOf(field: EventTextField, fallback = ''): string {
    if (this.lang === PRIMARY_LANG) return fallback;
    return trimText(this.draft.texts[field][PRIMARY_LANG]) || fallback;
  }

  /** @description Loads the event and puts it into the form. */
  load(): void {
    if (!Number.isInteger(this.eventId) || this.eventId <= 0) {
      this.loading = false;
      this.notFound = true;
      return;
    }
    this.loading = true;
    this.dataHandler.getQuietly<BookingEvent>(`booking/events/${this.eventId}`).subscribe({
      next: event => {
        this.loading = false;
        if (!event?.id) {
          this.notFound = true;
        } else {
          this.applyEvent(event);
        }
        this.cd.markForCheck();
      },
      error: (error: HttpErrorResponse) => {
        this.loading = false;
        if (error?.status === 404) {
          this.notFound = true;
        } else {
          this.dataHandler.reportError(error);
        }
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description Puts a stored event into the form (after loading and after saving).
   * @param event Event of the API.
   */
  private applyEvent(event: BookingEvent): void {
    const notice = splitSpan(event.min_notice_minutes);
    const cancel = splitSpan(event.cancel_notice_minutes);
    this.event = event;
    this.draft = {
      texts: EventDetailComponent.textsOf(event),
      slug: event.slug ?? '',
      visibility: event.visibility ?? 'public',
      status: event.status ?? 'active',
      mode: event.mode ?? 'slots',
      capacity: event.capacity ?? 1,
      capacity_unit: event.capacity_unit ?? 'reservations',
      max_persons: event.max_persons ?? null,
      slot_step_minutes: event.slot_step_minutes ?? null,
      durations: (event.durations ?? []).join(', '),
      notice_value: notice.value,
      notice_unit: notice.unit,
      max_days_ahead: event.max_days_ahead ?? 60,
      allow_client_cancel: !!event.allow_client_cancel,
      cancel_value: cancel.value,
      cancel_unit: cancel.unit,
      // a limit switched off keeps a suggested number for switching it on
      limit_email: (event.max_active_per_email ?? 0) > 0,
      max_active_per_email: (event.max_active_per_email ?? 0) > 0 ? event.max_active_per_email : EventDetailComponent.EMAIL_LIMIT_SUGGESTED,
      limit_ip: (event.max_active_per_ip ?? 0) > 0,
      max_active_per_ip: (event.max_active_per_ip ?? 0) > 0 ? event.max_active_per_ip! : EventDetailComponent.IP_LIMIT_SUGGESTED,
      field_phone: event.field_phone ?? 'optional',
      field_note: event.field_note ?? 'optional',
      note_health_warning: !!event.note_health_warning,
    };
    this.rules = (event.rules ?? []).map(rule => ({ ...rule }));
    this.exceptions = (event.exceptions ?? []).map(exception => ({
      ...exception, note: exception.note ?? '', rules: (exception.rules ?? []).map(rule => ({ ...rule })),
    }));
    this.exceptionAdders = this.exceptions.map(() => this.newAdder());
    this.errors = {};
    this.savedPayload = JSON.stringify(this.payload());
  }

  /** Number offered when the limit per e-mail is switched on. */
  static readonly EMAIL_LIMIT_SUGGESTED = 2;
  /** Number offered when the limit per IP is switched on (higher - shared networks). */
  static readonly IP_LIMIT_SUGGESTED = 3;

  /**
   * @description The texts of an event per language (the Czech copy when an older answer has no
   *   texts per language).
   * @param event Event of the API.
   */
  private static textsOf(event: BookingEvent): Record<EventTextField, Record<string, string>> {
    const texts = {} as Record<EventTextField, Record<string, string>>;
    for (const field of EVENT_TEXT_FIELDS) {
      const stored = event[`${field}_i18n`] ?? {};
      const czech = event[field];
      texts[field] = Object.keys(stored).length || !czech ? { ...stored } : { [PRIMARY_LANG]: czech };
    }
    return texts;
  }

  /** @returns Empty texts of every field. */
  private static emptyTexts(): Record<EventTextField, Record<string, string>> {
    return { name: {}, description: {}, location: {}, pause_message: {}, confirmation_note: {} };
  }

  /** @returns An empty form (before loading). */
  private static emptyDraft(): EventDraft {
    return {
      texts: EventDetailComponent.emptyTexts(), slug: '', visibility: 'public', status: 'active',
      mode: 'slots', capacity: 1, capacity_unit: 'reservations', max_persons: null, slot_step_minutes: null, durations: '',
      notice_value: 1, notice_unit: 'hours', max_days_ahead: 60, allow_client_cancel: false, cancel_value: 1, cancel_unit: 'days',
      limit_email: true, max_active_per_email: 2, limit_ip: false, max_active_per_ip: 3, field_phone: 'optional', field_note: 'optional', note_health_warning: false,
    };
  }

  /** @returns A new adder of the own times of an exception (the values of the generator). */
  private newAdder(): ExceptionAdder {
    return { from: this.generator.from, to: this.generator.to, midnight: this.generator.midnight, length: this.generator.length };
  }

  // ── State of the form ──────────────────────────────────────────────────────

  /** Unsaved changes. */
  get isDirty(): boolean {
    return !!this.event && JSON.stringify(this.payload()) !== this.savedPayload;
  }

  /** The slot mode (start + length) - otherwise the duration mode (opening hours). */
  get isSlots(): boolean {
    return this.draft.mode === 'slots';
  }

  /**
   * @description The weekly times of one day, in the order of their start.
   * @param weekday ISO day (1 = Monday).
   */
  rulesOf(weekday: number): BookingRule[] {
    return this.rules.filter(rule => rule.weekday === weekday).sort(EventDetailComponent.byStart);
  }

  /**
   * @description Text of one time: "09:00 · 1 h" (slot) or "09:00–17:00" (opening hours).
   * @param rule A rule of a day or of an exception.
   */
  ruleLabel(rule: BookingExceptionRule): string {
    if (this.isSlots) {
      return `${rule.start_time} · ${this.lengthLabel(rule.duration_minutes ?? 0)}`;
    }
    return `${rule.start_time}–${rule.end_time ?? ''}`;
  }

  /**
   * @description A length for people ("1 h 30 min").
   * @param minutes The length.
   */
  lengthLabel(minutes: number): string {
    return formatLength(minutes, { h: this.t('length_hours'), min: this.t('length_minutes') });
  }

  /**
   * @description Name of a day of the week.
   * @param weekday ISO day.
   */
  weekdayLabel(weekday: number): string {
    return this.t(`weekday_${weekday}`);
  }

  /** Number of the weekly times. */
  get rulesCount(): number {
    return this.rules.length;
  }

  // ── Mode and weekly times ─────────────────────────────────────────────────

  /**
   * @description Another mode: the times of the old mode do not fit it - with times it asks first
   *   and then removes them (the own times of the exceptions too). The duration mode gets a step
   *   and a length of stay to start with.
   * @param mode The new mode.
   */
  async changeMode(mode: BookingMode): Promise<void> {
    if (mode === this.draft.mode) return;
    const timed = this.rules.length + this.exceptions.filter(exception => !exception.closed && exception.rules.length > 0).length;
    if (timed > 0 && !(await this.confirm.open(this.t('mode_change_title'), this.t('mode_change_message'), {
      confirm: this.t('mode_change_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) {
      this.cd.markForCheck();
      return;
    }
    this.draft = { ...this.draft, mode };
    this.rules = [];
    this.exceptions = this.exceptions.map(exception => ({ ...exception, rules: [] }));
    if (mode === 'duration') {
      this.draft.slot_step_minutes ??= 30;
      if (!this.draft.durations.trim()) this.draft.durations = '60';
    }
    this.cd.markForCheck();
  }

  /**
   * @description The times the generator gives for one day: slots from–to every N minutes with
   *   their length, or one opening interval from–to.
   * @returns The times (without the weekday), [] for invalid values.
   */
  generatedTimes(): BookingExceptionRule[] {
    const { from, every, length } = this.generator;
    const to = this.generator.midnight ? '24:00' : this.generator.to;
    if (this.isSlots) {
      return generateStarts(from, to, Number(every), Number(length)).map(start => ({ start_time: start, duration_minutes: Number(length) }));
    }
    const start = minutesOf(from);
    const end = minutesOf(to);
    return Number.isFinite(start) && Number.isFinite(end) && end > start && start < 1440 ? [{ start_time: from, end_time: to }] : [];
  }

  /** Days chosen in the generator. */
  get generatorDays(): number[] {
    return WEEKDAYS.filter(day => this.generator.days[day]);
  }

  /**
   * @description Adds the times of the generator to the chosen days (a time already there is not
   *   added twice).
   */
  addGenerated(): void {
    const times = this.generatedTimes();
    const days = this.generatorDays;
    if (times.length === 0 || days.length === 0) {
      this.errors = { ...this.errors, generator: this.t(days.length === 0 ? 'error_generator_days' : 'error_generator_times') };
      return;
    }
    const { generator: _done, ...rest } = this.errors;
    this.errors = rest;
    for (const day of days) {
      for (const time of times) {
        if (!this.rules.some(rule => rule.weekday === day && EventDetailComponent.sameTime(rule, time))) {
          this.rules.push({ weekday: day, ...time });
        }
      }
    }
    this.rules = [...this.rules];
  }

  /**
   * @description Removes one weekly time.
   * @param rule The time.
   */
  removeRule(rule: BookingRule): void {
    this.rules = this.rules.filter(item => item !== rule);
  }

  /**
   * @description Removes all times of one day.
   * @param weekday ISO day.
   */
  clearDay(weekday: number): void {
    this.rules = this.rules.filter(rule => rule.weekday !== weekday);
  }

  /**
   * @description Copies the times of one day to all other days of the generator selection.
   * @param weekday ISO day whose times are copied.
   */
  copyDay(weekday: number): void {
    const times = this.rulesOf(weekday);
    for (const day of this.generatorDays.filter(day => day !== weekday)) {
      this.rules = this.rules.filter(rule => rule.weekday !== day);
      this.rules.push(...times.map(time => ({ ...time, weekday: day })));
    }
    this.rules = [...this.rules];
  }

  // ── Exceptions ─────────────────────────────────────────────────────────────

  /**
   * @description Adds an exception on the chosen date (closed to start with); a date that has
   *   one already is not added twice.
   */
  addException(): void {
    const date = this.newExceptionDate;
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) {
      this.errors = { ...this.errors, new_exception: this.t('error_exception_date') };
      return;
    }
    if (this.exceptions.some(exception => exception.date === date)) {
      this.errors = { ...this.errors, new_exception: this.t('error_exception_duplicate') };
      return;
    }
    const { new_exception: _done, ...rest } = this.errors;
    this.errors = rest;
    const list = [...this.exceptions, { date, closed: true, rules: [], note: '' }];
    const adders = [...this.exceptionAdders, this.newAdder()];
    const order = list.map((_, i) => i).sort((a, b) => list[a].date.localeCompare(list[b].date));
    this.exceptions = order.map(i => list[i]);
    this.exceptionAdders = order.map(i => adders[i]);
  }

  /**
   * @description Removes an exception.
   * @param index Its place in the list.
   */
  removeException(index: number): void {
    this.exceptions = this.exceptions.filter((_, i) => i !== index);
    this.exceptionAdders = this.exceptionAdders.filter((_, i) => i !== index);
  }

  /**
   * @description Adds an own time to an exception (its adder: from + length, or from–to).
   * @param index Place of the exception.
   */
  addExceptionTime(index: number): void {
    const exception = this.exceptions[index];
    const adder = this.exceptionAdders[index];
    const to = adder.midnight ? '24:00' : adder.to;
    const start = minutesOf(adder.from);
    const end = minutesOf(to);
    const time: BookingExceptionRule | null = this.isSlots
      ? (Number.isFinite(start) && start < 1440 && Number(adder.length) >= 5 ? { start_time: adder.from, duration_minutes: Number(adder.length) } : null)
      : (Number.isFinite(start) && Number.isFinite(end) && end > start && start < 1440 ? { start_time: adder.from, end_time: to } : null);
    if (!time) {
      this.errors = { ...this.errors, [`exception_${index}`]: this.t('error_exception_time') };
      return;
    }
    const { [`exception_${index}`]: _done, ...rest } = this.errors;
    this.errors = rest;
    if (!exception.rules.some(rule => EventDetailComponent.sameTime(rule, time))) {
      exception.rules = [...exception.rules, time].sort(EventDetailComponent.byStart);
    }
    exception.closed = false;
    this.exceptions = [...this.exceptions];
  }

  /**
   * @description Removes an own time of an exception.
   * @param index Place of the exception.
   * @param rule The time.
   */
  removeExceptionTime(index: number, rule: BookingExceptionRule): void {
    const exception = this.exceptions[index];
    exception.rules = exception.rules.filter(item => item !== rule);
    this.exceptions = [...this.exceptions];
  }

  /**
   * @description A readable date of an exception ("po 24. 12. 2026").
   * @param date "YYYY-MM-DD".
   */
  exceptionDateLabel(date: string): string {
    const [year, month, day] = date.split('-').map(Number);
    return new Intl.DateTimeFormat(this.i18n.getDateLocale(), { weekday: 'short', day: 'numeric', month: 'numeric', year: 'numeric' })
      .format(new Date(year, month - 1, day));
  }

  /** Number of the exceptions of past days (folded away). */
  get pastExceptionsCount(): number {
    return this.exceptions.filter(exception => this.isPastException(exception.date)).length;
  }

  /**
   * @description Whether an exception is shown: the coming ones always, the past ones after
   *   "show older" (B24).
   * @param date "YYYY-MM-DD".
   */
  showsException(date: string): boolean {
    return this.showPastExceptions || !this.isPastException(date);
  }

  /**
   * @description Enter in a field of the generator adds the times (instead of saving the whole
   *   event - B28).
   * @param event The key event.
   */
  onGeneratorEnter(event: Event): void {
    event.preventDefault();
    this.addGenerated();
  }

  /**
   * @description Whether an exception lies in the past (shown dimmed - it changes nothing).
   * @param date "YYYY-MM-DD".
   */
  isPastException(date: string): boolean {
    return date < localDay();
  }

  // ── Links ─────────────────────────────────────────────────────────────────

  /** The user may open the reservations (the link of the header). */
  get canSeeReservations(): boolean {
    return this.permissions.hasPermission('booking-reservations-view');
  }

  /** Address of the page of the event for the visitors: the public one, else the secret link. */
  get visitorUrl(): string | null {
    return this.event?.public_url || this.event?.link_url || null;
  }

  /**
   * @description Copies a link of the event into the clipboard.
   * @param which The public address or the secret link.
   */
  copyLink(which: 'public' | 'link'): void {
    const url = which === 'public' ? this.event?.public_url : this.event?.link_url;
    if (!url) return;
    const done = () => {
      this.copied = which;
      this.cd.markForCheck();
      setTimeout(() => { this.copied = null; this.cd.markForCheck(); }, 2000);
    };
    const copying = navigator.clipboard?.writeText(url);
    if (copying) {
      copying.then(done, () => this.alert.open(this.i18n.getValue('shared.error'), this.t('copy_failed'), 'danger'));
    } else {
      this.alert.open(this.i18n.getValue('shared.error'), this.t('copy_failed'), 'danger');
    }
  }

  /**
   * @description A new secret link after a question - the old one stops working at once (the
   *   unsaved changes of the form stay).
   */
  async regenerateLink(): Promise<void> {
    if (!(await this.confirm.open(this.t('link_new_title'), this.t('link_new_message'), {
      confirm: this.t('link_new_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) return;
    this.dataHandler.post<BookingEvent>(`booking/events/${this.eventId}/link`, {}).subscribe({
      next: event => {
        if (this.event && event?.link_url) this.event = { ...this.event, link_url: event.link_url };
        this.alert.open(this.i18n.getValue('shared.success'), this.t('link_new_done'), 'success');
        this.cd.markForCheck();
      },
      error: () => { /* shown by the data handler */ },
    });
  }

  // ── Checking and saving ──────────────────────────────────────────────────

  /**
   * @description The values for the API (all fields with the weekly times and the exceptions -
   *   saved as one whole).
   */
  payload(): Record<string, unknown> {
    const d = this.draft;
    const slots = this.isSlots;
    const rule = (r: BookingExceptionRule) => slots
      ? { start_time: r.start_time, duration_minutes: r.duration_minutes ?? null }
      : { start_time: r.start_time, end_time: r.end_time ?? null };
    return {
      ...EventDetailComponent.textsPayload(d.texts),
      slug: d.slug.trim(),
      visibility: d.visibility,
      status: d.status,
      mode: d.mode,
      capacity: EventDetailComponent.whole(d.capacity),
      capacity_unit: d.capacity_unit,
      max_persons: d.capacity_unit === 'persons' ? EventDetailComponent.whole(d.max_persons) : null,
      slot_step_minutes: slots ? null : EventDetailComponent.whole(d.slot_step_minutes),
      durations: slots ? [] : (parseDurations(d.durations) ?? []),
      min_notice_minutes: joinSpan(d.notice_value, d.notice_unit),
      max_days_ahead: EventDetailComponent.whole(d.max_days_ahead),
      allow_client_cancel: d.allow_client_cancel,
      cancel_notice_minutes: joinSpan(d.cancel_value, d.cancel_unit),
      max_active_per_email: d.limit_email ? EventDetailComponent.whole(d.max_active_per_email) : 0,
      max_active_per_ip: d.limit_ip ? EventDetailComponent.whole(d.max_active_per_ip) : 0,
      field_phone: d.field_phone,
      field_note: d.field_note,
      note_health_warning: d.field_note !== 'hidden' && d.note_health_warning,
      rules: [...this.rules].sort((a, b) => a.weekday - b.weekday || EventDetailComponent.byStart(a, b))
        .map(r => ({ weekday: r.weekday, ...rule(r) })),
      exceptions: this.exceptions.map(e => ({
        date: e.date, closed: e.closed, note: (e.note ?? '').trim() || null, rules: e.closed ? [] : e.rules.map(rule),
      })),
    };
  }

  /**
   * @description The texts for the API: `<field>_i18n` with the filled texts only (trimmed).
   * @param texts Texts of the form.
   */
  private static textsPayload(texts: Record<EventTextField, Record<string, string>>): Record<string, Record<string, string>> {
    const payload: Record<string, Record<string, string>> = {};
    for (const field of EVENT_TEXT_FIELDS) {
      payload[`${field}_i18n`] = filledTexts(texts[field]);
    }
    return payload;
  }

  /**
   * @description Checks the form (the rules of the API) and returns the mistakes by field.
   * @returns Field → text; empty = all right.
   */
  validate(): Record<string, string> {
    const d = this.draft;
    const p = this.payload();
    const errors: Record<string, string> = {};
    const between = (value: unknown, min: number, max: number) => typeof value === 'number' && Number.isInteger(value) && value >= min && value <= max;
    if (!trimText(d.texts.name[PRIMARY_LANG])) errors['name'] = this.t('error_name');
    if (!SLUG_PATTERN.test(d.slug.trim()) || TOKEN_PATTERN.test(d.slug.trim()) || d.slug.trim().length > 80) errors['slug'] = this.t('error_slug');
    if (!between(p['capacity'], 1, 1000)) errors['capacity'] = this.t('error_capacity');
    if (d.capacity_unit === 'persons' && p['max_persons'] !== null) {
      if (!between(p['max_persons'], 1, 100)) errors['max_persons'] = this.t('error_max_persons');
      else if ((p['max_persons'] as number) > (p['capacity'] as number)) errors['max_persons'] = this.t('error_max_persons_capacity');
    }
    if (!this.isSlots) {
      if (!between(p['slot_step_minutes'], 5, 240)) errors['slot_step_minutes'] = this.t('error_step');
      const durations = parseDurations(d.durations);
      if (!durations || durations.length === 0 || durations.length > 10 || durations.some(m => m > 1440)) errors['durations'] = this.t('error_durations');
    }
    if (!between(p['min_notice_minutes'], 0, 43200)) errors['notice'] = this.t('error_notice');
    if (!between(p['max_days_ahead'], 1, 730)) errors['max_days_ahead'] = this.t('error_days_ahead');
    if (d.allow_client_cancel && !between(p['cancel_notice_minutes'], 0, 43200)) errors['cancel'] = this.t('error_notice');
    if (d.limit_email && !between(p['max_active_per_email'], 1, 100)) errors['max_active_per_email'] = this.t('error_per_limit');
    if (d.limit_ip && !between(p['max_active_per_ip'], 1, 100)) errors['max_active_per_ip'] = this.t('error_per_limit');
    this.exceptions.forEach((exception, index) => {
      if (!exception.closed && exception.rules.length === 0) errors[`exception_${index}`] = this.t('error_exception_empty');
    });
    return errors;
  }

  /**
   * @description Saves the whole form: checks it first (mistakes at their fields), then PUT; the
   *   answer of the API is the new saved state. An address taken by another event is shown at its
   *   field, other refusals by the standard error dialog.
   */
  save(): void {
    if (this.saving || !this.event) return;
    this.errors = this.validate();
    // a mistake of a folded old exception (e.g. its times removed by a change of the mode) is shown
    if (this.exceptions.some((exception, index) => this.errors[`exception_${index}`] && this.isPastException(exception.date))) {
      this.showPastExceptions = true;
    }
    // the missing name is a Czech text - its field is shown in Czech
    if (this.errors['name']) this.lang = PRIMARY_LANG;
    if (Object.keys(this.errors).length > 0) {
      this.alert.open(this.t('error_title'), this.t('error_message'), 'warning');
      this.cd.markForCheck();
      return;
    }
    this.saving = true;
    this.dataHandler.putQuietly<BookingEvent>(`booking/events/${this.eventId}`, this.payload()).subscribe({
      next: event => {
        this.saving = false;
        this.applyEvent({ ...event, upcoming_count: this.event?.upcoming_count });
        this.dropListCaches();
        this.alert.open(this.i18n.getValue('shared.success'), this.t('saved'), 'success');
        this.cd.markForCheck();
      },
      error: (error: HttpErrorResponse) => {
        this.saving = false;
        if (error?.status === 422 && error.error?.errors?.slug) {
          this.errors = { slug: this.t('error_slug_taken') };
          this.alert.open(this.t('error_title'), this.t('error_slug_taken'), 'warning');
        } else {
          this.dataHandler.reportError(error);
        }
        this.cd.markForCheck();
      },
    });
  }

  /** @description Puts the saved values back into the form (after a question). */
  async discard(): Promise<void> {
    if (!this.event || !this.isDirty) return;
    if (!(await this.confirm.open(this.t('discard_title'), this.t('discard_message'), {
      confirm: this.t('discard_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) return;
    this.applyEvent(this.event);
    this.cd.markForCheck();
  }

  /**
   * @description Deletes the event after a question. An event with upcoming reservations is
   *   refused by the API (BOOKING_HAS_UPCOMING - its text in the error dialog); then the page stays.
   */
  async remove(): Promise<void> {
    if (!this.event) return;
    if (!(await this.confirm.open(this.t('delete_title'), this.t('delete_message').replace('{name}', this.event.name), {
      confirm: this.t('delete_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) return;
    this.dataHandler.delete(`booking/events/${this.eventId}`).subscribe({
      next: () => {
        this.savedPayload = JSON.stringify(this.payload());
        this.dropListCaches();
        this.alert.open(this.i18n.getValue('shared.success'), this.t('deleted'), 'success');
        this.router.navigate(['/admin/booking/events']);
      },
      error: () => { /* shown by the data handler (BOOKING_HAS_UPCOMING has its own text) */ },
    });
  }

  /**
   * @description Drops the cached pages of the lists the event is shown in: the events (name,
   *   state, visibility …; a deleted event must not come back on Back) and the reservations (the
   *   column Událost; a deleted event takes its past reservations with it) - their next opening
   *   loads fresh rows.
   */
  private dropListCaches(): void {
    this.tables.invalidateEndpoint('booking/events');
    this.tables.invalidateEndpoint('booking/reservations');
  }

  /** @description Back to the list of the events (asks about unsaved changes - the route guard). */
  goBack(): void {
    this.router.navigate(['/admin/booking/events']);
  }

  /**
   * @description Leaving the page (the route guard): with unsaved changes asks first.
   * @returns true = leave; a promise of the answer of the question.
   */
  confirmLeave(): boolean | Promise<boolean> {
    if (!this.isDirty) return true;
    return this.confirm.open(this.t('leave_title'), this.t('leave_message'), {
      confirm: this.t('leave_confirm'), cancel: this.t('leave_stay'),
    });
  }

  /**
   * @description Closing / reloading the browser tab with unsaved changes - the browser asks.
   * @param event The beforeunload event.
   */
  @HostListener('window:beforeunload', ['$event'])
  onBeforeUnload(event: BeforeUnloadEvent): void {
    if (this.isDirty) event.preventDefault();
  }

  /**
   * @description A whole number of a field (null for an empty or invalid field - the check
   *   names it).
   * @param value Value of a number field.
   */
  private static whole(value: number | string | null | undefined): number | null {
    if (value === null || value === undefined || value === '') return null;
    const number = Number(value);
    return Number.isFinite(number) ? number : null;
  }

  /** Order of times by their start (then the end / length). */
  private static byStart(a: BookingExceptionRule, b: BookingExceptionRule): number {
    return a.start_time.localeCompare(b.start_time)
      || String(a.end_time ?? '').localeCompare(String(b.end_time ?? ''))
      || (a.duration_minutes ?? 0) - (b.duration_minutes ?? 0);
  }

  /** Whether two times are the same (start and end / length). */
  private static sameTime(a: BookingExceptionRule, b: BookingExceptionRule): boolean {
    return a.start_time === b.start_time && (a.end_time ?? null) === (b.end_time ?? null)
      && (a.duration_minutes ?? null) === (b.duration_minutes ?? null);
  }
}
