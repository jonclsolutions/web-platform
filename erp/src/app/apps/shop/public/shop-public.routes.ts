/**
 * @file shop-public.routes.ts
 * @path src/app/apps/shop/public/shop-public.routes.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Public routes of the e-shop: catalogue, product detail, cart, checkout and the
 *   shared legal pages in the e-shop layout (/shop/...) with its own 404, and the maintenance page
 *   (/shop/maintenance - outside the e-shop layout and its maintenance guard).
 * @note The maintenance route MUST stay BEFORE the 'shop' route: otherwise /shop/maintenance would
 *   end in the 404 of the e-shop (guarded, so a redirect loop while the e-shop is off).
 * @note The maintenance page and the 404 carry SEO_NOINDEX_DATA (search engines do not list them).
 * @usage `publicRoutes` of SHOP_APP (shop.app.ts), composed by app.routes.ts.
 */

import { Routes } from '@angular/router';
import { shopMaintenanceGuard } from './components/guards/shop-maintenance.guard';
import { publicNotFoundRoute } from '../../../public/not-found/public-not-found.config';
import { PUBLIC_AREA_DATA, PublicArea } from '../../../public/public-area';
import { legalPageRoute } from '../../../public/legal/legal-page/legal-page.config';
import { SEO_NOINDEX_DATA } from '../../../shared/utils/seo-route-data';

/** Public area of the e-shop: its translations, home page and the light look of the shared pages. */
export const SHOP_PUBLIC_AREA: PublicArea = { translationModule: 'shop', path: 'shop', theme: 'light' };

export const SHOP_PUBLIC_ROUTES: Routes = [
  {
    path: 'shop/maintenance',
    title: 'shop.shop-maintenance',
    data: { [SEO_NOINDEX_DATA]: true },
    loadComponent: () => import('./shop-maintenance/shop-maintenance.component').then(m => m.ShopMaintenanceComponent)
  },
  {
    path: 'shop',
    data: { [PUBLIC_AREA_DATA]: SHOP_PUBLIC_AREA },
    loadComponent: () => import('./shop-layout/shop-layout.component').then(m => m.ShopLayoutComponent),
    children: [
      { path: '', redirectTo: 'catalog', pathMatch: 'full' },
      {
        path: 'catalog',
        title: 'shop.catalog',
        canActivate: [shopMaintenanceGuard],
        loadComponent: () => import('./catalog/catalog.component').then(m => m.CatalogComponent)
      },
      {
        path: 'products/:slugOrId',
        title: 'shop.product-detail',
        canActivate: [shopMaintenanceGuard],
        loadComponent: () => import('./product-detail/product-detail.component').then(m => m.ProductDetailComponent)
      },
      {
        path: 'cart',
        title: 'shop.cart',
        canActivate: [shopMaintenanceGuard],
        loadComponent: () => import('./cart/cart.component').then(m => m.CartComponent)
      },
      // Only the goods of this browser - nothing for search engines.
      {
        path: 'favorites',
        title: 'shop.favorites',
        data: { [SEO_NOINDEX_DATA]: true },
        canActivate: [shopMaintenanceGuard],
        loadComponent: () => import('./favorites/favorites.component').then(m => m.FavoritesComponent)
      },
      {
        path: 'checkout',
        title: 'shop.checkout',
        canActivate: [shopMaintenanceGuard],
        loadComponent: () => import('./checkout/checkout.component').then(m => m.CheckoutComponent)
      },
      // Page of an order by the link of its e-mails (the key is the fragment) - also in maintenance, never in search engines.
      {
        path: 'order/:number',
        title: 'shop.order',
        data: { [SEO_NOINDEX_DATA]: true },
        loadComponent: () => import('./order/order.component').then(m => m.OrderComponent)
      },
      // Withdrawal from the contract - no maintenance guard: the law wants it available all the time.
      {
        path: 'withdrawal',
        title: 'shop.withdrawal',
        loadComponent: () => import('./withdrawal/withdrawal.component').then(m => m.WithdrawalComponent)
      },
      // Shared legal pages of the core (public/legal), in the e-shop layout and translations.
      legalPageRoute('shop', 'tos'),
      legalPageRoute('shop', 'gdpr'),
      // the e-shop measures with consent - the cookies policy (linked from its cookie bar)
      legalPageRoute('shop', 'cookies'),
      // how the e-shop meets the accessibility requirements (Act No. 424/2023 Coll.), linked once it is published
      legalPageRoute('shop', 'accessibility'),
      // Unknown /shop/... URL - LAST child of the e-shop (404 in the e-shop layout and language).
      publicNotFoundRoute('shop', { canActivate: [shopMaintenanceGuard] })
    ]
  },
];
