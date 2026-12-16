/**
 * @file core-pages.ts
 * @path src/app/core/config/core-pages.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The optional pages of the core this repository has: true = on, false = the page does
 *   not exist - no menu item, address, links to it or manual. The code stays, so a small website of
 *   a client shares the same core as the platform.
 *   - calendar:  Core → Kalendář,
 *   - apps:      Core → Aplikace (the maintenance switch stays on the dashboards),
 *   - languages: Core → Jazyky; false = everything is only in Czech - no window "Jazyky" of the
 *     texts and no language switch of the administration.
 * @usage `hasCorePage('calendar')`; a route `data: { [CORE_PAGE_KEY]: 'calendar' }` +
 *   `canMatch: [corePageGuard]`; specs `useAllCorePages()` (src/testing/core-pages.ts).
 * @note A choice of the REPOSITORY - change it together with api/config/core_pages.php (the API test
 *   CorePagesTest compares both files; it reads the three lines below as text).
 * @dependencies none
 */

/** An optional page of the core (= its path below /admin/core/). */
export type CorePage = 'calendar' | 'apps' | 'languages';

/** Switches of the optional pages of the core. */
export const CORE_PAGES: Record<CorePage, boolean> = {
  calendar: true,
  apps: true,
  languages: true,
};

/** Key in the `data` of a route naming its optional core page. */
export const CORE_PAGE_KEY = 'corePage';

/**
 * @description Whether the repository has a page of the core.
 * @param page Path below /admin/core/ (a page without a switch is always on).
 */
export function hasCorePage(page: string): boolean {
  return (CORE_PAGES as Record<string, boolean | undefined>)[page] ?? true;
}
