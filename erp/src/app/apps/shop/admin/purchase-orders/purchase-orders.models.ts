/**
 * @file purchase-orders.models.ts
 * @path src/app/apps/shop/admin/purchase-orders/purchase-orders.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Types and rules of the orders at the suppliers shared by the page and its windows.
 * @dependencies badge-tones.ts, print-table.ts, API shop/purchase-orders (ShopPurchaseOrderController)
 */

import type { BadgeTones } from '../../../../admin/components/builders/badge-tones';
import type { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import type { PrintedTable } from '../../../../shared/utils/print-table';
import { stockItemName } from '../stock/stock.models';

/** Goods of an order. */
export interface PurchaseItem {
  id: number;
  product_id: number;
  variant_id: number | null;
  product_name: string;
  variant_name: string | null;
  sku: string | null;
  supplier_code: string | null;
  quantity: number;
  received: number;
  /** Pieces that have not come yet. */
  missing: number;
  /** Purchase price of a piece in EUR without VAT. */
  unit_cost: number | null;
}

/** An order at a supplier as the API returns it. */
export interface PurchaseOrder {
  id: number;
  number: string;
  supplier_id: number | null;
  supplier_name: string;
  supplier?: { email: string | null; phone: string | null; contact_person: string | null } | null;
  /** Our company for the printed order. */
  buyer?: { company_name: string | null; address: string | null; ico: string | null; dic: string | null; contact_email: string | null; contact_phone: string | null } | null;
  /** Where the goods come. */
  warehouse?: { id: number; name: string; address?: string | null };
  status: string;
  status_label?: string;
  progress?: string;
  note: string | null;
  pieces: number;
  received_pieces: number;
  total_cost: number;
  expected_on: string | null;
  ordered_at: string | null;
  closed_at: string | null;
  created_at: string;
  items?: PurchaseItem[];
}

/** Goods that can be ordered (Purchasing::goods()). */
export interface PurchaseGoods {
  product_id: number;
  variant_id: number | null;
  product_name: string;
  variant_name: string | null;
  sku: string | null;
  supplier_code: string | null;
  available: number;
  on_the_way: number;
  warning_level: number;
  min_quantity: number | null;
  delivery_days: number | null;
  unit_cost: number | null;
  /** Pieces to order, 0 = enough of them. */
  proposed: number;
}

/** States (ShopPurchaseOrder::STATUSES) with their tones. */
export const PURCHASE_STATUSES = ['draft', 'ordered', 'partial', 'received', 'canceled'];
export const PURCHASE_TONES: BadgeTones = { draft: 'neutral', ordered: 'info', partial: 'warning', received: 'success', canceled: 'neutral' };
/** States in which goods are on the way. */
export const PURCHASE_OPEN = ['ordered', 'partial'];

/** @description Key of goods: "v12" = variant 12, "p5" = product 5. */
export function goodsKey(item: Pick<PurchaseItem, 'product_id' | 'variant_id'>): string {
  return item.variant_id ? `v${item.variant_id}` : `p${item.product_id}`;
}

/** @description An amount in EUR in the language of the admin. */
export function euro(i18n: AdminLocalizationService, amount: number): string {
  return new Intl.NumberFormat(i18n.getDateLocale(), { style: 'currency', currency: 'EUR' }).format(amount);
}

/** @description A day ("2026-12-31") in the language of the admin; the day never moves by the time zone. */
export function dayText(i18n: AdminLocalizationService, day: string | null): string {
  return day ? new Date(`${day}T12:00:00`).toLocaleDateString(i18n.getDateLocale()) : '';
}

/** @description The day in a number of days from now as the value of a date field. */
export function dayAhead(days: number, now = new Date()): string {
  const day = new Date(now.getFullYear(), now.getMonth(), now.getDate() + days);
  return [day.getFullYear(), String(day.getMonth() + 1).padStart(2, '0'), String(day.getDate()).padStart(2, '0')].join('-');
}

/**
 * @description The printed order for the supplier: who orders, from whom, and the goods with the codes of the supplier.
 * @param order The order with its items.
 * @param i18n Texts (section `shop-purchase-orders`).
 */
export function printedOrder(order: PurchaseOrder, i18n: AdminLocalizationService): PrintedTable {
  const t = (key: string) => i18n.getValue(`shop-purchase-orders.${key}`);
  const buyer = order.buyer;
  const line = (label: string, ...parts: (string | null | undefined)[]) => (parts.some(Boolean) ? `${label}: ${parts.filter(Boolean).join(', ')}` : '');
  return {
    title: `${t('print_title')} ${order.number}`,
    intro: [
      line(t('print_buyer'), buyer?.company_name, buyer?.address, buyer?.ico && `${t('print_ico')} ${buyer.ico}`, buyer?.dic && `${t('print_dic')} ${buyer.dic}`, buyer?.contact_email, buyer?.contact_phone),
      line(t('col_supplier'), order.supplier_name),
      // Another address than the one of the company.
      order.warehouse?.address ? line(t('print_deliver_to'), order.warehouse.name, order.warehouse.address) : '',
      line(t('col_ordered_at'), order.ordered_at && new Date(order.ordered_at).toLocaleDateString(i18n.getDateLocale())),
      line(t('col_expected_on'), dayText(i18n, order.expected_on)),
      line(t('label_note'), order.note),
    ],
    headers: [t('col_code'), t('col_goods'), t('print_our_code'), t('label_quantity'), t('label_cost')],
    rows: (order.items ?? []).map(item => [item.supplier_code ?? '', stockItemName(item), item.sku ?? '', item.quantity, item.unit_cost === null ? '' : euro(i18n, item.unit_cost)]),
    outro: order.total_cost ? [`${t('total')}: ${euro(i18n, order.total_cost)}`] : [],
  };
}
