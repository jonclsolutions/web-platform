/**
 * @file project-portal-search.spec.ts
 * @path src/app/apps/project-portal/admin/project-portal-search.spec.ts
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

describe('ProjectPortalSearch (admin search)', () => {
  /** The pages of this application with the labels of a language. */
  const pagesIn = (core: any, own: any): SearchPage[] => {
    const texts: Record<string, string> = { ...(core['admin-layout'] ?? {}), ...(own['admin-layout'] ?? {}) };
    return buildSearchPages(['project-portal'], (module, path) => `/admin/${module}/${path}`, key => texts[key] ?? key, () => 'project-portal');
  };

  /**
   * @description Every page has its label in both languages; its name (as people write it) opens it first.
   * @input the pages in cz / en; queries nastavení portálu, obchodní leady, logy portálu / portal settings, sales leads, portal logs
   * @output labels are not keys; the expected page first
   */
  it('finds its pages by their names', () => {
    const cz = pagesIn(adminCz, appCz);
    const en = pagesIn(adminEn, appEn);
    expect(cz.length).toBeGreaterThan(0);
    for (const page of [...cz, ...en]) expect(page.title).withContext(page.url).not.toMatch(/^nav_/);
    for (const [query, url] of Object.entries<string>({'nastavení portálu': '/admin/project-portal/settings', 'obchodní leady': '/admin/project-portal/sales-leads', 'logy portálu': '/admin/project-portal/logs'})) expect(searchPages(query, cz)[0]?.url).withContext(query).toBe(url);
    for (const [query, url] of Object.entries<string>({'portal settings': '/admin/project-portal/settings', 'sales leads': '/admin/project-portal/sales-leads', 'portal logs': '/admin/project-portal/logs'})) expect(searchPages(query, en)[0]?.url).withContext(query).toBe(url);
  });
});
