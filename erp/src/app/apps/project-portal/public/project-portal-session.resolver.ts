/**
 * @file project-portal-session.resolver.ts
 * @path src/app/apps/project-portal/public/project-portal-session.resolver.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Runs before /projects/:token/<section> (once - not again when the client moves
 *   between the sections). Asks the API (the session is an HttpOnly cookie that JavaScript cannot
 *   read): 200 = the project goes to the layout (route data `project`), 401 / any other error =
 *   redirect to the login of the same project. `?access=` and the section (`?section=` or the
 *   section of the address) survive the redirect. UX only - the API still checks the session on
 *   every request.
 *   `?confirm-email=` (link of the e-mail confirming a new address, VP-09) is used first - it needs
 *   no session: the API confirms it, then My account opens with `?email=confirmed|invalid` (after
 *   the sign-in when there is no session; the login page shows the result too).
 * @dependencies PublicDataService, maintenance/portal-maintenance, portal.models
 */

import { inject } from '@angular/core';
import { RedirectCommand, ResolveFn, Router } from '@angular/router';
import { EMPTY, catchError, map, of } from 'rxjs';
import { PublicDataService } from '../../../shared/services/public-data.service';
import { SKIP_ADMIN_AUTH_CONTEXT } from '../../../core/interceptors/skip-admin-auth';
import { leaveOnMaintenance } from './maintenance/portal-maintenance';
import { PublicProject, isPortalSection } from './portal.models';

/** Query parameters that must survive the redirect to the login. */
const KEPT_QUERY = ['access', 'section', 'email'];

export const projectPortalSessionResolver: ResolveFn<PublicProject> = (route) => {
  const router = inject(Router);
  const api = inject(PublicDataService);
  const token = route.paramMap.get('token') ?? '';

  const toLogin = () => {
    const queryParams: Record<string, string> = {};
    for (const key of KEPT_QUERY) {
      const value = route.queryParamMap.get(key);
      if (value) queryParams[key] = value;
    }
    // The section of the address (/projects/:token/<section>) opens again after the sign-in.
    const section = route.firstChild?.routeConfig?.path;
    if (!queryParams['section'] && isPortalSection(section) && section !== 'overview') queryParams['section'] = section;
    return new RedirectCommand(router.createUrlTree(['/projects/login', token], { queryParams }), { replaceUrl: true });
  };

  // One-time link of an e-mail: it is used on the login page, not here.
  if (route.queryParamMap.has('access')) return toLogin();

  // Link confirming a new e-mail address - works without a session (VP-09).
  const confirmLink = route.queryParamMap.get('confirm-email');
  if (confirmLink) {
    return api.post<unknown>(`projects/public/${token}/account/email/confirm-link`, { link: confirmLink }, undefined, SKIP_ADMIN_AUTH_CONTEXT).pipe(
      leaveOnMaintenance(router),
      map(() => 'confirmed'),
      catchError(err => (err?.status === 503 ? EMPTY : of('invalid'))),
      map(result => new RedirectCommand(router.createUrlTree(['/projects', token, 'account'], { queryParams: { email: result } }), { replaceUrl: true }))
    );
  }

  return api.get<PublicProject>(`projects/public/${token}`, undefined, undefined, SKIP_ADMIN_AUTH_CONTEXT).pipe(
    leaveOnMaintenance(router),
    // 503 = the maintenance page is already opening, do not redirect over it.
    catchError(err => (err?.status === 503 ? EMPTY : of(toLogin())))
  );
};
