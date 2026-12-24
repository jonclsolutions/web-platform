/**
 * @file orders.models.ts
 * @path src/app/apps/shop/admin/orders/orders.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Pure helpers of the order form: the choices of the product select and the identity
 *   of the lines. The amounts of an order come from the API (POST shop/orders/quote).
 * @dependencies orders.interface.ts
 */

import { BASE_CURRENCY, amountIn } from '../shared/currency-prices';
import { OrderItem, OrderItemChoice, Product, ProductPrices } from './orders.interface';

/**
 * @description Key of the product select for a line.
 * @param item Line of an order.
 * @returns 'v<id>' of its variant, 'p<id>' of its product, '' when nothing is chosen.
 */
export function orderItemKey(item: Pick<OrderItem, 'product_id' | 'product_variant_id'>): string {
  if (Number(item.product_variant_id)) return `v${item.product_variant_id}`;
  return Number(item.product_id) ? `p${item.product_id}` : '';
}

/**
 * @description Choices of the product select: every product without variants and every variant.
 *   A variant without its own price has the price of its product; without any price the unit price is
 *   0 and the administrator fills it in.
 * @param products Products of the administration (with prices and variants).
 */
export function orderItemChoices(products: Product[], currency = BASE_CURRENCY): OrderItemChoice[] {
  const priceIn = (prices: ProductPrices | null | undefined) => amountIn(prices?.price_eur_with_vat, prices?.currency_prices, currency);
  // A variant without a price in the currency has the price of its product (the same rule as the API).
  const priced = (own: ProductPrices | null | undefined, product?: ProductPrices | null) => {
    const prices = priceIn(own) === null && product ? product : own;
    return { unit_price: priceIn(prices) ?? 0, vat_rate: Number(prices?.vat_rate ?? 21), unpriced: priceIn(prices) === null };
  };
  return products.flatMap((product): OrderItemChoice[] => product.variants?.length
    ? product.variants.map(variant => ({
      key: `v${variant.id}`, label: `${product.name} - ${variant.variant_name}`, product_id: product.id, product_variant_id: variant.id,
      product_name: product.name, variant_name: variant.variant_name, ...priced(variant.prices, product.prices),
    }))
    : [{ key: `p${product.id}`, label: product.name, product_id: product.id, product_variant_id: null, product_name: product.name, variant_name: '', ...priced(product.prices) }]);
}
