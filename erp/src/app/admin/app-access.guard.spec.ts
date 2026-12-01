/**
 * @file app-access.guard.spec.ts
 * @path src/app/admin/app-access.guard.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of appAccessGuard: the admin of an application switched off in the
 *   installation goes back to the start of the admin; a sysadmin-only application refuses every
 *   other account (the decision of AuthGuard.denyAccess); otherwise it lets the pages decide.
 * @dependencies AuthService stub (testing/admin-test-helpers), AuthGuard stub, Router.
 */

import { TestBed } from '@angular/core/testing';
import { ActivatedRouteSnapshot, Router, RouterStateSnapshot, UrlTree, provideRouter } from '@angular/router';

import { appAccessGuard } from './app-access.guard';
import { AuthService } from '../core/auth/auth.service';
import { AuthGuard } from '../core/auth/guards/auth.guard';
import { appById, APPS } from '../apps/apps.registry';
import { AuthStub, createAuthStub } from '../../testing/admin-test-helpers';

describe('appAccessGuard', () => {
  let auth: AuthStub;
  const denied = { denied: true } as unknown as UrlTree;
  const authGuard = { denyAccess: jasmine.createSpy('denyAccess').and.returnValue(denied) };

  /** Runs the guard for the application `id`. */
  const run = (id: string) => TestBed.runInInjectionContext(() =>
    appAccessGuard({ data: { app: id } } as unknown as ActivatedRouteSnapshot, { url: `/admin/${id}/x` } as RouterStateSnapshot));

  beforeEach(() => {
    auth = createAuthStub();
    authGuard.denyAccess.calls.reset();
    TestBed.configureTestingModule({
      providers: [provideRouter([]), { provide: AuthService, useValue: auth }, { provide: AuthGuard, useValue: authGuard }],
    });
  });

  /**
   * @description An application switched on lets the pages decide; one switched off goes back
   *   to the start of the admin (also for the sysadmin); a route without `data.app` counts as an
   *   unknown application that is off when the session lists the applications.
   * @input Session apps null; then [another id] as the sysadmin; no data.
   * @output true; UrlTree '/admin'; UrlTree '/admin'.
   */
  it('sends a switched-off application back to the start', () => {
    const id = APPS[0].id;
    expect(run(id)).toBeTrue();

    auth.session.role = 'sysadmin';
    auth.session.apps = ['none-of-them'];
    const result = run(id);
    expect(TestBed.inject(Router).serializeUrl(result as UrlTree)).toBe('/admin');
    const empty = TestBed.runInInjectionContext(() => appAccessGuard({ data: {} } as unknown as ActivatedRouteSnapshot, { url: '/admin/x' } as RouterStateSnapshot));
    expect(TestBed.inject(Router).serializeUrl(empty as UrlTree)).toBe('/admin');
  });

  /**
   * @description A sysadmin-only application refuses every other account through
   *   AuthGuard.denyAccess (the 403 page) and lets the sysadmin in.
   * @input The first application marked sysadmin-only; role admin; role sysadmin.
   * @output denyAccess called with the refused URL; true.
   */
  it('lets only the sysadmin into a sysadmin-only application', () => {
    const app = appById(APPS[0].id)! as { sysadminOnly?: boolean; id: string };
    app.sysadminOnly = true;
    try {
      expect(run(app.id)).toBe(denied);
      expect(authGuard.denyAccess).toHaveBeenCalledWith(jasmine.anything(), `/admin/${app.id}/x`);
      auth.session.role = 'sysadmin';
      expect(run(app.id)).toBeTrue();
    } finally {
      delete app.sysadminOnly;
    }
  });
});
