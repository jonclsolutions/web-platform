/**
 * @file unit-price.spec.ts
 * @path src/app/apps/shop/public/components/unit-price.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the price of a unit.
 */

import { unitPrice } from './unit-price';

describe('unitPrice', () => {
  /**
   * @description The price of a litre, of 100 g and of a piece; nothing when it is the price of the package, or it is not known.
   * @input 250 ml for 99 (l), 40 g for 20 (100g), 10 pieces for 50; 1000 g for 80 (kg); no contents, no unit, an unknown unit, no price.
   * @output 396, 50, 5; null ×5
   */
  it('counts the price of a unit', () => {
    expect([unitPrice(99, 'l', 250), unitPrice(20, '100g', 40), unitPrice(50, 'pc', 10)]).toEqual([396, 50, 5]);
    expect([unitPrice(80, 'kg', 1000), unitPrice(80, 'kg', null), unitPrice(80, null, 5), unitPrice(80, 'x', 5), unitPrice(0, 'kg', 5)]).toEqual([null, null, null, null, null]);
  });
});
