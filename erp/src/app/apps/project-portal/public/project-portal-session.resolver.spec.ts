/**
 * @file project-portal-session.resolver.spec.ts
 * @path src/app/apps/project-portal/public/project-portal-session.resolver.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of projectPortalSessionResolver: a valid session gives the project, no
 *   session (or the one-time `access` link) redirects to the login of the project keeping
 *   `access` and the section (`?section=` or the section of the address), maintenance (503)
 *   leaves the navigation to the maintenance page; the confirmation link of a new e-mail
 *   (`?confirm-email=`, VP-09) is confirmed without a session and opens My account with its result.
 * @dependencies portal.testing (PublicDataService stub); TestBed.runInInjectionContext.
 */

import { TestBed } from '@angular/core/testing';
import { ActivatedRouteSnapshot, RedirectCommand, Router, RouterStateSnapshot, UrlTree, convertToParamMap } from '@angular/router';
import { Observable, isObservable, of } from 'rxjs';
import { projectPortalSessionResolver } from './project-portal-session.resolver';
import { failWith, setUpPortal } from './portal.testing';

describe('projectPortalSessionResolver', () => {
  /** Snapshot of /projects/tok/<child>?<query>. */
  const snapshot = (child: string | null, query: Record<string, string> = {}) => ({
    paramMap: convertToParamMap({ token: 'tok' }),
    queryParamMap: convertToParamMap(query),
    firstChild: child ? { routeConfig: { path: child } } : null,
  } as unknown as ActivatedRouteSnapshot);

  /** Runs the resolver and returns what it gave (synchronous stubs). */
  function resolve(route: ActivatedRouteSnapshot): unknown {
    let value: unknown = 'nothing';
    const result = TestBed.runInInjectionContext(() => projectPortalSessionResolver(route, {} as RouterStateSnapshot));
    if (isObservable(result)) (result as Observable<unknown>).subscribe(v => (value = v)); else value = result;
    return value;
  }
  /** URL of a redirect command. */
  const target = (value: unknown) => TestBed.inject(Router).serializeUrl((value as RedirectCommand).redirectTo as UrlTree);

  /**
   * @description Valid session → the project; 401 → login with the section of the address
   *   (not for the overview); `?section=` wins; `?access=` → login at once with it; 503 → nothing.
   * @input /projects/tok/files (200); 401 on files / overview / ?section=approvals; ?access=abc; 503.
   * @output project 'Web'; /projects/login/tok?section=files; /projects/login/tok;
   *   ?section=approvals; ?access=abc&section=threads without a request; no value, the
   *   maintenance page opens.
   */
  it('gives the project or redirects to the login', () => {
    const ctx = setUpPortal({ start: false });
    expect((resolve(snapshot('files')) as any).name).toBe('Web');

    ctx.replies['/tok'] = failWith(401);
    expect(target(resolve(snapshot('files')))).toBe('/projects/login/tok?section=files');
    expect(target(resolve(snapshot('overview')))).toBe('/projects/login/tok');
    expect(target(resolve(snapshot('files', { section: 'approvals' })))).toBe('/projects/login/tok?section=approvals');

    ctx.get.calls.reset();
    expect(target(resolve(snapshot('threads', { access: 'abc' })))).toBe('/projects/login/tok?access=abc&section=threads');
    expect(ctx.get).not.toHaveBeenCalled();

    ctx.replies['/tok'] = failWith(503);
    expect(resolve(snapshot('files'))).toBe('nothing');
    expect(ctx.navigate).toHaveBeenCalledWith(['/projects/maintenance'], jasmine.anything());
  });

  /**
   * @description `?confirm-email=` is sent to the API first (no session needed) and opens My
   *   account with `?email=confirmed`; a refused link gives `?email=invalid`; maintenance (503)
   *   leaves it to the maintenance page; without a session the login keeps the result and the
   *   section.
   * @input ?confirm-email=L1 (200); (422); (503); /projects/tok/account?email=confirmed with 401.
   * @output POST projects/public/tok/account/email/confirm-link { link: 'L1' } without a project GET;
   *   /projects/tok/account?email=confirmed; ?email=invalid; nothing;
   *   /projects/login/tok?email=confirmed&section=account.
   */
  it('confirms a new e-mail by its link', () => {
    const ctx = setUpPortal({ start: false });
    ctx.replies['/confirm-link'] = () => of({});
    ctx.get.calls.reset();
    expect(target(resolve(snapshot(null, { 'confirm-email': 'L1' })))).toBe('/projects/tok/account?email=confirmed');
    expect(ctx.post).toHaveBeenCalledWith('projects/public/tok/account/email/confirm-link', { link: 'L1' });
    expect(ctx.get).not.toHaveBeenCalled();

    ctx.replies['/confirm-link'] = failWith(422);
    expect(target(resolve(snapshot(null, { 'confirm-email': 'L1' })))).toBe('/projects/tok/account?email=invalid');
    ctx.replies['/confirm-link'] = failWith(503);
    expect(resolve(snapshot(null, { 'confirm-email': 'L1' }))).toBe('nothing');

    ctx.replies['/tok'] = failWith(401);
    expect(target(resolve(snapshot('account', { email: 'confirmed' })))).toBe('/projects/login/tok?email=confirmed&section=account');
  });
});
