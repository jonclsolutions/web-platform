/**
 * @file order-totals.ts
 * @path src/app/apps/shop/shared/order-totals.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Rounding of amounts to cents like the API. The amounts of an order themselves are always
 *   calculated by the API (quote of the checkout / of the order form).
 * @dependencies none (pure functions).
 */

/**
 * @description Rounds to cents like PHP round(): the digits lost by the binary form are restored
 *   first (1.005 is 1.00499…, a plain Math.round would give 1.00).
 * @param amount Amount.
 * @returns Amount with two decimals.
 */
export function roundCents(amount: number): number {
  return Math.round(Number((amount * 100).toFixed(6))) / 100;
}
