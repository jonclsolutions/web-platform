/**
 * @file portal-ui.spec.ts
 * @path src/app/apps/project-portal/public/portal-ui.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of formatPortalDate() (issue #86): a day stays that day, a moment of the
 *   API (UTC with the offset) is the day of the browser.
 */

import { formatPortalDate } from './portal-ui';

describe('formatPortalDate', () => {
  /**
   * @description A deadline (a day) is that day in both languages; empty is ''.
   * @input '2026-12-24' cz / en; null; ''.
   * @output '24. prosince 2026'; 'December 24, 2026'; '' ×2.
   */
  it('shows a day as that day', () => {
    expect(formatPortalDate('2026-12-24', 'cz')).toBe('24. prosince 2026');
    expect(formatPortalDate('2026-12-24', 'en')).toBe('December 24, 2026');
    expect(formatPortalDate(null, 'cz')).toBe('');
    expect(formatPortalDate('', 'en')).toBe('');
  });

  /**
   * @description A moment with its offset is the day of the browser; a broken long text falls back
   *   to its first ten characters.
   * @input '2026-12-23T23:30:00+00:00' (en); '2026-12-24 broken' (en).
   * @output the local day of that moment; 'December 24, 2026'.
   */
  it('shows a moment as the day of the browser', () => {
    const moment = '2026-12-23T23:30:00+00:00';
    const local = new Date(moment).toLocaleDateString('en-US', { day: 'numeric', month: 'long', year: 'numeric' });
    expect(formatPortalDate(moment, 'en')).toBe(local);
    expect(formatPortalDate('2026-12-24 broken', 'en')).toBe('December 24, 2026');
  });
});
