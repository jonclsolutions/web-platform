/**
 * @file shop-admin.routes.ts
 * @path src/app/apps/shop/admin/shop-admin.routes.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Admin pages of the e-shop, below `/admin/shop/` (inside AdminLayoutComponent,
 *   AuthGuard checks `data.permission` of every page). Each page is loaded on its first visit.
 * @usage `adminRoutes` of SHOP_APP (shop.app.ts); `help` = id of the page of the internal manual
 *   (api/app/Apps/Shop/Resources/knowledge-base).
 */

import { Routes } from '@angular/router';
import { SHOP_AUDIT_LOG } from './shop-logs/shop-logs.config';
import { unsavedTextsGuard } from '../../../admin/components/translation-editor/unsaved-texts.guard';

export const SHOP_ADMIN_ROUTES: Routes = [
  { path: '', redirectTo: 'dashboard', pathMatch: 'full' },
  { path: 'dashboard', loadComponent: () => import('./dashboard/dashboard.component').then(m => m.DashboardComponent), data: { help: 'shop-dashboard', permission: 'shop-view-dashboard' } },
  { path: 'products', loadComponent: () => import('./products/products.component').then(m => m.ProductsComponent), data: { help: 'shop-products', permission: 'shop-products-view' } },
  { path: 'categories', loadComponent: () => import('./categories/categories.component').then(m => m.CategoriesComponent), data: { help: 'shop-categories', permission: 'shop-categories-view' } },
  { path: 'orders', loadComponent: () => import('./orders/orders.component').then(m => m.OrdersComponent), data: { help: 'shop-orders', permission: 'shop-orders-view' } },
  { path: 'withdrawals', loadComponent: () => import('./withdrawals/withdrawals.component').then(m => m.WithdrawalsComponent), data: { help: 'shop-withdrawals', permission: 'shop-orders-view' } },
  { path: 'stock', loadComponent: () => import('./stock/stock.component').then(m => m.StockComponent), data: { help: 'shop-stock', permission: 'shop-stock-view' } },
  { path: 'invoices', loadComponent: () => import('./invoices/invoices.component').then(m => m.InvoicesComponent), data: { help: 'shop-invoices', permission: 'shop-invoices-view' } },
  { path: 'reviews', loadComponent: () => import('./reviews/reviews.component').then(m => m.ReviewsComponent), data: { help: 'shop-reviews', permission: 'shop-reviews-view' } },
  { path: 'reports', loadComponent: () => import('./reports/reports.component').then(m => m.ReportsComponent), data: { help: 'shop-reports', permission: 'shop-view-reports' } },
  { path: 'warehouses', loadComponent: () => import('./warehouses/warehouses.component').then(m => m.WarehousesComponent), data: { help: 'shop-warehouses', permission: 'shop-stock-view' } },
  { path: 'stock-movements', loadComponent: () => import('./stock-movements/stock-movements.component').then(m => m.StockMovementsComponent), data: { help: 'shop-stock-movements', permission: 'shop-stock-view' } },
  { path: 'stocktakes', loadComponent: () => import('./stocktakes/stocktakes.component').then(m => m.StocktakesComponent), data: { help: 'shop-stocktakes', permission: 'shop-stock-view' } },
  { path: 'customers', loadComponent: () => import('./customers/customers.component').then(m => m.CustomersComponent), data: { help: 'shop-customers', permission: 'shop-customers-view' } },
  { path: 'shipping-methods', loadComponent: () => import('./shipping-methods/shipping-methods.component').then(m => m.ShippingMethodsComponent), data: { help: 'shop-shipping-methods', permission: 'shop-shipping-methods-view' } },
  { path: 'payment-methods', loadComponent: () => import('./payment-methods/payment-methods.component').then(m => m.PaymentMethodsComponent), data: { help: 'shop-payment-methods', permission: 'shop-payment-methods-view' } },
  { path: 'sales-settings', loadComponent: () => import('./sales-settings/sales-settings.component').then(m => m.SalesSettingsComponent), data: { help: 'shop-sales-settings', permission: 'shop-sales-settings-view' } },
  { path: 'kind', loadComponent: () => import('./shop-kind/shop-kind.component').then(m => m.ShopKindComponent), data: { help: 'shop-kind', permission: 'shop-sales-settings-view' } },
  { path: 'attributes', loadComponent: () => import('./attributes/attributes.component').then(m => m.AttributesComponent), data: { help: 'shop-attributes', permission: 'shop-products-view' } },
  { path: 'manufacturers', loadComponent: () => import('./manufacturers/manufacturers.component').then(m => m.ManufacturersComponent), data: { help: 'shop-manufacturers', permission: 'shop-products-view' } },
  { path: 'complaints', loadComponent: () => import('./complaints/complaints.component').then(m => m.ComplaintsComponent), data: { help: 'shop-complaints', permission: 'shop-orders-view' } },
  { path: 'purchase-orders', loadComponent: () => import('./purchase-orders/purchase-orders.component').then(m => m.PurchaseOrdersComponent), data: { help: 'shop-purchase-orders', permission: 'shop-purchases-view' } },
  { path: 'suppliers', loadComponent: () => import('./suppliers/suppliers.component').then(m => m.SuppliersComponent), data: { help: 'shop-suppliers', permission: 'shop-suppliers-view' } },
  { path: 'coupons', loadComponent: () => import('./coupons/coupons.component').then(m => m.CouponsComponent), data: { help: 'coupons', permission: 'shop-coupons-view' } },
  { path: 'logs', loadComponent: () => import('../../../admin/components/audit-log-page/audit-log-page.component').then(m => m.AuditLogPageComponent), data: { help: 'shop-logs', permission: 'shop-view-logs', auditLog: SHOP_AUDIT_LOG } },
  // unsavedTextsGuard: leaving the texts with unsaved edits asks first (as the texts of the website)
  { path: 'edit-eshop', loadComponent: () => import('./edit-eshop/edit-eshop.component').then(m => m.EditEshopComponent), canDeactivate: [unsavedTextsGuard], data: { help: 'edit-eshop', permission: 'shop-edit-eshop-view' } },
  { path: 'welcome-page', loadComponent: () => import('./shop-welcome-page/shop-welcome-page.component').then(m => m.ShopWelcomePageComponent), data: { help: 'shop-welcome-page', permission: 'shop-welcome-page-view' } },
];
