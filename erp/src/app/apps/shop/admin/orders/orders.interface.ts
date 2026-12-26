/**
 * @file orders.interface.ts
 * @path src/app/apps/shop/admin/orders/orders.interface.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Types of the orders of the e-shop admin: an order with its contact snapshot,
 *   items, payments and the customer, as the API answers them.
 * @dependencies None (plain types).
 */

import type { ShopInvoice } from '../shared/shop-invoices.service';

import { CurrencyPrices } from '../shared/currency-prices';

export interface Order {
  id?: number;
  order_number?: string;
  customer_id?: number;
  customer?: Customer;
  /** Buyer as given for this order (API snapshot, falls back to the customer for old orders). */
  contact?: OrderContact;
  email?: string;
  first_name?: string;
  last_name?: string;
  phone?: string;
  company?: string | null;
  /** Company ID / VAT ID of the buyer (edit form; stored in the contact snapshot). */
  ico?: string | null;
  dic?: string | null;
  status: string;
  status_label?: string;
  payment_status: string;
  payment_status_label?: string;
  /** Language of the e-mails to the customer, '' = the one of their last order (only a new order). */
  lang?: string;
  total_amount: number;
  shipping_amount: number;
  /** Fee of the payment (cash on delivery) with VAT. */
  payment_fee?: number;
  /** Rounding of cash, a part of the final amount. */
  rounding_amount?: number;
  /** VAT by rate, shipping and fee included. */
  vat?: VatRow[];
  /** Sold by a seller who was no VAT payer: there is no VAT in the prices. */
  without_vat?: boolean;
  /** Country whose VAT rates the order has. */
  vat_country?: string;
  tax_amount: number;
  discount_amount: number;
  /** Discount rule at the time of the sale (null = none, or an order from before it was stored). */
  discount_type?: string | null;
  discount_value?: number | null;
  final_amount: number;
  currency?: string;
  coupon_id?: number | null;
  coupon?: Coupon;
  payment_method_id: number;
  payment_method?: PaymentMethod;
  shipping_method_id: number;
  shipping_method?: ShippingMethod;
  coupon_code?: string | null;
  shipping_address: string;
  shipping_city: string;
  shipping_postal_code: string;
  shipping_country: string;
  /** Address of the document, empty = the delivery one. */
  billing_address?: string | null;
  billing_city?: string | null;
  billing_postal_code?: string | null;
  billing_country?: string | null;
  /** Pickup point of the carrier the buyer chose. */
  pickup_point?: string | null;
  /** Store of the shop the goods are picked up in. */
  pickup_warehouse_id?: number | null;
  /** What waits in which warehouse (detail), [] = one warehouse only, or nothing waits. */
  sources?: OrderSource[];
  /** Internal note. */
  notes?: string | null;
  /** Message of the buyer from the checkout. */
  customer_note?: string | null;
  tracking_number?: string | null;
  /** Money received for the order (null = not paid) and returned of it. */
  paid_amount?: number | null;
  refunded_amount?: number;
  /** What a change of the paid order left to settle: positive = the buyer pays extra, negative = the shop returns it. */
  amount_due?: number;
  /** Page of the carrier with the parcel. */
  tracking_url?: string | null;
  /** A part of the goods has left, the rest waits. */
  partly_sent?: boolean;
  /** Parcels of an order sent in more parts, the oldest first (only in the detail). */
  shipments?: OrderShipment[];
  /** Issued documents and what issuing by hand would add (null = nothing is missing). */
  invoices?: ShopInvoice[];
  invoice_missing?: 'invoice' | 'credit' | null;
  cancel_reason?: string | null;
  /** When the customer canceled the order on its page. */
  canceled_by_buyer_at?: string | null;
  /** Money returned while the price stayed (it covers a price lowered later); when the shop closed the money of an order that ended. */
  refund_beyond_price?: number;
  /** Cash on delivery or cash in the shop - nobody waits for a payment before the goods are taken over. */
  pays_on_handover?: boolean;
  money_settled_at?: string | null;
  must_be_kept?: boolean;
  /** Steps possible now (OrderProgress of the API; only with the whole order). */
  steps?: string[];
  /** The buyer picks the goods up in the store. */
  store_pickup?: boolean;
  /** The buyer pays when taking the goods over. */
  paid_at_handover?: boolean;
  /** Consent with the terms and conditions: time, the accepted wording (last change) and its SHA-256. */
  terms_accepted_at?: string | null;
  terms_version?: string | null;
  terms_hash?: string | null;
  /** When the payment reminder of an unpaid bank transfer was sent (null = not sent). */
  payment_reminder_sent_at?: string | null;
  /** When the buyer withdrew from the contract online (detail only, null = not). */
  withdrawal_at?: string | null;
  /** The shop has not settled the withdrawal yet (detail only). */
  withdrawal_open?: boolean;
  /** Complaints about the goods (detail only). */
  complaints?: { id: number; number: string; status: string }[];
  /** Online payments, newest first (only in the detail). */
  payments?: OrderPayment[];
  items: OrderItem[];
  items_count?: number;
  paid_at?: string;
  shipped_at?: string;
  delivered_at?: string;
  created_at?: string;
  updated_at?: string;
  deleted_at?: string;
}

/** A parcel of an order sent in more parts. */
export interface OrderShipment {
  id: number;
  tracking_number: string | null;
  tracking_url: string | null;
  /** Warehouse it left from. */
  warehouse?: { id: number; name: string };
  sent_at: string;
  items: { order_item_id: number; quantity: number }[];
}

/** One attempt to pay the order online. */
export interface OrderPayment {
  id: number;
  status: 'open' | 'processing' | 'paid' | 'expired' | 'failed';
  amount: number;
  refunded_amount: number;
  /** What can still be returned through the gateway. */
  refundable: number;
  /** Returned money, newest first. */
  refunds?: { id: number; amount: number; status: 'pending' | 'succeeded' | 'failed'; note: string | null; created_by: string | null; created_at: string }[];
  currency: string;
  /** Paid in the test mode of the gateway - no real money. */
  is_test: boolean;
  /** Money that belongs back to the buyer, or an order that has to be put right. */
  problem: 'canceled' | 'duplicate' | 'amount' | 'dispute' | 'lost' | null;
  /** Page of the payment at the gateway. */
  gateway_url: string | null;
  created_at: string;
  paid_at: string | null;
}

/** VAT of an order at one rate. */
export interface VatRow {
  rate: number;
  base: number;
  vat: number;
}

/** Amounts of an edited order (POST shop/orders/quote). */
export interface OrderQuote {
  totals: Pick<Order, 'total_amount' | 'discount_amount' | 'shipping_amount' | 'tax_amount' | 'final_amount'> & { payment_fee: number; rounding_amount?: number };
  vat: VatRow[];
  /** Why the chosen coupon cannot be used (null = it can, or none is chosen). */
  coupon_problem: { reason: string; min_order_amount: number } | null;
}

/** Buyer contact stored on the order (ShopOrderResource `contact`). */
export interface OrderContact {
  first_name: string | null;
  last_name: string | null;
  full_name: string;
  email: string | null;
  phone: string | null;
  company: string | null;
  ico?: string | null;
  dic?: string | null;
}

export interface OrderItem {
  id?: number;
  order_id?: number;
  product_id: number;
  product_name: string;
  /** Names in the language of the order (null = the same). */
  buyer_product_name?: string | null;
  buyer_variant_name?: string | null;
  product_variant_id?: number | null;
  variant_name?: string;
  /** Codes of the goods for a scanner (detail only). */
  sku?: string | null;
  ean?: string | null;
  display_name?: string;
  quantity: number;
  /** Pieces that came back to the stock / were written off. */
  restocked_quantity?: number;
  discarded_quantity?: number;
  unit_price: number;
  vat_rate: number;
  total_price: number;
  created_at?: string;
  _delete?: boolean;
}

export interface Customer {
  id: number;
  email: string;
  first_name: string;
  last_name: string;
  full_name: string;
  phone?: string;
  company?: string;
  ico?: string | null;
  dic?: string | null;
  address?: string;
  city?: string;
  postal_code?: string;
  country?: string;
  is_active: boolean;
  total_spent: number;
  notes?: string;
  created_at: string;
  updated_at: string;
}

export interface Product {
  id: number;
  name: string;
  sku: string;
  stock_quantity: number;
  prices?: ProductPrices | null;
  variants?: ProductVariant[];
}

/** Prices of a product or a variant (ShopProductResource). */
export interface ProductPrices {
  vat_rate: number | string;
  price_eur_with_vat: number | string;
  price_eur_without_vat: number | string;
  /** Prices with VAT in the other currencies. */
  currency_prices?: CurrencyPrices;
}

/** One choice of the product select of an order line: a product without variants, or a variant. */
export interface OrderItemChoice {
  /** 'p<id>' = product, 'v<id>' = variant. */
  key: string;
  label: string;
  product_id: number;
  product_variant_id: number | null;
  product_name: string;
  variant_name: string;
  /** With VAT in the currency of the order. */
  unit_price: number;
  vat_rate: number;
  /** The goods have no price in the currency of the order. */
  unpriced?: boolean;
}

export interface ProductVariant {
  id: number;
  product_id: number;
  variant_name: string;
  product_name?: string;
  sku_variant?: string;
  prices?: ProductPrices | null;
  stock_quantity: number;
}

export interface PaymentMethod {
  id: number;
  code: string;
  name: string;
  description?: string;
  is_active: boolean;
}

export interface ShippingMethod {
  id: number;
  code: string;
  name: string;
  description?: string;
  base_price: number;
  requires_pickup_point?: boolean;
  /** 'store' = picked up in the shop, the order needs no address. */
  shipping_type?: string;
  /** Countries it delivers to (none = everywhere). */
  countries?: string[] | null;
  currency_prices?: CurrencyPrices;
  /** The carrier collects cash on delivery. */
  allows_cod?: boolean;
  is_active: boolean;
}

/** What the form of an order offers (GET shop/orders/form-options). */
/** Goods of an order waiting in one warehouse. */
export interface OrderSource {
  id: number;
  name: string;
  items: { id: number; pieces: number }[];
}

export interface OrderFormOptions {
  payment_methods: PaymentMethod[];
  shipping_methods: ShippingMethod[];
  coupons: Coupon[];
  /** Stores of the shop with the pickup. */
  pickup_stores?: { id: number; name: string; address: string | null }[];
  /** False = new orders are without VAT (E-shop → Kind of the e-shop). */
  vat_payer?: boolean;
}

export interface Coupon {
  id: number;
  code: string;
  description?: string;
  discount_type: string;
  discount_value: number;
  max_usage?: number;
  usage_count: number;
  min_order_amount?: number;
  applies_to: string;
  is_active: boolean;
  /** Days of the installation ("2026-12-31"), the last one valid as a whole - for display. */
  valid_from?: string | null;
  valid_until?: string | null;
  /** The same bounds as moments (UTC ISO) - for any check of validity (audit 2026-12-03 R1). */
  valid_from_at?: string | null;
  valid_until_at?: string | null;
  currency_prices?: CurrencyPrices;
}
