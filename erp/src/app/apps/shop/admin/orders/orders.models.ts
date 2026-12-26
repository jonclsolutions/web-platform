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
import { Order, OrderItem, OrderItemChoice, PaymentMethod, Product, ProductPrices, ShippingMethod } from './orders.interface';

/**
 * @description Key of the product select for a line.
 * @param item Line of an order.
 * @returns 'v<id>' of its variant, 'p<id>' of its product, '' when nothing is chosen.
 */
export function orderItemKey(item: Pick<OrderItem, 'product_id' | 'product_variant_id'>): string {
  if (Number(item.product_variant_id)) return `v${item.product_variant_id}`;
  return Number(item.product_id) ? `p${item.product_id}` : '';
}

/** Steps the buyer can be told about by an e-mail (OrderProgress::MAILS of the API). */
export const MAILED_STEPS = ['pay', 'ship', 'cancel', 'refund'];

/** @description Key of the texts of a step: goods picked up in the store are ready, not sent. */
export function orderStepKey(step: string, order: Pick<Order, 'store_pickup' | 'amount_due'>): string {
  // The difference after a change of a paid order is either paid by the buyer or returned to him.
  if (step === 'settle') return (order.amount_due ?? 0) > 0 ? 'settle_paid' : 'settle_returned';
  return step === 'ship' && order.store_pickup ? 'ready' : step;
}

/**
 * @description Whether an order can be sent this way and paid that way (ShopShippingMethod::allowsPayment() of the API): cash on delivery only
 *   with a carrier that collects it, cash only when the goods are picked up in the store.
 */
export function allowsPayment(shipping: ShippingMethod | undefined, payment: PaymentMethod): boolean {
  if (!shipping) return true;
  if (payment.code === 'cash_on_delivery') return !!shipping.allows_cod;
  return payment.code !== 'cash' || shipping.shipping_type === 'store';
}

/** States of an order whose goods are still in the warehouse - they come back by a cancellation, not by a return. */
export const ON_SITE_STATES = ['pending', 'confirmed', 'processing'];

/** @description Pieces of a line the customer still has: ordered - returned to the stock - written off. */
export function heldPieces(item: Pick<OrderItem, 'quantity' | 'restocked_quantity' | 'discarded_quantity'>): number {
  return Math.max(0, Number(item.quantity) - (item.restocked_quantity ?? 0) - (item.discarded_quantity ?? 0));
}

/** @description Pieces of a line in the parcels of an order sent in more parts. */
export function sentPieces(order: Pick<Order, 'shipments'>, item: Pick<OrderItem, 'id'>): number {
  return (order.shipments ?? []).flatMap(shipment => shipment.items).filter(line => line.order_item_id === item.id).reduce((sum, line) => sum + line.quantity, 0);
}

/** @description Pieces of a line that can come back; of an order sent only in part the ones that have left. */
export function returnablePieces(order: Pick<Order, 'status' | 'shipments'>, item: OrderItem): number {
  if (!ON_SITE_STATES.includes(order.status)) return heldPieces(item);
  return Math.max(0, sentPieces(order, item) - (item.restocked_quantity ?? 0) - (item.discarded_quantity ?? 0));
}

/**
 * @description Whether goods of an order can come back: they were sent and the customer still has some.
 * @param order Stored order.
 */
export function canReceiveReturn(order: Order): boolean {
  return !!order.id && (order.items ?? []).some(item => !!item.id && returnablePieces(order, item) > 0);
}

/**
 * @description Choices of the goods picker: every product without variants and every variant.
 *   A variant without its own price has the price of its product; without any price the unit price is
 *   0 and the administrator fills it in.
 * @param products Found products (with prices and variants).
 */
export function orderItemChoices(products: Product[], currency = BASE_CURRENCY): OrderItemChoice[] {
  const priceIn = (prices: ProductPrices | null | undefined) => amountIn(prices?.price_eur_with_vat, prices?.currency_prices, currency);
  // A variant without a price in the currency has the price of its product (the same rule as the API).
  const priced = (own: ProductPrices | null | undefined, product?: ProductPrices | null) => {
    const prices = priceIn(own) === null && product ? product : own;
    return { unit_price: priceIn(prices) ?? 0, vat_rate: Number(prices?.vat_rate ?? 21), unpriced: priceIn(prices) === null };
  };
  const withCode = (name: string, code?: string | null) => (code ? `${name} (${code})` : name);
  return products.flatMap((product): OrderItemChoice[] => product.variants?.length
    ? product.variants.map(variant => ({
      key: `v${variant.id}`, label: withCode(`${product.name} - ${variant.variant_name}`, variant.sku_variant || product.sku), product_id: product.id, product_variant_id: variant.id,
      product_name: product.name, variant_name: variant.variant_name, ...priced(variant.prices, product.prices),
    }))
    : [{ key: `p${product.id}`, label: withCode(product.name, product.sku), product_id: product.id, product_variant_id: null, product_name: product.name, variant_name: '', ...priced(product.prices) }]);
}
