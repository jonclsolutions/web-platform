/**
 * @file booking.models.spec.ts
 * @path src/app/apps/booking/admin/booking.models.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the helpers of JS Rezervace: cancelled states, the time of a
 *   reservation for people, the times "HH:MM", the generator of slots, the spans with units, the
 *   lengths of stay, the lengths for people and the local day.
 * @dependencies booking.models.ts
 */

import {
  formatLength, formatWhen, generateStarts, isCancellable, isCancelled, joinSpan, localDay, minutesOf, parseDurations, splitSpan, timeOf, filledTexts, languagesOf, trimText,
  pluralText,
} from './booking.models';

describe('booking.models', () => {
  /**
   * @description Both cancelled states are cancelled, the others and nothing are not.
   * @input cancelled_client, cancelled_admin, confirmed, null
   * @output true, true, false, false
   */
  it('knows the cancelled states', () => {
    expect([isCancelled({ status: 'cancelled_client' }), isCancelled({ status: 'cancelled_admin' }), isCancelled({ status: 'confirmed' }), isCancelled(null)])
      .toEqual([true, true, false, false]);
  });

  /**
   * @description Only an upcoming confirmed reservation can be cancelled (B5).
   * @input confirmed future / past; attended future; no start; nothing.
   * @output true, false, false, false, false.
   */
  it('knows the cancellable reservations', () => {
    const now = Date.UTC(2026, 11, 4, 8);
    expect([
      isCancellable({ status: 'confirmed', starts_at: '2026-12-07T08:00:00Z' }, now),
      isCancellable({ status: 'confirmed', starts_at: '2026-12-01T08:00:00Z' }, now),
      isCancellable({ status: 'attended', starts_at: '2026-12-07T08:00:00Z' }, now),
      isCancellable({ status: 'confirmed' }, now),
      isCancellable(null),
    ]).toEqual([true, false, false, false, false]);
  });

  /**
   * @description The time of a reservation: day + from–to; an end on another day carries its date;
   *   no end = only the start; no start = ''.
   * @input 7. 12. 2026 9:00–10:00 local; 23:00 → next day 01:00; no end; no start (en-US)
   * @output the parts of the texts
   */
  it('formats the time of a reservation', () => {
    const start = new Date(2026, 11, 7, 9, 0).toISOString();
    const end = new Date(2026, 11, 7, 10, 0).toISOString();
    const text = formatWhen(start, end, 'en-US');
    expect(text).toContain('12/7/2026');
    expect(text).toMatch(/9:00\s?AM–10:00\s?AM/);
    const night = formatWhen(new Date(2026, 11, 7, 23, 0).toISOString(), new Date(2026, 11, 8, 1, 0).toISOString(), 'en-US');
    expect(night).toContain('12/8/2026');
    expect(formatWhen(start, null, 'en-US')).not.toContain('–');
    expect(formatWhen(null, end, 'en-US')).toBe('');
  });

  /**
   * @description Minutes of "HH:MM" (24:00 allowed) and back; invalid texts are NaN.
   * @input 09:30, 24:00, 24:01, 9:60, abc, null; 570, 1440
   * @output 570, 1440, NaN ×4; "09:30", "24:00"
   */
  it('converts the times', () => {
    expect(minutesOf('09:30')).toBe(570);
    expect(minutesOf('24:00')).toBe(1440);
    for (const bad of ['24:01', '9:60', 'abc', null]) expect(minutesOf(bad)).toBeNaN();
    expect([timeOf(570), timeOf(1440)]).toEqual(['09:30', '24:00']);
  });

  /**
   * @description The generator: starts every N minutes whose slot ends by the end; invalid values
   *   give nothing; at most 288 starts.
   * @input 09:00–12:00 every 60 length 60; every 30 length 60; to 24:00 every 5 length 5; bad
   * @output 3 starts; 5 starts; 288; []
   */
  it('generates the starts of slots', () => {
    expect(generateStarts('09:00', '12:00', 60, 60)).toEqual(['09:00', '10:00', '11:00']);
    expect(generateStarts('09:00', '12:00', 30, 60)).toEqual(['09:00', '09:30', '10:00', '10:30', '11:00']);
    expect(generateStarts('00:00', '24:00', 5, 5).length).toBe(288);
    expect(generateStarts('x', '12:00', 60, 60)).toEqual([]);
    expect(generateStarts('09:00', '12:00', 0, 60)).toEqual([]);
    expect(generateStarts('09:00', '12:00', 60, 4)).toEqual([]);
  });

  /**
   * @description Spans: the largest unit that divides; back with decimals and commas; invalid NaN.
   * @input 0, 1440, 120, 90, null; 1.5 hours, "1,5" hours, 2 days, -1, '', null
   * @output 0 h, 1 day, 2 h, 90 min, 0 h; 90, 90, 2880, NaN ×3
   */
  it('splits and joins spans', () => {
    expect([splitSpan(0), splitSpan(1440), splitSpan(120), splitSpan(90), splitSpan(null)]).toEqual([
      { value: 0, unit: 'hours' }, { value: 1, unit: 'days' }, { value: 2, unit: 'hours' }, { value: 90, unit: 'minutes' }, { value: 0, unit: 'hours' },
    ]);
    expect([joinSpan(1.5, 'hours'), joinSpan('1,5', 'hours'), joinSpan(2, 'days')]).toEqual([90, 90, 2880]);
    for (const bad of [-1, '', null]) expect(joinSpan(bad as any, 'minutes')).toBeNaN();
  });

  /**
   * @description Lengths of stay of a text: unique and sorted; a bad part refuses the whole text.
   * @input "90, 60;60 120"; ""; "60, x"; "3"
   * @output [60, 90, 120]; []; null; null
   */
  it('parses the lengths of stay', () => {
    expect(parseDurations('90, 60;60 120')).toEqual([60, 90, 120]);
    expect(parseDurations('')).toEqual([]);
    expect(parseDurations('60, x')).toBeNull();
    expect(parseDurations('3')).toBeNull();
    expect(parseDurations(null)).toEqual([]);
  });

  /**
   * @description Lengths for people: minutes, hours, both.
   * @input 45, 120, 90, 0
   * @output "45 min", "2 h", "1 h 30 min", "0 min"
   */
  it('formats lengths', () => {
    const texts = { h: '{n} h', min: '{n} min' };
    expect([45, 120, 90, 0].map(m => formatLength(m, texts))).toEqual(['45 min', '2 h', '1 h 30 min', '0 min']);
  });

  /**
   * @description The local day with an offset (also over the end of a month).
   * @input 31. 12. 2026 + 0 / + 1
   * @output 2026-12-31, 2027-01-01
   */
  it('gives the local day', () => {
    const now = new Date(2026, 11, 31, 22, 0);
    expect([localDay(0, now), localDay(1, now)]).toEqual(['2026-12-31', '2027-01-01']);
    expect(localDay()).toMatch(/^\d{4}-\d{2}-\d{2}$/);
  });
  /**
   * @description The texts of the forms: trimmed (anything else than a string is empty), the filled
   *   texts per language, the languages of an answer (only entries with a code, a fallback for no
   *   list or an empty one).
   * @input ' a ', null, 5; {cz ' A ', en '', de null}; [{code cz}, {}], {}, [].
   * @output 'a', '', ''; {cz 'A'}; [cz]; fallback ×2.
   */
  it('cleans the texts of the forms', () => {
    expect([trimText(' a '), trimText(null), trimText(5)]).toEqual(['a', '', '']);
    expect(filledTexts({ cz: ' A ', en: '', de: null })).toEqual({ cz: 'A' });
    const fallback = [{ code: 'cz' }];
    expect(languagesOf([{ code: 'cz', name: 'Č' }, {}], fallback)).toEqual([{ code: 'cz', name: 'Č' }] as any);
    expect(languagesOf({}, fallback)).toBe(fallback);
    expect(languagesOf([], fallback)).toBe(fallback);
  });

  /**
   * @description A number with its word in the form of the language: Czech one / few / other
   *   (many - a decimal - falls back to other), English one / other, a missing form falls back to
   *   other, then to the text without a form; a locale the browser rejects counts as other.
   * @input Czech 1, 3, 5, 1.5; English 1, 2; only `_other`; only the base; locale 'x-invalid-!!'.
   * @output '1 osoba', '3 osoby', '5 osob', '1.5 osob'; '1 person', '2 persons'; other; base; other.
   */
  it('writes a number with its word in the right form', () => {
    const texts: Record<string, string> = {
      'a.p_one': '{count} osoba', 'a.p_few': '{count} osoby', 'a.p_other': '{count} osob',
      'b.p_one': '{n} person', 'b.p_other': '{n} persons', 'c.p_other': '{count} x', 'd.p': '{count} base',
    };
    let locale = 'cs-CZ';
    // getValue answers 'Cannot load text' for a missing text like the real service; findValue null
    const i18n = { getValue: (path: string) => texts[path] ?? 'Cannot load text', findValue: (path: string) => texts[path] ?? null, getDateLocale: () => locale };
    expect([1, 3, 5, 1.5].map(n => pluralText(i18n, 'a.p', n))).toEqual(['1 osoba', '3 osoby', '5 osob', '1.5 osob']);
    locale = 'en-US';
    expect([1, 2].map(n => pluralText(i18n, 'b.p', n))).toEqual(['1 person', '2 persons']);
    expect(pluralText(i18n, 'c.p', 1)).toBe('1 x');
    expect(pluralText(i18n, 'd.p', 7)).toBe('7 base');
    locale = 'x-invalid-!!';
    expect(pluralText(i18n, 'a.p', 1)).toBe('1 osob');
  });
});
