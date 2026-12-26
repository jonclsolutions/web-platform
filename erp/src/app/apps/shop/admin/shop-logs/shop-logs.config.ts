/**
 * @file shop-logs.config.ts
 * @path src/app/apps/shop/admin/shop-logs/shop-logs.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Audit log of the e-shop (shop_logs): catalogue, orders, payments, customers, coupons,
 *   shipping and payment methods, texts of the e-shop.
 * @dependencies AuditLogPageConfig (admin/components/audit-log-page).
 */

import { AuditLogPageConfig } from '../../../../admin/components/audit-log-page/audit-log-page.config';

/** @description Configuration of the log page (route data `auditLog`). */
export const SHOP_AUDIT_LOG: AuditLogPageConfig = {
  endpoint: 'shop/logs',
  section: 'shop-logs',
  reportPermission: 'shop-view-logs',
  eventTypes: [
    'create', 'update', 'delete', 'soft_delete', 'hard_delete', 'soft_delete_bulk',
    'hard_delete_bulk', 'restore', 'force_delete_all', 'import', 'export', 'payment', 'payment_problem',
    'payment_refund', 'payment_dispute', 'payment_reminder', 'auto_cancel', 'anonymize',
    'personal_data_export', 'error', 'maintenance_status_changed', 'unauthorized_maintenance_toggle_attempt',
  ],
  // Every module and event the API writes (ShopLogTest compares them with its code).
  modules: [
    'ShopProduct', 'ShopCategory', 'ShopManufacturer', 'ShopAttribute', 'ShopStock', 'ShopStocktake', 'ShopWarehouse', 'ShopInvoice', 'ShopPurchaseOrder', 'ShopSupplier',
    'ShopOrder', 'ShopOrder (Checkout)', 'ShopOrder (Unpaid)', 'ShopPayment', 'ShopPayment (Refund)', 'ShopWithdrawal', 'ShopComplaint',
    'ShopCustomer', 'ShopReview', 'ShopCoupon', 'ShopShippingMethod', 'ShopPaymentMethod', 'Shop',
  ],
};
