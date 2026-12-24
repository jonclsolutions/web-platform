/**
 * @file orders.models.spec.ts
 * @path src/app/apps/shop/admin/orders/orders.models.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of orders.models.ts: identity of the lines and the choices of goods.
 * @dependencies none
 */

import { orderItemChoices, orderItemKey } from './orders.models';

describe('orders.models', () => {
  /**
   * @description A line is identified by its variant, else by its product.
   * @input variant 11 of the product 1; product 2 (as a text of a select); nothing.
   * @output 'v11'; 'p2'; ''.
   */
  it('identifies the lines', () => {
    expect([orderItemKey({ product_id: 1, product_variant_id: 11 }), orderItemKey({ product_id: '2' as any }), orderItemKey({ product_id: 0 })]).toEqual(['v11', 'p2', '']);
  });

  /**
   * @description A product with variants is offered by its variants, a variant without a price has the price of
   *   the product.
   * @input Shirt 20 EUR with S (25 EUR) and M (no price); Mug without a price.
   * @output v1 25, v2 20, p2 0 at 21 %.
   */
  it('offers products and variants', () => {
    const choices = orderItemChoices([
      { id: 1, name: 'Shirt', prices: { price_eur_with_vat: '20', vat_rate: '12' }, variants: [{ id: 1, variant_name: 'S', prices: { price_eur_with_vat: 25, vat_rate: 21 } }, { id: 2, variant_name: 'M' }] },
      { id: 2, name: 'Mug' }
    ] as any);
    expect(choices.map(c => [c.key, c.label, c.unit_price, c.vat_rate])).toEqual([['v1', 'Shirt - S', 25, 21], ['v2', 'Shirt - M', 20, 12], ['p2', 'Mug', 0, 21]]);
  });
});
