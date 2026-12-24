/**
 * @file cart-quote.interface.ts
 * @path src/app/apps/shop/public/components/interfaces/cart-quote.interface.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Price of the cart as the API calculates it (POST shop/checkout/quote) - the page only shows
 *   it, so the total on the screen is always the total of the order.
 * @dependencies none
 */

/** Why a line cannot be ordered. */
export type LineProblem = 'unavailable' | 'choose_variant' | 'out_of_stock' | 'no_price';

/** Why a coupon does not apply. */
export type CouponProblem = 'invalid' | 'not_started' | 'expired' | 'used_up' | 'min_amount' | 'other_goods' | 'other_currency' | 'too_many';

/** One line with the price of now. */
export interface QuoteLine {
  product_id: number;
  product_variant_id: number | null;
  quantity: number;
  /** One piece with VAT. */
  unit_price: number;
  price_without_vat: number;
  vat_rate: number;
  total: number;
  problem: LineProblem | null;
}

/** Amounts of the order. */
export interface QuoteTotals {
  total_amount: number;
  discount_amount: number;
  shipping_amount: number;
  payment_fee: number;
  tax_amount: number;
  final_amount: number;
}

/** What is sent to be priced. */
export interface QuoteRequest {
  items: { product_id: number; product_variant_id: number | null; quantity: number }[];
  country?: string | null;
  shipping_method_id?: number | null;
  payment_method_id?: number | null;
  coupon_code?: string | null;
  /** Chosen currency (null = the default one of the shop). */
  currency?: string | null;
}

/** The answer; the amounts are for `shipping_method_id` and `payment_method_id` (the chosen or the first offered ones). */
export interface CartQuote {
  /** Currency of all amounts. */
  currency: string;
  lines: QuoteLine[];
  coupon: { code: string; problem: CouponProblem | null; min_order_amount: number | null } | null;
  /** `missing_to_free` = what is missing to the free shipping (null = never free, or free already). */
  shipping_methods: { id: number; price: number; missing_to_free: number | null }[];
  payment_methods: { id: number; fee: number }[];
  shipping_method_id: number | null;
  payment_method_id: number | null;
  totals: QuoteTotals;
  vat: { rate: number; base: number; vat: number }[];
}
