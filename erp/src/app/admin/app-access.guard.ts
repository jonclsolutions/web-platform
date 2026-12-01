/**
 * @file app-access.guard.ts
 * @path src/app/admin/app-access.guard.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Guard of the admin of an application (`/admin/<id>/…`, `data.app`): an application
 *   switched off in this installation (API config/apps.php `enabled`, the session lists the ones
 *   that are on) does not exist - the address goes back to the start of the admin; a sysadmin-only
 *   application (`sysadminOnly` of its manifest) refuses every other account like a missing
 *   permission (the 403 page). The pages below still check their own permissions (AuthGuard).
 * @dependencies AuthService (isAppEnabled, role), AuthGuard (denyAccess, SYSADMIN_ROLE_NAME),
 *   apps.registry (appById).
 */

import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { AuthService } from '../core/auth/auth.service';
import { AuthGuard, SYSADMIN_ROLE_NAME } from '../core/auth/guards/auth.guard';
import { appById } from '../apps/apps.registry';

/**
 * @description Lets the admin of an application open only when it is switched on and, for a
 *   sysadmin-only application, only for the sysadmin.
 * @usage `canActivate: [appAccessGuard]` on the route `/admin/<id>` with `data.app`.
 * @param route Snapshot of the route of the application.
 * @param state Router state (the refused URL for the 403 page).
 * @returns true; the URL of the start of the admin (switched off); the decision of
 *   AuthGuard.denyAccess() (sysadmin only).
 */
export const appAccessGuard: CanActivateFn = (route, state) => {
  const auth = inject(AuthService);
  const id = String(route.data?.['app'] ?? '');
  if (!auth.isAppEnabled(id)) {
    return inject(Router).parseUrl('/admin');
  }
  if (appById(id)?.sysadminOnly && auth.getUserRole() !== SYSADMIN_ROLE_NAME) {
    return inject(AuthGuard).denyAccess(route, state.url);
  }
  return true;
};
