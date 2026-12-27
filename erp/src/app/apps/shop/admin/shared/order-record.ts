/**
 * @file order-record.ts
 * @path src/app/apps/shop/admin/shared/order-record.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The order a document, a review, a withdrawal or a stock movement belongs to: its number in the detail opens it.
 * @usage `{ key: 'order_number', …, record: ORDER_RECORD }` of the detail columns.
 */

/** Page of the orders and the field with the id of the order. */
export const ORDER_RECORD = { route: '/admin/shop/orders', idKey: 'order_id' };
