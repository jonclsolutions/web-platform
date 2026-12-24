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
  total_amount: number;
  shipping_amount: number;
  /** Fee of the payment (cash on delivery) with VAT. */
  payment_fee?: number;
  /** VAT by rate, shipping and fee included. */
  vat?: VatRow[];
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
  /** Pickup point of the carrier the buyer chose. */
  pickup_point?: string | null;
  notes?: string | null;
  /** Consent with the terms and conditions: time, the accepted wording (last change) and its SHA-256. */
  terms_accepted_at?: string | null;
  terms_version?: string | null;
  terms_hash?: string | null;
  /** When the payment reminder of an unpaid bank transfer was sent (null = not sent). */
  payment_reminder_sent_at?: string | null;
  /** When the buyer withdrew from the contract online (detail only, null = not). */
  withdrawal_at?: string | null;
  items: OrderItem[];
  items_count?: number;
  paid_at?: string;
  shipped_at?: string;
  delivered_at?: string;
  created_at?: string;
  updated_at?: string;
  deleted_at?: string;
}

/** VAT of an order at one rate. */
export interface VatRow {
  rate: number;
  base: number;
  vat: number;
}

/** Amounts of an edited order (POST shop/orders/quote). */
export interface OrderQuote {
  totals: Pick<Order, 'total_amount' | 'discount_amount' | 'shipping_amount' | 'tax_amount' | 'final_amount'> & { payment_fee: number };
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
  product_variant_id?: number | null;
  variant_name?: string;
  display_name?: string;
  quantity: number;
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
  attribute_1_name?: string;
  attribute_1_value?: string;
  attribute_2_name?: string;
  attribute_2_value?: string;
  sku_variant?: string;
  prices?: ProductPrices | null;
  stock_quantity: number;
}

export interface PaymentMethod {
  id: number;
  code: string;
  name: string;
  description?: string;
  price: number;
  is_active: boolean;
}

export interface ShippingMethod {
  id: number;
  code: string;
  name: string;
  description?: string;
  base_price: number;
  allows_cod: boolean;
  requires_pickup_point?: boolean;
  cod_price: number;
  currency_prices?: CurrencyPrices;
  is_active: boolean;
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
