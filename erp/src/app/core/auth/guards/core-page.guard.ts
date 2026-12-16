/**
 * @file core-page.guard.ts
 * @path src/app/core/auth/guards/core-page.guard.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Route guard of an optional core page (`data.corePage`): a page switched off in the
 *   repository (core-pages.ts) does not match, so its address ends on the 404 page of the admin
 *   like any unknown one. The API twin is the middleware `core.page`.
 * @dependencies core-pages.ts
 */

import { CanMatchFn } from '@angular/router';
import { CORE_PAGE_KEY, hasCorePage } from '../../config/core-pages';

/**
 * @description Lets the route match only when its core page is switched on.
 * @usage `canMatch: [corePageGuard], data: { [CORE_PAGE_KEY]: 'calendar' }`.
 * @param route Route being matched.
 * @returns Whether the page exists.
 */
export const corePageGuard: CanMatchFn = route => hasCorePage(String(route.data?.[CORE_PAGE_KEY] ?? ''));
