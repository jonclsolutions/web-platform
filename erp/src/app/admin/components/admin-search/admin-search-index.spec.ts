/**
 * @file admin-search-index.spec.ts
 * @path src/app/admin/components/admin-search/admin-search-index.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the pages of the admin search with the REAL menus and keywords
 *   (Czech and English) and the real labels of the core: what people type finds the right page
 *   first (the pages of an application only while it is installed - any may be removed); every
 *   page has keywords; a page the user may not open is never found. (The core
 *   imports no application - the labels of the applications are tested in their own
 *   `*-search.spec.ts`; here their pages are found by their keywords.)
 * @dependencies admin-search-index.ts, admin-navigation.config (real menus), the real admin
 *   texts of the core (assets/i18n/admin).
 */

import { adminModules } from '../../admin-navigation.config';
import { APPS, appById } from '../../../apps/apps.registry';
import { buildSearchPages, searchPages, SearchPage } from './admin-search-index';
import adminCz from '../../../../assets/i18n/admin/cz/cz.json';
import adminEn from '../../../../assets/i18n/admin/en/en.json';
import { useAllCorePages } from '../../../../testing/core-pages';

/** The labels of `admin-layout` of a language (the core and every application). */
function labels(...files: any[]): Record<string, string> {
  return Object.assign({}, ...files.map(file => file['admin-layout'] ?? {}));
}

/** Every page of every module in a language (all allowed). */
function pagesIn(texts: Record<string, string>): SearchPage[] {
  return buildSearchPages(adminModules(), (module, path) => `/admin/${module}/${path}`, key => texts[key] ?? key,
    module => (appById(module) ? module : texts['module_core']) ?? module);
}

describe('admin search pages', () => {
  useAllCorePages();
  let cz: SearchPage[];
  let en: SearchPage[];
  beforeEach(() => {
    cz = pagesIn(labels(adminCz));
    en = pagesIn(labels(adminEn));
  });
  const first = (pages: SearchPage[], query: string) => searchPages(query, pages)[0]?.url;
  const top = (pages: SearchPage[], query: string, count: number) => searchPages(query, pages).slice(0, count).map(page => page.url);
  /** Whether the page of an address is installed (the core, or an installed application - any may be removed). */
  const installed = (url: string) => url.split('/')[2] === 'core' || !!appById(url.split('/')[2]);
  /** The expectations of the installed pages only. */
  const ofInstalled = (expected: Record<string, string>) => Object.entries(expected).filter(([, url]) => installed(url));

  /**
   * @description Typical Czech queries (any form, with or without diacritics) open the right page.
   * @input queries such as jazyky, jazyků, heslo, oprávnění, zákazníci, faktury, gdpr, ico …
   * @output the expected page first
   */
  it('finds the right page for Czech queries', () => {
    const expected: Record<string, string> = {
      'jazyky': '/admin/core/languages', 'jazyků': '/admin/core/languages', 'jazyk': '/admin/core/languages',
      'heslo': '/admin/core/personal-info', 'dvoufázové ověření': '/admin/core/personal-info',
      'oprávnění': '/admin/core/edit-roles', 'opravneni': '/admin/core/edit-roles', 'role': '/admin/core/edit-roles',
      'uživatelé': '/admin/core/administrators', 'účty': '/admin/core/administrators',
      'logy webu': '/admin/web/logs', 'kalendář': '/admin/core/calendar', 'verze': '/admin/core/releases',
      'údržba': '/admin/core/apps', 'gdpr': '/admin/core/edit-legal', 'obchodní podmínky': '/admin/core/edit-legal',
      'ičo': '/admin/core/settings', 'firma': '/admin/core/settings', 'bezpečnost': '/admin/core/security-events',
      'zákazníci': '/admin/shop/customers', 'zakaznik': '/admin/shop/customers', 'faktury': '/admin/shop/invoices', 'ležáky': '/admin/shop/reports', 'recenze': '/admin/shop/reviews',
      'doprava': '/admin/shop/shipping-methods', 'slevy': '/admin/shop/coupons', 'zboží': '/admin/shop/products',
      'platby': '/admin/shop/payment-methods', 'dodavatelé': '/admin/shop/suppliers', 'výrobci': '/admin/shop/manufacturers', 'velikosti': '/admin/shop/attributes',
      'poptávky': '/admin/web/user-request', 'životopisy': '/admin/web/job-applications', 'uchazeči': '/admin/web/job-applications',
      'faq': '/admin/web/edit-website', 'leady': '/admin/project-portal/sales-leads', 'projekty': '/admin/project-portal/projects',
      'šablony': '/admin/js-creator/image-templates', 'externí odkazy': '/admin/core/external-links',
    };
    for (const [query, url] of ofInstalled(expected)) expect(first(cz, query)).withContext(query).toBe(url);
    // ambiguous words list every page they belong to
    const orders = ['/admin/project-portal/sales-orders', '/admin/shop/orders', '/admin/shop/purchase-orders'].filter(installed);
    expect(top(cz, 'objednávky', orders.length).sort()).toEqual(orders);
    const translations = ['/admin/core/languages', '/admin/web/edit-website', '/admin/shop/edit-eshop'].filter(installed);
    expect(top(cz, 'překlady', translations.length)).toEqual(jasmine.arrayWithExactContents(translations));
    expect(searchPages('logy', cz).length).toBeGreaterThanOrEqual(4);
  });

  /**
   * @description English queries - in the English admin and in the Czech one (keywords hold both).
   * @input languages, orders, password, permissions, customers, shipping, translations, invoices
   * @output the expected page first in both languages
   */
  it('finds the right page for English queries in both languages', () => {
    const expected: Record<string, string> = {
      'languages': '/admin/core/languages', 'password': '/admin/core/personal-info', 'permissions': '/admin/core/edit-roles',
      'customers': '/admin/shop/customers', 'shipping': '/admin/shop/shipping-methods', 'invoices': '/admin/shop/invoices',
      'legal': '/admin/core/edit-legal', 'security': '/admin/core/security-events',
    };
    for (const [query, url] of ofInstalled(expected)) {
      expect(first(en, query)).withContext(`en: ${query}`).toBe(url);
      expect(first(cz, query)).withContext(`cz: ${query}`).toBe(url);
    }
  });

  /**
   * @description Every page of every menu has keywords (at least 3); every page of the core a
   *   label in both languages; nothing is found for a word of one letter; a page the user may not
   *   open is never found (the own account is always there).
   * @input all pages; query 'a'; buildSearchPages with only the languages page allowed
   * @output keywords ≥ 3; core labels ≠ their key; []; 'jazyky' finds the languages page (and the
   *   own account - the language of the admin), 'logy' nothing
   */
  it('covers every page and follows the permissions', () => {
    for (const page of [...cz, ...en]) {
      expect(page.keywords.length).withContext(page.url).toBeGreaterThanOrEqual(3);
      if (page.module === 'core') expect(page.title).withContext(page.url).not.toMatch(/^nav_/);
    }
    expect(cz.length).toBe(1 + APPS.reduce((sum, app) => sum + app.nav.flatMap(group => group.items).length, 0) + 15);
    expect(searchPages('a', cz)).toEqual([]);
    const onlyLanguages = buildSearchPages(adminModules(), (module, path) => (path === 'languages' ? '/admin/core/languages' : null), key => key, module => module);
    expect(searchPages('jazyky', onlyLanguages).map(page => page.url)).toEqual(['/admin/core/languages', '/admin/core/personal-info']);
    expect(searchPages('logy', onlyLanguages)).toEqual([]);
  });
});
