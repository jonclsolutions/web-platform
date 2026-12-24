/**
 * @file order-totals.spec.ts
 * @path src/app/apps/shop/shared/order-totals.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the shared discount and rounding rules (the same cases as the API test
 *   OrderTotalsTest).
 * @dependencies order-totals.ts
 */

import { roundCents } from './order-totals';

describe('order-totals', () => {
  /**
   * @description Rounding to cents equals the API also for halves that have no exact binary form.
   * @input 1.005, 1.5075, 2.675, 10.
   * @output 1.01, 1.51, 2.68, 10.
   */
  it('rounds to cents like the API', () => {
    expect([1.005, 1.5075, 2.675, 10].map(roundCents)).toEqual([1.01, 1.51, 2.68, 10]);
  });
});
