/**
 * @file core-pages.ts
 * @path src/testing/core-pages.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Optional core pages (core-pages.ts) in the specs. A repository of a client may have
 *   some switched off; a spec that tests them or their links first switches them all on, so the same
 *   specs pass in every repository.
 * @usage `useAllCorePages()` as the first line of a describe; `switchCorePage('calendar', false)`
 *   inside a spec of such a describe.
 * @dependencies Jasmine, CORE_PAGES
 */

import { CORE_PAGES, CorePage } from '../app/core/config/core-pages';

/**
 * @description Switches a core page on / off until the end of the spec (with useAllCorePages()).
 * @param page Page.
 * @param on New state.
 */
export function switchCorePage(page: CorePage, on: boolean): void {
  CORE_PAGES[page] = on;
}

/** @description Every optional core page is on in the specs of the describe; afterwards as in the repository. */
export function useAllCorePages(): void {
  const original = { ...CORE_PAGES };
  beforeEach(() => {
    for (const page of Object.keys(CORE_PAGES) as CorePage[]) switchCorePage(page, true);
  });
  afterEach(() => Object.assign(CORE_PAGES, original));
}
