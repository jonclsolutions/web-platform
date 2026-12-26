/**
 * @file orders.models.spec.ts
 * @path src/app/apps/shop/admin/orders/orders.models.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of orders.models.ts: identity of the lines and the choices of goods.
 * @dependencies none
 */

import { orderItemChoices, orderItemKey, canReceiveReturn, heldPieces, returnablePieces, sentPieces, allowsPayment, orderStepKey } from './orders.models';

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

  /**
   * @description Goods come back only from a sent order and only the pieces the customer still has.
   * @input  3 pcs with 1 restocked and 1 written off; orders pending, shipped, shipped with everything back, new
   * @output 1; false, true, false, false
   */
  it('knows what can be returned', () => {
    const line = { id: 1, quantity: 3, restocked_quantity: 1, discarded_quantity: 1 } as any;
    expect(heldPieces(line)).toBe(1);
    const can = (id: number | undefined, status: string, item = line) => canReceiveReturn({ id, status, items: [item] } as any);
    expect([can(5, 'pending'), can(5, 'shipped'), can(5, 'shipped', { ...line, quantity: 2 }), can(undefined, 'shipped')]).toEqual([false, true, false, false]);
  });

  /**
   * @description Of an order sent in parts only the pieces that have left can come back.
   * @input  3 pcs, 1 + 1 in two parcels, 1 restocked; being prepared and sent
   * @output 2 sent; 1 can come back; 2 of the sent order; a return offered
   */
  it('counts the pieces of the parcels', () => {
    const line = { id: 1, quantity: 3, restocked_quantity: 1 } as any;
    const order = { id: 5, status: 'processing', items: [line], shipments: [1, 1].map((quantity, id) => ({ id, items: [{ order_item_id: 1, quantity }, { order_item_id: 2, quantity: 9 }] })) } as any;
    expect([sentPieces(order, line), returnablePieces(order, line), returnablePieces({ ...order, status: 'shipped' }, line)]).toEqual([2, 1, 2]);
    expect(canReceiveReturn(order)).toBeTrue();
  });

  /**
   * @description The same pairs of the shipping and the payment as in the checkout.
   * @input  cash on delivery and cash with a carrier (collecting or not) and the store; a transfer; no shipping chosen yet
   * @output only possible pairs
   */
  it('knows which payment goes with which shipping', () => {
    const payment = (code: string) => ({ code }) as any;
    const [carrier, collecting, store] = [{ shipping_type: 'address' }, { shipping_type: 'address', allows_cod: true }, { shipping_type: 'store' }] as any[];
    expect([carrier, collecting, store, undefined].map(way => [allowsPayment(way, payment('cash_on_delivery')), allowsPayment(way, payment('cash')), allowsPayment(way, payment('bank_transfer_cz'))]))
      .toEqual([[false, false, true], [true, false, true], [false, true, true], [true, true, true]]);
  });

  /** @description The step of a difference is named by its direction. @input due 5, −5 @output settle_paid, settle_returned */
  it('names the settled difference', () => {
    expect([orderStepKey('settle', { amount_due: 5 }), orderStepKey('settle', { amount_due: -5 })]).toEqual(['settle_paid', 'settle_returned']);
  });
});
