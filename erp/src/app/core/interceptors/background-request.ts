/**
 * @file background-request.ts
 * @path src/app/core/interceptors/background-request.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Context token of a request that runs in the background of a shown page (a part
 *   of a dashboard reloading, a filter of a chart, polling): the LoadingInterceptor does not count
 *   it, so the overlay "Načítání dat" never covers the whole page for it - the part shows its own
 *   loading state (a dimmed chart, a skeleton) instead.
 * @usage `DataHandler.getInBackground(url)` (context backgroundContext()).
 * @dependencies @angular/common/http
 */

import { HttpContext, HttpContextToken } from '@angular/common/http';

/** @description True = the request does not show the global loading overlay. */
export const BACKGROUND_REQUEST = new HttpContextToken<boolean>(() => false);

/**
 * @description A new context of such a request (one per request - a context is mutable, an
 *   interceptor may add its own token to it).
 * @returns HttpContext with BACKGROUND_REQUEST = true.
 */
export function backgroundContext(): HttpContext {
  return new HttpContext().set(BACKGROUND_REQUEST, true);
}
