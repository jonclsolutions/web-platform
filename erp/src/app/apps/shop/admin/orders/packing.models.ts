/**
 * @file packing.models.ts
 * @path src/app/apps/shop/admin/orders/packing.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Goods of orders to be packed (POST shop/orders/packing) and what is printed of them: the picking list and the packing slips.
 * @dependencies print-table.ts, AdminLocalizationService
 */

import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { PrintedTable } from '../../../../shared/utils/print-table';

/** A line of an order. */
export interface PackedItem {
  id: number;
  name: string;
  /** Name in the language of the order. */
  buyer_name: string;
  sku: string | null;
  ean: string | null;
  quantity: number;
  /** Pieces that have not left yet. */
  waiting: number;
  /** Where they lie, [] = the e-shop has one warehouse. */
  places?: { name: string; pieces: number }[];
}

/** An order as OrderPacking of the API returns it. */
export interface PackedOrder {
  id: number;
  order_number: string;
  state: 'ready' | 'unpaid' | 'due' | 'withdrawn' | 'nothing';
  created_at: string;
  shipping_method: string | null;
  buyer_shipping: string | null;
  recipient: string;
  phone: string | null;
  /** null = picked up in the store. */
  delivery: { address: string; city: string | null; postal_code: string | null; country: string | null } | null;
  pickup_point: string | null;
  customer_note: string | null;
  items: PackedItem[];
  parcels: { id: number; items: { order_item_id: number; quantity: number }[] }[];
  /** Labels in the language of the order. */
  labels: Record<string, string>;
}

/** Answer of the API. */
export interface PackingData {
  company: { company_name: string | null; address: string | null; contact_email: string | null; contact_phone: string | null } | null;
  orders: PackedOrder[];
}

/** Address of the goods of the chosen orders ({ ids }). */
export const PACKING_URL = 'shop/orders/packing';

/** @description Waiting pieces of an order. */
export function waitingPieces(order: PackedOrder): number {
  return order.items.reduce((sum, item) => sum + item.waiting, 0);
}

/**
 * @description The picking list: every goods once with the pieces of all orders and the orders they belong to.
 * @param orders The orders.
 * @param i18n Texts (section `shop-orders`).
 */
export function pickingList(orders: PackedOrder[], i18n: AdminLocalizationService): PrintedTable {
  const t = (key: string) => i18n.getValue(`shop-orders.${key}`);
  const goods = new Map<string, { item: PackedItem; place: string; pieces: number; orders: Map<string, number> }>();
  for (const order of orders) {
    for (const item of order.items.filter(line => line.waiting > 0)) {
      // With more warehouses every place has rows of its own - somebody walks through one of them.
      for (const part of item.places?.length ? item.places : [{ name: '', pieces: item.waiting }]) {
        const key = [part.name, item.name, item.sku, item.ean].join('|');
        const row = goods.get(key) ?? { item, place: part.name, pieces: 0, orders: new Map<string, number>() };
        row.pieces += part.pieces;
        row.orders.set(order.order_number, (row.orders.get(order.order_number) ?? 0) + part.pieces);
        goods.set(key, row);
      }
    }
  }
  const rows = [...goods.values()].sort((a, b) => a.place.localeCompare(b.place, 'cs') || a.item.name.localeCompare(b.item.name, 'cs'));
  const places = rows.some(row => row.place);
  return {
    title: t('pack_list_title'),
    intro: [
      new Date().toLocaleString(i18n.getDateLocale(), { dateStyle: 'medium', timeStyle: 'short' }),
      t('pack_list_summary').replace('{orders}', String(orders.length)).replace('{pieces}', String(rows.reduce((sum, row) => sum + row.pieces, 0))),
    ],
    headers: [...(places ? [t('pack_col_place')] : []), t('pack_col_goods'), 'SKU', 'EAN', t('pack_col_pieces'), t('pack_col_orders'), t('pack_col_done')],
    rows: rows.map(row => [
      ...(places ? [row.place] : []), row.item.name, row.item.sku ?? '', row.item.ean ?? '', row.pieces,
      [...row.orders].map(([number, pieces]) => (row.orders.size > 1 || pieces !== row.pieces ? `${number} (${pieces}×)` : number)).join(', '), '',
    ]),
  };
}

/**
 * @description The slip put into a parcel: who sends what to whom, in the language of the order and without prices.
 * @param order The order.
 * @param company The sender.
 * @param locale Locale of the date.
 * @param parcelId A sent parcel; without it the waiting goods, of an order that has left everything.
 */
export function packingSlip(order: PackedOrder, company: PackingData['company'], locale: string, parcelId?: number): PrintedTable {
  const parcel = order.parcels.find(row => row.id === parcelId);
  const waits = waitingPieces(order) > 0;
  const piecesOf = (item: PackedItem) => (parcel
    ? parcel.items.filter(line => line.order_item_id === item.id).reduce((sum, line) => sum + line.quantity, 0)
    : waits ? item.waiting : item.quantity);
  const line = (key: string, ...parts: (string | null | undefined)[]) => (parts.some(Boolean) ? `${order.labels[key]}: ${parts.filter(Boolean).join(', ')}` : '');
  const to = order.delivery;
  return {
    title: `${order.labels['order_number']}: ${order.order_number}`,
    intro: [
      [company?.company_name, company?.address, company?.contact_email, company?.contact_phone].filter(Boolean).join(', '),
      line('date', new Date(order.created_at).toLocaleDateString(locale)),
      line('contact', order.recipient, order.phone),
      line('shipping', order.buyer_shipping),
      order.pickup_point ? line('pickup_point', order.pickup_point) : line('delivery', to?.address, [to?.postal_code, to?.city].filter(Boolean).join(' '), to?.country),
      line('notes', order.customer_note),
    ],
    headers: [order.labels['product'], 'SKU', order.labels['quantity']],
    // Only a part of the ordered pieces is told as "2 / 3".
    rows: order.items.filter(item => piecesOf(item) > 0).map(item => [item.buyer_name, item.sku ?? '', piecesOf(item) === item.quantity ? item.quantity : `${piecesOf(item)} / ${item.quantity}`]),
  };
}
