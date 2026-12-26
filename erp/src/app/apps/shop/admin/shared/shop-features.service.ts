/**
 * @file shop-features.service.ts
 * @path src/app/apps/shop/admin/shared/shop-features.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Which parts of the e-shop this installation uses (E-shop → Kind of the e-shop): the forms leave out what is switched off.
 * @dependencies AuthService (the session lists the switched-off pages, API ShopFeatures)
 */

import { Injectable, inject } from '@angular/core';

import { AuthService } from '../../../../core/auth/auth.service';

/** A part of the e-shop that can be switched off, named by its main admin page (API ShopFeatures::PAGES). */
export type ShopFeaturePage = 'attributes' | 'suppliers' | 'stock' | 'manufacturers' | 'coupons' | 'warehouses' | 'invoices' | 'transfers' | 'reports' | 'related' | 'parameters' | 'downloads' | 'reviews' | 'favorites' | 'cart-reminders';

@Injectable({ providedIn: 'root' })
export class ShopFeaturesService {
  private readonly auth = inject(AuthService);

  /**
   * @description Whether a part is used.
   * @param page Its main admin page.
   */
  on(page: ShopFeaturePage): boolean {
    return this.auth.isPageOn('shop', page);
  }
}
