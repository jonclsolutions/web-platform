/**
 * @file packing.models.spec.ts
 * @path src/app/apps/shop/admin/orders/packing.models.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the picking list and the packing slip.
 * @dependencies packing.models.ts
 */

import { PackedOrder, packingSlip, pickingList } from './packing.models';

/** @description An order with changes. */
export const packedOrder = (changes: Partial<PackedOrder> = {}): PackedOrder => ({
  id: 1, order_number: '101', state: 'ready', created_at: '2026-12-20T10:00:00Z', shipping_method: 'Balík', buyer_shipping: 'Paket', recipient: 'Eva Malá', phone: null,
  delivery: { address: 'Long 1', city: 'Brno', postal_code: '60200', country: 'CZ' }, pickup_point: null, customer_note: null, parcels: [],
  items: [
    { id: 11, name: 'Mug – Red', buyer_name: 'Tasse – Rot', sku: 'M-1', ean: '96385074', quantity: 3, waiting: 2 },
    { id: 12, name: 'Book', buyer_name: 'Buch', sku: null, ean: null, quantity: 1, waiting: 0 },
  ],
  labels: { order_number: 'Bestellung', date: 'Datum', product: 'Ware', quantity: 'Stk', shipping: 'Versand', delivery: 'Adresse', pickup_point: 'Abholstelle', contact: 'Kontakt', notes: 'Notiz' },
  ...changes,
});

describe('packing.models', () => {
  const i18n = { getValue: (key: string) => (key.endsWith('summary') ? '{orders}/{pieces}' : key), getDateLocale: () => 'cs-CZ' } as any;

  /**
   * @description The same goods of more orders are one row; goods that have left are not there.
   * @input  two orders with mugs (2 and 1 waiting), the second one with a lamp
   * @output lamp and mugs by the name; 3 mugs with the pieces of each order; the summary
   */
  it('puts the goods of the orders together', () => {
    const second = packedOrder({ order_number: '102', items: [{ ...packedOrder().items[0], id: 21, waiting: 1 }, { id: 22, name: 'Lamp', buyer_name: 'Lamp', sku: 'L', ean: null, quantity: 2, waiting: 2 }] });
    const list = pickingList([packedOrder(), second], i18n);
    expect(list.rows).toEqual([['Lamp', 'L', '', 2, '102', ''], ['Mug – Red', 'M-1', '96385074', 3, '101 (2×), 102 (1×)', '']]);
    expect(list.intro![1]).toBe('2/5');
  });

  /**
   * @description The slip has the goods of the parcel in the language of the buyer.
   * @input  the waiting goods; a sent parcel with a mug and the book; an order that has left; a pickup point
   * @output "2 / 3" mugs; a mug and the book; everything; the point instead of the address
   */
  it('writes the slip of a parcel', () => {
    const parcels = [{ id: 5, items: [{ order_item_id: 11, quantity: 1 }, { order_item_id: 12, quantity: 1 }] }];
    const slip = packingSlip(packedOrder({ parcels }), { company_name: 'Shop', address: 'Short 2', contact_email: null, contact_phone: null }, 'cs-CZ');
    expect([slip.title, slip.rows, slip.headers]).toEqual(['Bestellung: 101', [['Tasse – Rot', 'M-1', '2 / 3']], ['Ware', 'SKU', 'Stk']]);
    expect(slip.intro).toEqual(['Shop, Short 2', 'Datum: 20. 12. 2026', 'Kontakt: Eva Malá', 'Versand: Paket', 'Adresse: Long 1, 60200 Brno, CZ', '']);
    expect(packingSlip(packedOrder({ parcels }), null, 'cs-CZ', 5).rows).toEqual([['Tasse – Rot', 'M-1', '1 / 3'], ['Buch', '', 1]]);
    const gone = packedOrder({ pickup_point: 'Box 7', items: packedOrder().items.map(item => ({ ...item, waiting: 0 })) });
    expect(packingSlip(gone, null, 'cs-CZ').rows).toEqual([['Tasse – Rot', 'M-1', 3], ['Buch', '', 1]]);
    expect(packingSlip(gone, null, 'cs-CZ').intro).toContain('Abholstelle: Box 7');
  });

  /**
   * @description With more warehouses the list goes place by place.
   * @input Mugs 1 + 1 in two places.
   * @output A row for each place with its name in front.
   */
  it('lists the goods by the warehouse', () => {
    const order = packedOrder({ items: [{ ...packedOrder().items[0], places: [{ name: 'Main', pieces: 1 }, { name: 'Brno', pieces: 1 }] }] });
    const list = pickingList([order], i18n);
    expect(list.headers[0]).toBe('shop-orders.pack_col_place');
    expect(list.rows.map(row => [row[0], row[1], row[4]])).toEqual([['Brno', 'Mug – Red', 1], ['Main', 'Mug – Red', 1]]);
  });
});
