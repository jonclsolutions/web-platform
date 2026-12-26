/**
 * @file shop.app.ts
 * @path src/app/apps/shop/shop.app.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manifest of the e-shop (public shop and checkout, catalogue, orders, customers, coupons, shipping and payment) - what the core needs to know about it (apps.registry.ts).
 * @dependencies AppManifest; its admin and public route tables.
 */

import type { AppManifest } from '../app-manifest';
import { SHOP_PUBLIC_ROUTES, SHOP_PUBLIC_AREA } from './public/shop-public.routes';

export const SHOP_APP: AppManifest = {
  id: 'shop',
  icon: 'cart',
  color: 'emerald',
  nameKey: 'module_shop',
  descriptionKey: 'app_description_shop',
  tabPermission: 'view-eshop',
  adminI18n: true,
  nav: [
    {
      key: 'shop-overview', labelKey: 'nav_group_overview',
      items: [
        { path: 'welcome-page', permission: 'shop-welcome-page-view', labelKey: 'nav_welcome', keywords: ['vítejte', 'úvod', 'welcome'], icon: 'home' },
        { path: 'dashboard', permission: 'shop-view-dashboard', labelKey: 'nav_shop_dashboard', keywords: ['nástěnka', 'tržby', 'prodeje', 'statistiky', 'dashboard', 'revenue', 'sales'], icon: 'bar-chart' },
        { path: 'reports', permission: 'shop-view-reports', labelKey: 'nav_shop_reports', keywords: ['nejprodávanější', 'ležáky', 'hodnota skladu', 'marže', 'reporty', 'best sellers', 'idle stock', 'stock value', 'margin', 'reports'], icon: 'activity' },
        { path: 'kind', permission: 'shop-sales-settings-view', labelKey: 'nav_shop_kind', keywords: ['typ e-shopu', 'jednotlivec', 'živnostník', 'osvč', 'firma', 'neplátce dph', 'zapnout funkce', 'vypnout funkce', 'kind of the shop', 'features', 'sole trader', 'vat payer'], icon: 'layout' },
      ],
    },
    {
      key: 'shop-catalog', labelKey: 'nav_group_catalog',
      items: [
        { path: 'products', permission: 'shop-products-view', labelKey: 'nav_products', keywords: ['produkty', 'zboží', 'sklad', 'ceny', 'varianty', 'products', 'goods', 'stock', 'prices'], icon: 'shopping-bag' },
        { path: 'categories', permission: 'shop-categories-view', labelKey: 'nav_categories', keywords: ['kategorie', 'třídění', 'categories'], icon: 'folder' },
        { path: 'attributes', permission: 'shop-products-view', labelKey: 'nav_attributes', keywords: ['vlastnosti', 'barvy', 'velikosti', 'varianty', 'číselník', 'attributes', 'colours', 'sizes', 'options'], icon: 'tag' },
        { path: 'manufacturers', permission: 'shop-products-view', labelKey: 'nav_manufacturers', keywords: ['výrobci', 'značky', 'bezpečnost výrobků', 'gpsr', 'odpovědná osoba', 'manufacturers', 'brands', 'product safety'], icon: 'shield' },
        { path: 'suppliers', permission: 'shop-suppliers-view', labelKey: 'nav_suppliers', keywords: ['dodavatelé', 'suppliers', 'vendors'], icon: 'briefcase' },
      ],
    },
    {
      key: 'shop-stock', labelKey: 'nav_group_stock',
      items: [
        { path: 'stock', permission: 'shop-stock-view', labelKey: 'nav_stock', keywords: ['sklad', 'zásoby', 'stav skladu', 'příjem zboží', 'naskladnění', 'odpis', 'stock', 'inventory', 'warehouse', 'receipt'], icon: 'box' },
        { path: 'stock-movements', permission: 'shop-stock-view', labelKey: 'nav_stock_movements', keywords: ['skladové pohyby', 'historie skladu', 'výdej', 'stock movements', 'stock history'], icon: 'list' },
        { path: 'purchase-orders', permission: 'shop-purchases-view', labelKey: 'nav_purchase_orders', keywords: ['objednávky u dodavatelů', 'nákup zboží', 'doobjednat', 'doplnění skladu', 'purchase orders', 'reorder', 'restock'], icon: 'truck' },
        { path: 'stocktakes', permission: 'shop-stock-view', labelKey: 'nav_stocktakes', keywords: ['inventura', 'inventury', 'počítání zboží', 'manko', 'stock-taking', 'inventory count'], icon: 'clipboard' },
        { path: 'warehouses', permission: 'shop-stock-view', labelKey: 'nav_warehouses', keywords: ['sklady', 'prodejny', 'pobočky', 'kamenný obchod', 'výdejna', 'warehouses', 'stores', 'branches'], icon: 'building' },
      ],
    },
    {
      key: 'shop-transactions', labelKey: 'nav_group_transactions',
      items: [
        { path: 'orders', permission: 'shop-orders-view', labelKey: 'nav_orders', keywords: ['objednávky', 'nákupy', 'stav objednávky', 'orders', 'purchases'], icon: 'credit-card' },
        { path: 'invoices', permission: 'shop-invoices-view', labelKey: 'nav_invoices', keywords: ['faktury', 'fakturace', 'daňové doklady', 'dobropis', 'opravný doklad', 'dph', 'účetnictví', 'invoices', 'invoicing', 'tax documents', 'credit notes'], icon: 'file-text' },
        { path: 'withdrawals', permission: 'shop-orders-view', labelKey: 'nav_withdrawals', keywords: ['odstoupení od smlouvy', 'vrácení zboží', 'vrácení peněz', 'withdrawal', 'returns', 'refund'], icon: 'file-lines' },
        { path: 'complaints', permission: 'shop-orders-view', labelKey: 'nav_complaints', keywords: ['reklamace', 'vady zboží', 'záruka', 'reklamační protokol', 'complaints', 'claims', 'warranty', 'defects'], icon: 'alert' },
        { path: 'coupons', permission: 'shop-coupons-view', labelKey: 'nav_coupons', keywords: ['slevy', 'kupóny', 'slevové kódy', 'akce', 'coupons', 'discounts', 'vouchers'], icon: 'check-square' },
      ],
    },
    {
      key: 'shop-customers', labelKey: 'nav_group_customers',
      items: [
        { path: 'customers', permission: 'shop-customers-view', labelKey: 'nav_customers', keywords: ['zákazníci', 'kupující', 'klienti', 'customers', 'buyers'], icon: 'users' },
        { path: 'reviews', permission: 'shop-reviews-view', labelKey: 'nav_shop_reviews', keywords: ['recenze', 'hodnocení', 'hvězdičky', 'reviews', 'ratings', 'stars'], icon: 'star' },
      ],
    },
    {
      key: 'shop-logistics', labelKey: 'nav_group_logistics',
      items: [
        { path: 'shipping-methods', permission: 'shop-shipping-methods-view', labelKey: 'nav_shipping_methods', keywords: ['doprava', 'doručení', 'dopravci', 'poštovné', 'shipping', 'delivery', 'carriers'], icon: 'truck' },
        { path: 'payment-methods', permission: 'shop-payment-methods-view', labelKey: 'nav_payment_methods', keywords: ['platby', 'platební metody', 'převod', 'karta', 'dobírka', 'payments', 'payment methods'], icon: 'dollar' },
        { path: 'sales-settings', permission: 'shop-sales-settings-view', labelKey: 'nav_sales_settings', keywords: ['měny', 'měna', 'nastavení prodeje', 'koruny', 'eura', 'dph', 'oss', 'vat', 'currencies', 'currency', 'sale settings'], icon: 'settings' },
      ],
    },
    {
      key: 'shop-content', labelKey: 'nav_group_content',
      items: [
        { path: 'edit-eshop', permission: 'shop-edit-eshop-view', labelKey: 'nav_edit_eshop_text', titleKey: 'nav_edit_eshop_title', keywords: ['texty e-shopu', 'obsah e-shopu', 'překlady', 'názvy stránek', 'e-maily', 'média', 'obrázky', 'e-shop texts', 'translations', 'content', 'media'], icon: 'code' },
      ],
    },
    {
      key: 'shop-system', labelKey: 'nav_group_system',
      items: [
        { path: 'logs', permission: 'shop-view-logs', labelKey: 'nav_shop_logs', keywords: ['logy e-shopu', 'záznamy', 'audit', 'shop logs'], icon: 'file-lines' },
      ],
    },
  ],
  maintenance: { endpoint: 'shop/settings', permission: 'shop-set-maintenance-mode', activeField: 'is_shop_active', messageField: 'maintenance_message', showsMessage: true },
  // the order confirmation e-mail opened in the language (?email-template=)
  missingPartLinks: { order_email: '/admin/shop/orders?email-template={lang}' },
  logsPage: 'logs',
  // the window "Jazyky" of the texts of the e-shop (which central languages the e-shop offers)
  languagesPage: 'edit-eshop',
  adminRoutes: () => import('./admin/shop-admin.routes').then(m => m.SHOP_ADMIN_ROUTES),
  publicArea: SHOP_PUBLIC_AREA,
  publicRoutes: SHOP_PUBLIC_ROUTES,
};
