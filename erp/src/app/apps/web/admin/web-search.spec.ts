/**
 * @file web-search.spec.ts
 * @path src/app/apps/web/admin/web-search.spec.ts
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

describe('WebSearch (admin search)', () => {
  /** The pages of this application with the labels of a language. */
  const pagesIn = (core: any, own: any): SearchPage[] => {
    const texts: Record<string, string> = { ...(core['admin-layout'] ?? {}), ...(own['admin-layout'] ?? {}) };
    return buildSearchPages(['web'], (module, path) => `/admin/${module}/${path}`, key => texts[key] ?? key, () => 'web');
  };

  /**
   * @description Every page has its label in both languages; its name (as people write it) opens it first.
   * @input the pages in cz / en; queries logy webu, texty webu, uchazeči, poptávky / web logs, website texts, job applicants, inquiries
   * @output labels are not keys; the expected page first
   */
  it('finds its pages by their names', () => {
    const cz = pagesIn(adminCz, appCz);
    const en = pagesIn(adminEn, appEn);
    expect(cz.length).toBeGreaterThan(0);
    for (const page of [...cz, ...en]) expect(page.title).withContext(page.url).not.toMatch(/^nav_/);
    for (const [query, url] of Object.entries<string>({'logy webu': '/admin/web/logs', 'texty webu': '/admin/web/edit-website', 'uchazeči': '/admin/web/job-applications', 'poptávky': '/admin/web/user-request'})) expect(searchPages(query, cz)[0]?.url).withContext(query).toBe(url);
    for (const [query, url] of Object.entries<string>({'web logs': '/admin/web/logs', 'website texts': '/admin/web/edit-website', 'job applicants': '/admin/web/job-applications', 'inquiries': '/admin/web/user-request'})) expect(searchPages(query, en)[0]?.url).withContext(query).toBe(url);
  });
});
