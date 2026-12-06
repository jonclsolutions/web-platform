/**
 * @file booking.models.ts
 * @path src/app/apps/booking/admin/booking.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shapes of the API of JS Rezervace for the administration (events with their rules
 *   and exceptions, reservations, free times) and the small helpers of the pages: the time of a
 *   reservation for people (in the zone of the browser), the tones of the states, the times of the
 *   rules ("HH:MM" ↔ minutes) and the generator of slots.
 * @dependencies none
 */

import type { BadgeTones } from '../../../admin/components/builders/badge-tones';

/** Mode of an event: fixed slots, or a free start with a length of stay. */
export type BookingMode = 'slots' | 'duration';
/** State of an event. */
export type BookingEventStatus = 'active' | 'paused' | 'archived';
/** How a form field of an event is asked. */
export type BookingFieldState = 'required' | 'optional' | 'hidden';
/** State of a reservation. */
export type ReservationStatus = 'confirmed' | 'attended' | 'no_show' | 'cancelled_client' | 'cancelled_admin';

/** One weekly rule: a slot (start + length) or an opening interval (from–to). */
export interface BookingRule {
  weekday: number;
  start_time: string;
  end_time?: string | null;
  duration_minutes?: number | null;
}

/** The times of one exception (a rule without the weekday). */
export type BookingExceptionRule = Omit<BookingRule, 'weekday'>;

/** An exception on one date: closed, or own times. */
export interface BookingException {
  date: string;
  closed: boolean;
  rules: BookingExceptionRule[];
  note?: string | null;
}

/** A reservation event of the API (booking/events). */
export interface BookingEvent {
  id: number;
  name: string;
  description: string | null;
  location: string | null;
  slug: string;
  visibility: 'public' | 'link';
  status: BookingEventStatus;
  pause_message: string | null;
  mode: BookingMode;
  capacity: number;
  capacity_unit: 'reservations' | 'persons';
  max_persons: number | null;
  slot_step_minutes: number | null;
  durations: number[];
  min_notice_minutes: number;
  max_days_ahead: number;
  allow_client_cancel: boolean;
  cancel_notice_minutes: number;
  max_active_per_email: number;
  /** Most future public reservations from one IP address (0 = off). */
  max_active_per_ip?: number;
  field_phone: BookingFieldState;
  field_note: BookingFieldState;
  note_health_warning: boolean;
  confirmation_note: string | null;
  /** Texts for the visitors per language (the fields above are their Czech copies). */
  name_i18n?: Record<string, string>;
  description_i18n?: Record<string, string>;
  location_i18n?: Record<string, string>;
  pause_message_i18n?: Record<string, string>;
  confirmation_note_i18n?: Record<string, string>;
  public_url: string | null;
  link_url: string;
  upcoming_count?: number;
  rules?: BookingRule[];
  exceptions?: BookingException[];
}

/** One free / taken time of a day (Availability of the API). */
export interface BookingSlot {
  start: string;
  end: string;
  starts_at: string;
  ends_at: string;
  available: number;
  free: boolean;
}

/** One day of the free times. */
export interface BookingDay {
  date: string;
  slots: BookingSlot[];
}

/** A reservation of the API (booking/reservations). */
export interface BookingReservation {
  id: number;
  event_id: number;
  event?: { id: number; name: string; capacity_unit: string };
  starts_at: string;
  ends_at: string;
  persons: number;
  name: string;
  email: string;
  phone: string | null;
  note: string | null;
  status: ReservationStatus;
  source: 'public' | 'admin';
  /** Language of the visitor (his e-mails and the cancel link). */
  lang?: string;
  cancelled_at: string | null;
  cancel_reason: string | null;
  admin_note: string | null;
  outside_schedule: boolean;
  /** When the retention erased the personal data (null = not anonymised). */
  anonymized_at?: string | null;
  [key: string]: unknown;
}

/** Days of the week, ISO numbers (1 = Monday). */
export const WEEKDAYS: readonly number[] = [1, 2, 3, 4, 5, 6, 7];

/** States of a reservation that are cancelled. */
export const CANCELLED_STATES: readonly ReservationStatus[] = ['cancelled_client', 'cancelled_admin'];

/** Tones of the states of a reservation (the "outside the schedule" state is a warning). */
export const RESERVATION_TONES: BadgeTones = {
  confirmed: 'info', confirmed_outside: 'warning', attended: 'success', no_show: 'danger',
  cancelled_client: 'neutral', cancelled_admin: 'neutral',
};

/** Tones of the states of an event. */
export const EVENT_TONES: BadgeTones = { active: 'success', paused: 'warning', archived: 'neutral' };

/**
 * @description Whether a reservation is cancelled.
 * @param reservation A reservation (or a row of the list).
 * @returns true for both cancelled states.
 */
/**
 * @description A text of a form trimmed ('' for anything that is not a string - an emptied field).
 * @param value Value of the field.
 * @returns The trimmed text.
 */
export function trimText(value: unknown): string {
  return typeof value === 'string' ? value.trim() : '';
}

/**
 * @description The filled texts per language (trimmed, the empty ones left out).
 * @param texts Text per language.
 * @returns Language → text.
 */
export function filledTexts(texts: Record<string, unknown>): Record<string, string> {
  return Object.fromEntries(Object.entries(texts).map(([code, text]) => [code, trimText(text)] as const).filter(([, text]) => text !== ''));
}

/**
 * @description The languages of an answer of `languages/<module>` (only entries with a code); an
 *   answer that is no list or an empty one gives the fallback.
 * @param answer The answer.
 * @param fallback Languages without a usable answer.
 * @returns The languages.
 */
export function languagesOf<T extends { code: string }>(answer: unknown, fallback: T[]): T[] {
  const list = Array.isArray(answer) ? (answer as T[]).filter(language => !!language?.code) : [];
  return list.length ? list : fallback;
}

export function isCancelled(reservation: { status?: string } | null | undefined): boolean {
  return CANCELLED_STATES.includes(reservation?.status as ReservationStatus);
}

/**
 * @description Whether a reservation can be cancelled: confirmed and not begun yet (the API
 *   refuses the others - audit 2026-12-04 B5).
 * @param reservation A reservation (or a row of the list).
 * @param now The moment (tests).
 * @returns true for an upcoming confirmed reservation.
 */
export function isCancellable(reservation: { status?: string; starts_at?: string } | null | undefined, now: number = Date.now()): boolean {
  return reservation?.status === 'confirmed' && !!reservation.starts_at && new Date(reservation.starts_at).getTime() > now;
}

/**
 * @description The time of a reservation for people in the zone of the browser:
 *   "po 7. 12. 2026 9:00–10:00" (an end on another day carries its date).
 * @param startIso Start (ISO).
 * @param endIso End (ISO).
 * @param locale Locale of the administration (cs-CZ / en-US).
 * @returns The text, '' for a missing start.
 */
export function formatWhen(startIso: string | null | undefined, endIso: string | null | undefined, locale: string): string {
  if (!startIso) return '';
  const start = new Date(startIso);
  const end = endIso ? new Date(endIso) : null;
  const day = new Intl.DateTimeFormat(locale, { weekday: 'short', day: 'numeric', month: 'numeric', year: 'numeric' }).format(start);
  const time = new Intl.DateTimeFormat(locale, { hour: 'numeric', minute: '2-digit' });
  if (!end) return `${day} ${time.format(start)}`;
  const sameDay = start.toDateString() === end.toDateString();
  const endText = sameDay ? time.format(end) : `${new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'numeric', year: 'numeric' }).format(end)} ${time.format(end)}`;
  return `${day} ${time.format(start)}–${endText}`;
}

/**
 * @description Minutes of a time "HH:MM" ("24:00" = 1440).
 * @param time The time.
 * @returns Minutes after midnight, NaN for an invalid text.
 */
export function minutesOf(time: string | null | undefined): number {
  const match = /^(\d{1,2}):(\d{2})$/.exec(time ?? '');
  if (!match) return NaN;
  const hours = Number(match[1]);
  const minutes = Number(match[2]);
  if (minutes > 59 || hours > 24 || (hours === 24 && minutes > 0)) return NaN;
  return hours * 60 + minutes;
}

/**
 * @description A time "HH:MM" of minutes after midnight (1440 = "24:00").
 * @param minutes Minutes 0–1440.
 * @returns The time.
 */
export function timeOf(minutes: number): string {
  const hours = Math.floor(minutes / 60);
  return `${String(hours).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
}

/**
 * @description The starts of slots from–to every `every` minutes so that a slot of `length` ends
 *   by `to` (the generator of the slots of the event detail).
 * @param from First start "HH:MM".
 * @param to The end of the last slot "HH:MM" ("24:00" allowed).
 * @param every Minutes between the starts (≥ 5).
 * @param length Length of a slot (≥ 5).
 * @returns The starts, [] for invalid values; at most 288 (every 5 minutes of a day).
 */
export function generateStarts(from: string, to: string, every: number, length: number): string[] {
  const first = minutesOf(from);
  const last = minutesOf(to);
  if (!Number.isFinite(first) || !Number.isFinite(last) || !(every >= 5) || !(length >= 5)) return [];
  const starts: string[] = [];
  for (let at = first; at + length <= last && starts.length < 288; at += every) {
    starts.push(timeOf(at));
  }
  return starts;
}

/** Unit of a time span in the forms of the administration (a number + a unit). */
export type SpanUnit = 'minutes' | 'hours' | 'days';

/** Minutes of one unit. */
export const SPAN_UNIT_MINUTES: Record<SpanUnit, number> = { minutes: 1, hours: 60, days: 1440 };

/**
 * @description A span of minutes as a number with the largest unit that divides it
 *   (1440 → 1 day, 90 → 90 minutes, 0 → 0 hours).
 * @param minutes Minutes (≥ 0).
 * @returns The number and its unit.
 */
export function splitSpan(minutes: number | null | undefined): { value: number; unit: SpanUnit } {
  const total = Math.max(0, Math.round(Number(minutes) || 0));
  if (total === 0) return { value: 0, unit: 'hours' };
  if (total % 1440 === 0) return { value: total / 1440, unit: 'days' };
  if (total % 60 === 0) return { value: total / 60, unit: 'hours' };
  return { value: total, unit: 'minutes' };
}

/**
 * @description Minutes of a number with its unit.
 * @param value The number (a decimal allowed: 1.5 hours = 90 minutes).
 * @param unit Its unit.
 * @returns Whole minutes, NaN for a missing / negative number.
 */
export function joinSpan(value: number | string | null | undefined, unit: SpanUnit): number {
  const number = typeof value === 'string' ? Number(value.replace(',', '.')) : Number(value);
  if (value === null || value === undefined || value === '' || !Number.isFinite(number) || number < 0) return NaN;
  return Math.round(number * SPAN_UNIT_MINUTES[unit]);
}

/**
 * @description The lengths of stay of a text "30, 60, 90" (minutes, also ";" or spaces).
 * @param text The text of the field.
 * @returns The unique lengths in ascending order, null when a part is not a whole number ≥ 5.
 */
export function parseDurations(text: string | null | undefined): number[] | null {
  const parts = String(text ?? '').split(/[\s,;]+/).filter(Boolean);
  const values: number[] = [];
  for (const part of parts) {
    if (!/^\d+$/.test(part) || Number(part) < 5) return null;
    values.push(Number(part));
  }
  return [...new Set(values)].sort((a, b) => a - b);
}

/**
 * @description A length for people: "45 min", "2 h", "1 h 30 min".
 * @param minutes The length.
 * @param texts `{h}` and `{min}` patterns of the language ("{n} h", "{n} min").
 * @returns The text.
 */
export function formatLength(minutes: number, texts: { h: string; min: string }): string {
  const hours = Math.floor(minutes / 60);
  const rest = minutes % 60;
  const parts: string[] = [];
  if (hours > 0) parts.push(texts.h.replace('{n}', String(hours)));
  if (rest > 0 || hours === 0) parts.push(texts.min.replace('{n}', String(rest)));
  return parts.join(' ');
}

/**
 * @description Today in the zone of the browser as "YYYY-MM-DD" (or another day `offset` days away).
 * @param offset Days after today.
 * @param now The moment (tests).
 * @returns The day.
 */
export function localDay(offset = 0, now: Date = new Date()): string {
  const day = new Date(now.getFullYear(), now.getMonth(), now.getDate() + offset);
  return `${day.getFullYear()}-${String(day.getMonth() + 1).padStart(2, '0')}-${String(day.getDate()).padStart(2, '0')}`;
}

/**
 * @description A number with its word in the right form of the admin language (audit C4 - never
 *   "1 rezervací"): the text `<path>_<form>` by Intl.PluralRules (one, few, many, other), else
 *   `<path>_other`, else `<path>`; `{count}` / `{n}` replaced.
 * @param i18n Texts of the administration (findValue answers null for a missing text).
 * @param path Path of the text without the form (`booking-events.capacity_persons`).
 * @param count The number.
 * @returns E.g. "1 osoba", "3 osoby", "5 osob".
 */
export function pluralText(i18n: { getValue(path: string): string; findValue(path: string): string | null; getDateLocale(): string }, path: string, count: number): string {
  let form: string;
  try {
    form = new Intl.PluralRules(i18n.getDateLocale()).select(count);
  } catch {
    form = 'other';
  }
  const fill = (text: string) => text.replace(/\{(count|n)\}/g, String(count));
  for (const candidate of [`${path}_${form}`, `${path}_other`]) {
    const text = i18n.findValue(candidate);
    if (text) return fill(text);
  }
  return fill(i18n.getValue(path));
}
