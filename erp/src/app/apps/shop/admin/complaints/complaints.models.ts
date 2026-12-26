/**
 * @file complaints.models.ts
 * @path src/app/apps/shop/admin/complaints/complaints.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Types and rules of the complaints shared by the page and its windows.
 * @dependencies badge-tones.ts, print-table.ts, API shop/complaints (ShopComplaintController)
 */

import type { BadgeTones } from '../../../../admin/components/builders/badge-tones';
import type { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import type { PrintedTable } from '../../../../shared/utils/print-table';
import { dayText } from '../purchase-orders/purchase-orders.models';

/** A complaint as the API returns it. */
export interface Complaint {
  id: number;
  number: string;
  order_id: number | null;
  order_number: string | null;
  /** Null = the goods are not in the e-shop. */
  product_id: number | null;
  product_name: string;
  quantity: number;
  name: string;
  email: string | null;
  phone: string | null;
  description: string;
  demand: string;
  /** Days "Y-m-d". */
  received_on: string;
  due_on: string;
  /** Days to the end of the period, minus = over, null = settled. */
  days_left: number | null;
  status: string;
  resolution: string | null;
  statement: string | null;
  repair_days: number | null;
  resolved_at: string | null;
  note: string | null;
  created_at: string;
  /** Money of its order (only in the detail) - whether a promised refund was sent. */
  order_money?: { currency: string; paid: number; refunded: number } | null;
  /** Our company for the printed confirmation (only in the detail). */
  seller?: { company_name: string | null; address: string | null; ico: string | null; contact_email: string | null; contact_phone: string | null } | null;
}

/** The order a complaint is about. */
export interface ComplaintOrder {
  id: number;
  order_number: string;
  name: string;
  email: string | null;
  phone: string | null;
  delivered_at: string | null;
  items: { id: number; name: string; quantity: number }[];
}

/** What a customer may want (ShopComplaint::DEMANDS) and how it may end. */
export const DEMANDS = ['repair', 'replacement', 'discount', 'refund'];
export const RESOLUTIONS = [...DEMANDS, 'rejected'];

/** Legal period in days (ShopComplaint::DAYS). */
export const COMPLAINT_DAYS = 30;

/** Tones of the state shown in the list and in the window. */
export const COMPLAINT_TONES: BadgeTones = { open: 'info', soon: 'warning', over: 'danger', resolved: 'success' };

/** @description State with the urgency: over the period, ends within a week, open, settled. */
export function complaintState(complaint: Pick<Complaint, 'days_left'>): 'over' | 'soon' | 'open' | 'resolved' {
  const left = complaint.days_left;
  if (left === null) return 'resolved';
  return left < 0 ? 'over' : left <= 7 ? 'soon' : 'open';
}

/** @description A day a number of days after another one ("2026-11-10" + 30 = "2026-12-10"). */
export function dayAfter(day: string, days: number): string {
  const date = new Date(`${day}T00:00:00Z`);
  if (Number.isNaN(date.getTime())) return '';
  date.setUTCDate(date.getUTCDate() + days);
  return date.toISOString().slice(0, 10);
}

/**
 * @description The printed confirmation: of the receipt while the complaint is open, of the settlement after it.
 * @param complaint The complaint of the detail.
 * @param i18n Texts (section `shop-complaints`).
 */
export function printedComplaint(complaint: Complaint, i18n: AdminLocalizationService): PrintedTable {
  const t = (key: string) => i18n.getValue(`shop-complaints.${key}`);
  const seller = complaint.seller;
  const resolved = complaint.status === 'resolved';
  const rows: [string, string | number | null][] = [
    [t('print_seller'), [seller?.company_name, seller?.address, seller?.ico && `${t('print_ico')} ${seller.ico}`, seller?.contact_email, seller?.contact_phone].filter(Boolean).join(', ')],
    [t('label_order'), complaint.order_number],
    [t('col_goods'), complaint.quantity > 1 ? `${complaint.product_name} (${complaint.quantity}×)` : complaint.product_name],
    [t('col_name'), complaint.name],
    [t('print_contact'), [complaint.email, complaint.phone].filter(Boolean).join(', ')],
    [t('col_received_on'), dayText(i18n, complaint.received_on)],
    [t('label_description'), complaint.description],
    [t('label_demand'), t(`demand_${complaint.demand}`)],
    ...(resolved ? [
      [t('label_resolved_at'), complaint.resolved_at && new Date(complaint.resolved_at).toLocaleDateString(i18n.getDateLocale())],
      [t('label_resolution'), t(`demand_${complaint.resolution}`)],
      [t('label_repair_days'), complaint.repair_days],
      [t(complaint.resolution === 'rejected' ? 'label_reason' : 'label_statement'), complaint.statement],
    ] as [string, string | number | null][] : [[t('col_due_on'), dayText(i18n, complaint.due_on)] as [string, string]]),
  ];
  return {
    title: `${t(resolved ? 'print_resolved' : 'print_received')} ${complaint.number}`,
    headers: [],
    rows: rows.filter(row => row[1] !== null && row[1] !== '') as (string | number)[][],
    outro: [t('print_signature')],
  };
}
