/**
 * @file public-order.interface.ts
 * @path src/app/apps/shop/public/components/interfaces/public-order.interface.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description An order as its buyer sees it (PublicOrderResource of the API).
 * @dependencies none
 */

/** An address of an order (country = ISO code). */
export interface OrderAddress {
  address: string;
  city: string | null;
  postal_code: string | null;
  country: string | null;
}

/** Answer of POST shop/public/orders/{number}. */
export interface PublicOrder {
  order_number: string;
  created_at: string;
  status: string;
  payment_status: string;
  /** Picked up in the store of the shop. */
  store_pickup: boolean;
  cancel_reason: string | null;
  paid_at: string | null;
  shipped_at: string | null;
  delivered_at: string | null;
  currency: string;
  items: { name: string; variant: string | null; quantity: number; unit_price: number; total_price: number }[];
  total_amount: number;
  discount_amount: number;
  shipping_amount: number;
  payment_fee: number;
  /** Rounding of cash, a part of the final amount. */
  rounding_amount?: number;
  final_amount: number;
  /** What a change of the paid order left to settle: positive = to be paid extra, negative = returned to the buyer. */
  amount_due?: number;
  /** Money the shop waits for now: the whole price, or the difference of a paid order. */
  amount_to_pay?: number;
  /** Paid when the goods are taken over (cash on delivery, cash in the shop). */
  pays_on_handover?: boolean;
  /** The money of a canceled order goes back / would go back if it was canceled now. */
  refund_expected?: boolean;
  refund_on_cancel?: boolean;
  /** Sold by a seller who is no VAT payer. */
  without_vat?: boolean;
  vat: { rate: number; base: number; vat: number }[];
  shipping_method: string | null;
  tracking_number: string | null;
  tracking_url: string | null;
  /** A part of the goods has left, the rest waits. */
  partly_sent?: boolean;
  /** Parcels of an order sent in more parts. */
  parcels?: { sent_at: string; tracking_number: string | null; tracking_url: string | null; items: { name: string; variant: string | null; quantity: number }[] }[];
  payment_method: string | null;
  /** account, iban, swift, variable_symbol - only while a bank transfer is waited for. */
  payment_details: Record<string, string> | null;
  /** The order can be paid by card now, and until when (null = no deadline). */
  can_pay_online: boolean;
  pay_online_by: string | null;
  /** The buyer has paid and the bank has not confirmed it yet. */
  payment_processing: boolean;
  /** The same payment as a QR code (address of the picture itself), null = no code for the currency or the account. */
  payment_qr: string | null;
  pay_by: string | null;
  name: string;
  company: string | null;
  /** Where the goods go, null = they are picked up in the shop. */
  delivery: OrderAddress | null;
  /** Address of the document when it is not the delivery one. */
  billing: OrderAddress | null;
  pickup_point: string | null;
  /** Store of the shop the goods are picked up in. */
  pickup_store?: { name: string; opening_hours: string | null; phone: string | null } | null;
  /** Issued documents, the PDF is loaded by its id. */
  invoices?: { id: number; number: string; title: string; issued_on: string }[];
  customer_note: string | null;
  /** Goods the buyer can review now, with what he has written. */
  reviews?: OrderReview[];
  /** When the buyer withdrew from the contract online. */
  withdrawal_at: string | null;
  /** Other payments the buyer can choose now, with the price of the whole order. */
  payment_choices?: { id: number; name: string; fee: number; total: number }[];
  /** The buyer can cancel the order now (it is not being prepared yet). */
  can_cancel?: boolean;
  canceled_by_buyer_at?: string | null;
  /** Secret of the page of the order (`meta.order_key`). */
  order_key?: string;
}

/** Goods of a delivered order and their review; `rating` null = not reviewed. */
export interface OrderReview { product_id: number; name: string; rating: number | null; author: string | null; content: string | null }
