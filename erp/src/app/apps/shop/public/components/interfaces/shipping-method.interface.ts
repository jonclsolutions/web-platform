/**
 * @file shipping-method.interface.ts
 * @path src/app/apps/shop/public/components/interfaces/shipping-method.interface.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A shipping method of the public checkout of the e-shop (with the countries it
 *   delivers to).
 * @dependencies None (plain types).
 */

export interface ShippingMethod {
  id: number;
  name: string;
  base_price: number;
  description: string;
  /** 'store' = picked up in the shop, no address of the buyer. */
  shipping_type?: string;
  /** ISO codes of the countries the method delivers to (empty / missing = everywhere, an old method). */
  countries?: string[];
  /** The buyer has to say which pickup point of the carrier. */
  requires_pickup_point?: boolean;
  delivery_days_min?: number | null;
  delivery_days_max?: number | null;
}
