/**
 * @file booking-public.models.spec.ts
 * @path src/app/apps/booking/public/booking-public.models.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the helpers of the public reservation pages: placeholders, the locale
 *   of a language, dates and times in the language and the zone of the reservations, lengths, the
 *   month calendar, the ranges of days asked from the API and the keys of the refusals.
 * @dependencies booking-public.models; CaptchaUnavailableError.
 */

import {
  addMonths, bookingErrorKey, fillText, formatDay, formatDuration, formatMoment, formatRange, localeOf, monthGrid, monthOf,
  monthRange, monthTitle, rangeChunks, weekdayNames,
} from './booking-public.models';
import { CaptchaUnavailableError } from '../../../shared/utils/public-form-errors';

describe('booking-public.models', () => {
  /**
   * @description Placeholders are filled, unknown ones kept, a missing text is ''.
   * @input 'Volné časy – {day} {x}' with day; undefined.
   * @output 'Volné časy – pondělí {x}'; ''.
   */
  it('fills the placeholders of a text', () => {
    expect(fillText('Volné časy – {day} {x}', { day: 'pondělí' })).toBe('Volné časy – pondělí {x}');
    expect(fillText('© {year}', { year: 2026 })).toBe('© 2026');
    expect(fillText(undefined)).toBe('');
  });

  /**
   * @description The locale of a language is its URL code; an empty or a broken code is English.
   * @input 'cz', 'en', '', 'x_invalid tag', 'qaa'.
   * @output 'cs', 'en', 'en', 'en', 'en'.
   */
  it('turns a language into a locale', () => {
    expect(localeOf('cz')).toBe('cs');
    expect(localeOf('en')).toBe('en');
    expect(localeOf('')).toBe('en');
    expect(localeOf('x_invalid tag')).toBe('en');
    // a valid tag no locale data exists for (private use)
    expect(localeOf('qaa')).toBe('en');
  });

  /**
   * @description Days and times are written in the language, in the zone of the reservations; a
   *   reservation over midnight has both days; a wrong zone falls back to the zone of the browser.
   * @input 2026-12-07 cs; 08:00–09:00Z Europe/Prague cs/en; 22:30Z–00:30Z; deadline; zone 'Mars/Base'.
   * @output 'pondělí 7. prosince'; '…, 09:00–10:00'; two days; the deadline with the year; a text.
   */
  it('writes days and times in the language and the zone', () => {
    expect(formatDay('2026-12-07', 'cs')).toBe('pondělí 7. prosince');
    expect(formatRange('2026-12-07T08:00:00Z', '2026-12-07T09:00:00Z', 'Europe/Prague', 'cs')).toBe('pondělí 7. prosince 2026, 09:00–10:00');
    expect(formatRange('2026-12-07T08:00:00Z', '2026-12-07T09:00:00Z', 'Europe/Prague', 'en')).toContain('December 7, 2026');
    const night = formatRange('2026-12-07T22:30:00Z', '2026-12-07T23:30:00Z', 'Europe/Prague', 'cs');
    expect(night).toContain('7. prosince');
    expect(night).toContain('8. prosince');
    expect(formatMoment('2026-12-06T08:00:00Z', 'Europe/Prague', 'cs')).toContain('6. prosince 2026');
    expect(formatMoment('2026-12-06T08:00:00Z', 'Europe/Prague', 'cs')).toContain('09:00');
    expect(formatRange('2026-12-07T08:00:00Z', '2026-12-07T09:00:00Z', 'Mars/Base', 'cs')).toContain('2026');
  });

  /**
   * @description Lengths in hours and minutes.
   * @input 30, 60, 90, 0 minutes.
   * @output '30 min', '1 h', '1 h 30 min', '0 min'.
   */
  it('writes a length', () => {
    expect(formatDuration(30, 'h', 'min')).toBe('30 min');
    expect(formatDuration(60, 'h', 'min')).toBe('1 h');
    expect(formatDuration(90, 'h', 'min')).toBe('1 h 30 min');
    expect(formatDuration(0, 'h', 'min')).toBe('0 min');
  });

  /**
   * @description Months: of a day, moved over the year, heading, weekday names from Monday.
   * @input '2026-12-07'; '2026-12' +1 / -12; 'cs'.
   * @output '2026-12'; '2027-01', '2025-12'; 'prosinec 2026'; 'po' first, 'ne' last.
   */
  it('works with months', () => {
    expect(monthOf('2026-12-07')).toBe('2026-12');
    expect(addMonths('2026-12', 1)).toBe('2027-01');
    expect(addMonths('2026-12', -12)).toBe('2025-12');
    expect(monthTitle('2026-12', 'cs')).toBe('prosinec 2026');
    const names = weekdayNames('cs');
    expect(names.length).toBe(7);
    expect(names[0]).toBe('po');
    expect(names[6]).toBe('ne');
  });

  /**
   * @description The grid of a month starts on Monday, the days of other months are empty, full weeks.
   * @input December 2026 (1st = Tuesday); February 2027.
   * @output 5 weeks; first cell empty, second '2026-12-01'; last day the 31st; February 28 days.
   */
  it('builds the weeks of a month', () => {
    const weeks = monthGrid('2026-12');
    expect(weeks.length).toBe(5);
    expect(weeks.every(week => week.length === 7)).toBeTrue();
    expect(weeks[0][0]).toEqual({ date: null, day: 0 });
    expect(weeks[0][1]).toEqual({ date: '2026-12-01', day: 1 });
    expect(weeks.flat().filter(cell => cell.date).length).toBe(31);
    expect(monthGrid('2027-02').flat().filter(cell => cell.date).pop()?.date).toBe('2027-02-28');
  });

  /**
   * @description The days of a month that can be booked; ranges split for the API.
   * @input December 2026 with first 2026-12-04 / last 2027-01-10; January; November; chunks of 31 / 7 / 0.
   * @output ['2026-12-04','2026-12-31']; ['2027-01-01','2027-01-10']; null; 1 / 5 / 28 ranges.
   */
  it('cuts and splits the ranges of days', () => {
    expect(monthRange('2026-12', '2026-12-04', '2027-01-10')).toEqual(['2026-12-04', '2026-12-31']);
    expect(monthRange('2027-01', '2026-12-04', '2027-01-10')).toEqual(['2027-01-01', '2027-01-10']);
    expect(monthRange('2026-11', '2026-12-04', '2027-01-10')).toBeNull();
    expect(rangeChunks('2026-12-01', '2026-12-31', 31)).toEqual([['2026-12-01', '2026-12-31']]);
    expect(rangeChunks('2026-12-01', '2026-12-31', 7)).toEqual([
      ['2026-12-01', '2026-12-07'], ['2026-12-08', '2026-12-14'], ['2026-12-15', '2026-12-21'], ['2026-12-22', '2026-12-28'],
      ['2026-12-29', '2026-12-31'],
    ]);
    expect(rangeChunks('2027-02-01', '2027-02-28', 0).length).toBe(28);
  });

  /**
   * @description Refusals of the API become keys of the texts `errors`.
   * @input captcha (422 / unavailable), RECIPIENT_LIMIT, the codes of the reservations, status 0,
   *   429, 422 with fields, 500.
   * @output captcha, recipient_limit, slot_taken … paused, network, too_many_requests,
   *   check_fields, generic.
   */
  it('maps the refusals to the keys of the texts', () => {
    expect(bookingErrorKey({ status: 422, error: { captcha_required: true } })).toBe('captcha');
    expect(bookingErrorKey(new CaptchaUnavailableError())).toBe('captcha');
    expect(bookingErrorKey({ status: 429, error: { error_code: 'RECIPIENT_LIMIT' } })).toBe('recipient_limit');
    expect(bookingErrorKey({ status: 409, error: { error_code: 'SLOT_TAKEN' } })).toBe('slot_taken');
    expect(bookingErrorKey({ status: 422, error: { error_code: 'SLOT_INVALID', errors: { starts_at: ['x'] } } })).toBe('slot_invalid');
    expect(bookingErrorKey({ status: 422, error: { error_code: 'EMAIL_LIMIT' } })).toBe('email_limit');
    expect(bookingErrorKey({ status: 422, error: { error_code: 'IP_LIMIT' } })).toBe('ip_limit');
    expect(bookingErrorKey({ status: 409, error: { error_code: 'PAUSED' } })).toBe('paused');
    expect(bookingErrorKey({ status: 409, error: { error_code: 'OTHER' } })).toBe('generic');
    expect(bookingErrorKey({ status: 0 })).toBe('network');
    expect(bookingErrorKey({ status: 429 })).toBe('too_many_requests');
    expect(bookingErrorKey({ status: 422, error: { errors: { name: ['x'] } } })).toBe('check_fields');
    expect(bookingErrorKey({ status: 500 })).toBe('generic');
    expect(bookingErrorKey(null)).toBe('generic');
  });
});
