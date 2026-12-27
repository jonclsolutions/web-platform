/**
 * @file booking-public.models.ts
 * @path src/app/apps/booking/public/booking-public.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shapes of the public API of JS Rezervace (`booking/public/…`) and the pure helpers
 *   of its pages: texts with placeholders, dates and times written in the language of the page
 *   and the zone of the reservations (Intl), the month calendar (weeks from Monday), the ranges of
 *   days asked from the API and the translated text of a refused reservation.
 * @dependencies language-url (URL code of a language = its locale), public-form-errors (captcha
 *   and recipient quota of the public form guard).
 */

import { urlCodeOfLanguage } from '../../../shared/utils/language-url';
import { publicFormErrorKey } from '../../../shared/utils/public-form-errors';

/** @description How a contact field of an event is asked for. */
export type BookingFieldState = 'required' | 'optional' | 'hidden';

/** @description Event of the public list (`GET booking/public/events`). */
export interface PublicBookingEventSummary {
  ref: string;
  name: string;
  description: string | null;
  location: string | null;
  accepting: boolean;
}

/** @description One event for its page (`GET booking/public/events/{ref}`). */
export interface PublicBookingEvent extends PublicBookingEventSummary {
  mode: 'slots' | 'duration';
  capacity_unit: 'reservations' | 'persons';
  max_persons: number;
  /** Lengths offered in the mode `duration` (minutes, ascending). */
  durations: number[];
  fields: { phone: BookingFieldState; note: BookingFieldState };
  note_health_warning: boolean;
  allow_client_cancel: boolean;
  /** First and last day that can be booked ("Y-m-d" in the zone of the reservations). */
  first_day: string;
  last_day: string;
  /** Most days one availability request may span. */
  max_range_days: number;
  /** Time zone of the reservations (IANA). */
  zone: string;
  /** Why it does not take reservations: the global pause or the pause of the event. */
  paused: 'all' | 'event' | null;
  /** Slug of a public event (opened by the secret link it is in the list as well); null = link only. */
  public_ref: string | null;
  /** Own text of the pause in the language of the page; null = the default text of the page. */
  pause_message: string | null;
}

/** @description A time of a day (`start`/`end` "H:i" in the zone, `starts_at` UTC ISO). */
export interface PublicBookingSlot {
  start: string;
  end: string;
  starts_at: string;
  ends_at: string;
  /** Places (persons) or reservations still free. */
  available: number;
  /** The time can take the chosen number of persons. */
  free: boolean;
}

/** @description The times of one day. */
export interface PublicBookingDay {
  date: string;
  slots: PublicBookingSlot[];
}

/** @description Free times of a range of days. */
export interface PublicBookingAvailability {
  accepting: boolean;
  days: PublicBookingDay[];
}

/** @description Answer to a new reservation (null after the honeypot of the guard - 204). */
export interface PublicBookingConfirmation {
  event: string;
  location: string | null;
  starts_at: string;
  ends_at: string;
  persons: number;
  cancel_until: string | null;
}

/** @description The reservation of a cancel link. */
export interface PublicBookingCancelInfo {
  event: string;
  location: string | null;
  starts_at: string;
  ends_at: string;
  persons: number;
  state: 'confirmed' | 'cancelled' | 'past';
  can_cancel: boolean;
  cancel_until: string | null;
  zone: string;
}

/** @description Status of the public pages (`GET booking/public/status`). */
export interface PublicBookingStatus {
  is_booking_active: boolean;
  maintenance_message: string | null;
  is_accepting?: boolean;
  pause_message?: string | null;
  /** The copyright line of the footer is shown (switched on Texty rezervací). */
  show_footer_copyright?: boolean;
}

/** @description One cell of the month calendar (null date = a day of the neighbouring month). */
export interface BookingCalendarCell {
  date: string | null;
  day: number;
}

/** @description Pattern of the secret link of an event (32 hex). */
export const BOOKING_LINK_TOKEN = /^[0-9a-f]{32}$/;

/**
 * @description A text with `{name}` placeholders filled in.
 * @param text Text of the translations (a missing one = '').
 * @param params Values of the placeholders.
 * @returns The text.
 */
export function fillText(text: unknown, params: Record<string, string | number> = {}): string {
  const value = typeof text === 'string' ? text : '';
  return value.replace(/\{(\w+)\}/g, (whole, key: string) => (key in params ? String(params[key]) : whole));
}

/**
 * @description Locale of a language of the page for Intl (its URL code - cz → cs); an unknown
 *   tag falls back to English.
 * @param lang Translation code of the page (`cz`, `en`, `pt-br`).
 * @returns Locale tag.
 */
export function localeOf(lang: string): string {
  const code = urlCodeOfLanguage(lang || 'en');
  try {
    return Intl.DateTimeFormat.supportedLocalesOf([code]).length ? code : 'en';
  } catch {
    return 'en';
  }
}

/**
 * @description A time zone Intl knows (a wrong one would throw) - otherwise the zone of the browser.
 * @param zone IANA zone of the API.
 * @returns The zone or undefined.
 */
function safeZone(zone: string): string | undefined {
  try {
    new Intl.DateTimeFormat('en', { timeZone: zone });
    return zone;
  } catch {
    return undefined;
  }
}

/**
 * @description Noon UTC of a day "Y-m-d" (a calendar day without a shift by any zone).
 * @param date "Y-m-d".
 * @returns Date.
 */
function dayDate(date: string): Date {
  const [y, m, d] = date.split('-').map(Number);
  return new Date(Date.UTC(y, m - 1, d, 12));
}

/**
 * @description A calendar day written out ("pondělí 7. prosince").
 * @param date "Y-m-d".
 * @param locale Locale (localeOf).
 * @returns The text.
 */
export function formatDay(date: string, locale: string): string {
  return new Intl.DateTimeFormat(locale, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' }).format(dayDate(date));
}

/**
 * @description A reservation written out in the zone of the reservations: "pondělí 7. prosince
 *   2026, 09:00–10:00" (a reservation over midnight with both days).
 * @param startsAt Start (ISO).
 * @param endsAt End (ISO).
 * @param zone IANA zone.
 * @param locale Locale.
 * @returns The text.
 */
export function formatRange(startsAt: string, endsAt: string, zone: string, locale: string): string {
  const timeZone = safeZone(zone);
  const date = new Intl.DateTimeFormat(locale, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone });
  const time = new Intl.DateTimeFormat(locale, { hour: '2-digit', minute: '2-digit', timeZone });
  const start = new Date(startsAt);
  const end = new Date(endsAt);
  if (date.format(start) === date.format(end)) {
    return `${date.format(start)}, ${time.format(start)}–${time.format(end)}`;
  }
  return `${date.format(start)}, ${time.format(start)} – ${date.format(end)}, ${time.format(end)}`;
}

/**
 * @description A moment written out in the zone ("7. prosince 2026 9:00") - the deadline of
 *   cancelling.
 * @param iso Moment (ISO).
 * @param zone IANA zone.
 * @param locale Locale.
 * @returns The text.
 */
export function formatMoment(iso: string, zone: string, locale: string): string {
  return new Intl.DateTimeFormat(locale, {
    day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: safeZone(zone),
  }).format(new Date(iso));
}

/**
 * @description A length written out ("1 h 30 min").
 * @param minutes Minutes.
 * @param hours Unit of hours (text of the page).
 * @param mins Unit of minutes (text of the page).
 * @returns The text.
 */
export function formatDuration(minutes: number, hours: string, mins: string): string {
  const h = Math.floor(minutes / 60);
  const m = minutes % 60;
  return [h ? `${h} ${hours}` : '', m || !h ? `${m} ${mins}` : ''].filter(Boolean).join(' ');
}

/**
 * @description Month of a day.
 * @param date "Y-m-d".
 * @returns "Y-m".
 */
export function monthOf(date: string): string {
  return date.slice(0, 7);
}

/**
 * @description Another month.
 * @param month "Y-m".
 * @param delta Months to add (negative = back).
 * @returns "Y-m".
 */
export function addMonths(month: string, delta: number): string {
  const [y, m] = month.split('-').map(Number);
  const moved = new Date(Date.UTC(y, m - 1 + delta, 1));
  return `${moved.getUTCFullYear()}-${String(moved.getUTCMonth() + 1).padStart(2, '0')}`;
}

/**
 * @description Number of days of a month.
 * @param month "Y-m".
 * @returns 28–31.
 */
function daysIn(month: string): number {
  const [y, m] = month.split('-').map(Number);
  return new Date(Date.UTC(y, m, 0)).getUTCDate();
}

/**
 * @description Weeks of a month for the calendar - Monday first, the days of the neighbouring
 *   months empty.
 * @param month "Y-m".
 * @returns Weeks of 7 cells.
 */
export function monthGrid(month: string): BookingCalendarCell[][] {
  const [y, m] = month.split('-').map(Number);
  const lead = (new Date(Date.UTC(y, m - 1, 1)).getUTCDay() + 6) % 7;
  const cells: BookingCalendarCell[] = Array.from({ length: lead }, () => ({ date: null, day: 0 }));
  for (let day = 1; day <= daysIn(month); day++) {
    cells.push({ date: `${month}-${String(day).padStart(2, '0')}`, day });
  }
  while (cells.length % 7) {
    cells.push({ date: null, day: 0 });
  }
  const weeks: BookingCalendarCell[][] = [];
  for (let i = 0; i < cells.length; i += 7) {
    weeks.push(cells.slice(i, i + 7));
  }
  return weeks;
}

/**
 * @description Short names of the days of the week, Monday first ("po", "út" …).
 * @param locale Locale.
 * @returns 7 names.
 */
export function weekdayNames(locale: string): string[] {
  const format = new Intl.DateTimeFormat(locale, { weekday: 'short', timeZone: 'UTC' });
  // 1 January 2024 was a Monday
  return Array.from({ length: 7 }, (_, i) => format.format(new Date(Date.UTC(2024, 0, 1 + i, 12))));
}

/**
 * @description Heading of a month ("prosinec 2026").
 * @param month "Y-m".
 * @param locale Locale.
 * @returns The text.
 */
export function monthTitle(month: string, locale: string): string {
  return new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(dayDate(`${month}-01`));
}

/**
 * @description The days of a month that can be booked: the month cut to first–last day.
 * @param month "Y-m".
 * @param firstDay First day that can be booked.
 * @param lastDay Last day that can be booked.
 * @returns [from, to] or null (the month is outside).
 */
export function monthRange(month: string, firstDay: string, lastDay: string): [string, string] | null {
  const from = `${month}-01` < firstDay ? firstDay : `${month}-01`;
  const end = `${month}-${String(daysIn(month)).padStart(2, '0')}`;
  const to = end > lastDay ? lastDay : end;
  return from <= to ? [from, to] : null;
}

/**
 * @description A range of days split into the requests the API allows (at most maxDays days each).
 * @param from First day "Y-m-d".
 * @param to Last day "Y-m-d".
 * @param maxDays Most days of one request (≥ 1).
 * @returns Ranges [from, to].
 */
export function rangeChunks(from: string, to: string, maxDays: number): [string, string][] {
  const step = Math.max(1, Math.floor(maxDays) || 1);
  const day = 86_400_000;
  const end = dayDate(to).getTime();
  const chunks: [string, string][] = [];
  for (let start = dayDate(from).getTime(); start <= end; start += step * day) {
    const last = Math.min(end, start + (step - 1) * day);
    chunks.push([new Date(start).toISOString().slice(0, 10), new Date(last).toISOString().slice(0, 10)]);
  }
  return chunks;
}

/**
 * @description Key (section `errors`) of the text of a refused reservation; `paused` = the event
 *   stopped taking reservations meanwhile (the page shows the pause instead).
 * @param err Error of the request.
 * @returns Key of the text.
 */
export function bookingErrorKey(err: unknown): string {
  const guard = publicFormErrorKey(err);
  if (guard) return guard === 'captcha' ? 'captcha' : 'recipient_limit';
  const failure = err as { status?: number; error?: { error_code?: unknown; errors?: unknown } } | null | undefined;
  const code = failure?.error?.error_code;
  const known: Record<string, string> = {
    SLOT_TAKEN: 'slot_taken', SLOT_INVALID: 'slot_invalid', EMAIL_LIMIT: 'email_limit', IP_LIMIT: 'ip_limit', PAUSED: 'paused',
  };
  if (typeof code === 'string' && known[code]) return known[code];
  if (failure?.status === 0) return 'network';
  if (failure?.status === 429) return 'too_many_requests';
  if (failure?.status === 422 && failure?.error?.errors) return 'check_fields';
  return 'generic';
}
