/**
 * @file month-days.ts
 * @path src/app/apps/shop/admin/shared/month-days.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description First and last day of a month for the fields "from" and "to".
 */

/** @description Local day as YYYY-MM-DD. */
export const dayText = (date: Date): string => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;

/**
 * @description First and last day of a month.
 * @param shift Months from the present one, e.g. -1 = the last month.
 * @param now Present time.
 */
export function monthDays(shift: number, now = new Date()): { from: string; to: string } {
  return { from: dayText(new Date(now.getFullYear(), now.getMonth() + shift, 1)), to: dayText(new Date(now.getFullYear(), now.getMonth() + shift + 1, 0)) };
}
