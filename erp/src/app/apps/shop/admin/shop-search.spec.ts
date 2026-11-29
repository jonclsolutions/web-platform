/**
 * @file shop-search.spec.ts
 * @path src/app/apps/shop/admin/shop-search.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The pages of this application in the admin search (top bar) with its real labels
 *   (Czech and English): every page has a label in both languages and its name finds it first.
 * @dependencies admin-search-index.ts (core), the menu of the application (registry), the admin
 *   texts of the core and of this application.
 */

import { buildSearchPages, searchPages, SearchPage } from '../../../admin/components/admin-search/admin-search-index';
import adminCz from '../../../../assets/i18n/admin/cz/cz.json';
import adminEn from '../../../../assets/i18n/admin/en/en.json';
import appCz from './i18n/cz.json';
import appEn from './i18n/en.json';

describe('ShopSearch (admin search)', () => {
  /** The pages of this application with the labels of a language. */
  const pagesIn = (core: any, own: any): SearchPage[] => {
    const texts: Record<string, string> = { ...(core['admin-layout'] ?? {}), ...(own['admin-layout'] ?? {}) };
    return buildSearchPages(['shop'], (module, path) => `/admin/${module}/${path}`, key => texts[key] ?? key, () => 'shop');
  };

  /**
   * @description Every page has its label in both languages; its name (as people write it) opens it first.
   * @input the pages in cz / en; queries objednávky e-shopu, způsoby dopravy, texty e-shopu, slevové kupóny / e-shop orders, shipping methods, e-shop texts, discount coupons
   * @output labels are not keys; the expected page first
   */
  it('finds its pages by their names', () => {
    const cz = pagesIn(adminCz, appCz);
    const en = pagesIn(adminEn, appEn);
    expect(cz.length).toBeGreaterThan(0);
    for (const page of [...cz, ...en]) expect(page.title).withContext(page.url).not.toMatch(/^nav_/);
    for (const [query, url] of Object.entries<string>({'objednávky e-shopu': '/admin/shop/orders', 'způsoby dopravy': '/admin/shop/shipping-methods', 'texty e-shopu': '/admin/shop/edit-eshop', 'slevové kupóny': '/admin/shop/coupons'})) expect(searchPages(query, cz)[0]?.url).withContext(query).toBe(url);
    for (const [query, url] of Object.entries<string>({'e-shop orders': '/admin/shop/orders', 'shipping methods': '/admin/shop/shipping-methods', 'e-shop texts': '/admin/shop/edit-eshop', 'discount coupons': '/admin/shop/coupons'})) expect(searchPages(query, en)[0]?.url).withContext(query).toBe(url);
  });
});
