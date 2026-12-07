/**
 * @file web-maintenance.guard.ts
 * @path src/app/apps/web/public/components/guards/web-maintenance.guard.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Authentication-level guard that intercepts public web routes to verify if
 * the public web is currently active or in maintenance mode. Mirror of
 * shopMaintenanceGuard, but applied ONCE via canActivateChild on the top-level web layout
 * route (app.routes.ts) instead of duplicated per-child route - blocks the entire public
 * web at once, by design.
 * @dependencies
 * - inject: Angular function for dependency injection in functional guards.
 * - Router: Enables redirection to the maintenance page.
 * - PublicDataService: Fetches the current operational status of the web from the API.
 * - RxJS operators: For handling the asynchronous status response.
 * @note The visual text editor of the admin (PublicTextEditorService.active) passes - the pages
 *   can be edited also while the website is in maintenance.
 */

import { inject } from '@angular/core';
import { Router } from '@angular/router';
import { map, catchError, of } from 'rxjs';
import { PublicDataService } from '../../../../../shared/services/public-data.service';
import { stripLanguagePrefix } from '../../../../../shared/utils/language-url';
import { PublicTextEditorService } from '../../../../../public/text-editor/public-text-editor.service';

/** Address of the maintenance page of the public web (the web lives at the domain root). */
export const WEB_MAINTENANCE_URL = '/maintenance';

/**
 * @description Functional route guard ensuring visitors cannot access the public web
 * during maintenance periods.
 * @usage Applied as `canActivateChild` on the root '' route in app.routes.ts.
 * @note Implements a fail-safe strategy: if the API request fails, the user is granted
 * access to prevent the whole public web going dark during a transient outage.
 */
export const webMaintenanceGuard = () => {
  const dataService = inject(PublicDataService);
  const router = inject(Router);

  // The visual text editor of the admin edits the pages also while the website is in maintenance.
  if (inject(PublicTextEditorService).active) {
    return true;
  }

  // Avoid infinite redirection loops by bypassing the guard if already on the maintenance page
  // (Router.url carries the language - `/cs/maintenance`).
  if (stripLanguagePrefix(router.url).split(/[?#]/)[0] === WEB_MAINTENANCE_URL) {
    return true;
  }

  return dataService.getFresh<{ is_web_active: boolean }>('web/public/status').pipe(
    map(res => {
      if (!res.is_web_active) {
        return router.parseUrl(WEB_MAINTENANCE_URL);
      }
      return true;
    }),
    catchError(() => of(true))
  );
};
