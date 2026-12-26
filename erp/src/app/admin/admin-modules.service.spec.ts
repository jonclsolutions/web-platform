/**
 * @file admin-modules.service.spec.ts
 * @path src/app/admin/admin-modules.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AdminModulesService: which pages, sections, modules and applications
 *   the user may open and their landing page (same rule as the AuthGuard); applications switched
 *   off in the installation and sysadmin-only applications.
 * @dependencies src/testing/admin-test-helpers.ts (auth and permission stubs).
 */

import { TestBed } from '@angular/core/testing';

import { AdminModulesService } from './admin-modules.service';
import { AdminTestContext, createAdminTestContext } from '../../testing/admin-test-helpers';
import { navOf } from './admin-navigation.config';
import { APPS, appById } from '../apps/apps.registry';
import { requiresApps } from '../../testing/requires-apps';
import { useAllCorePages } from '../../testing/core-pages';

describe('AdminModulesService', () => {
  useAllCorePages();
  let ctx: AdminTestContext;
  let service: AdminModulesService;

  beforeEach(() => {
    ctx = createAdminTestContext({ granted: [] });
    TestBed.configureTestingModule({ providers: ctx.providers });
    service = TestBed.inject(AdminModulesService);
  });

  /**
   * @description A page needs one of its keys ("a|b"); a page without a permission is open to
   *   everybody; a role-only page to the sysadmin only.
   * @input core-legal-config-view; the edit-legal, calendar and edit-roles pages; then sysadmin.
   * @output edit-legal true, calendar true, edit-roles false; sysadmin: edit-roles true.
   */
  it('decides which pages the user may open', () => {
    ctx.permissions.granted = new Set(['core-legal-config-view']);
    const core = navOf('core').flatMap(group => group.items);
    const page = (path: string) => core.find(item => item.path === path)!;
    expect(service.canOpen(page('edit-legal'))).toBeTrue();
    expect(service.canOpen(page('calendar'))).toBeTrue();
    expect(service.canOpen(page('edit-roles'))).toBeFalse();
    expect(service.hasAnyPermission(['x|core-legal-config-view'])).toBeTrue();
    ctx.auth.session.role = 'sysadmin';
    expect(service.canOpen(page('edit-roles'))).toBeTrue();
  });

  /**
   * @description A page switched off by the settings of its application is not in the menu, has no address and is never the landing page - also for the sysadmin.
   * @input The first page of the menu of an installed application switched off; sysadmin.
   * @output The rest of the menu; pageUrl null; another landing page; empty groups are left out.
   */
  it('leaves out the switched-off pages of an application', () => {
    const app = APPS.find(item => navOf(item.id).flatMap(group => group.items).length > 1);
    if (!app) return pending('no application with more pages');
    ctx.auth.session.role = 'sysadmin';
    const pages = navOf(app.id).flatMap(group => group.items).map(item => item.path);
    expect(service.landingUrl(app.id)).toBe(`/admin/${app.id}/${pages[0]}`);
    ctx.auth.session.offPages = { [app.id]: [pages[0]] };
    expect(service.nav(app.id).flatMap(group => group.items).map(item => item.path)).toEqual(pages.slice(1));
    expect(service.nav(app.id).every(group => group.items.length > 0)).toBeTrue();
    expect(service.landingUrl(app.id)).toBe(`/admin/${app.id}/${pages[1]}`);
    expect(service.pageUrl(app.id, pages[0])).toBeNull();
  });

  /**
   * @description A module is available with its tab permission and a page; the landing page is
   *   the first page of the sidebar the user may open; the applications follow the same rule.
   * @input view-project-portal + project-portal-view-logs; then + project-portal-projects-view; then
   *   view-web without a web page; sysadmin.
   * @output project portal available, landing /admin/project-portal/logs, then …/projects; web
   *   not available; pageUrl of the portal log only with its permission (null without it, for an
   *   unknown page and for an unavailable module); availableApps ['project-portal']; sysadmin: every installed application,
   *   unknown module false. Needs the web and the project portal (requiresApps).
   */
  it('decides which modules and applications the user may open', () => {
    requiresApps('web', 'project-portal');
    ctx.permissions.granted = new Set(['view-project-portal', 'project-portal-view-logs', 'view-web']);
    expect(service.isAvailable('project-portal')).toBeTrue();
    expect(service.landingUrl('project-portal')).toBe('/admin/project-portal/logs');
    expect(service.isAvailable('web')).toBeFalse();
    expect(service.landingUrl('web')).toBeNull();
    expect(service.availableApps().map(app => app.id)).toEqual(['project-portal']);

    ctx.permissions.granted = new Set(['view-project-portal', 'project-portal-view-logs', 'project-portal-projects-view']);
    expect(service.landingUrl('project-portal')).toBe('/admin/project-portal/projects');
    expect(service.isGroupVisible(navOf('project-portal').find(group => group.key === 'project-portal-projects')!)).toBeTrue();
    expect(service.isGroupVisible(navOf('project-portal').find(group => group.key === 'project-portal-business')!)).toBeFalse();

    // One page of a module (e.g. the log the page Applications links to): only with its permission.
    expect(service.pageUrl('project-portal', 'logs')).toBe('/admin/project-portal/logs');
    ctx.permissions.granted = new Set(['view-project-portal', 'project-portal-projects-view']);
    expect(service.pageUrl('project-portal', 'logs')).toBeNull();
    expect(service.pageUrl('project-portal', 'nope')).toBeNull();
    expect(service.pageUrl('web', 'logs')).toBeNull();

    ctx.permissions.granted = new Set();
    ctx.auth.session.role = 'sysadmin';
    expect(service.availableApps().map(app => app.id)).toEqual(APPS.map(app => app.id));
    expect(service.isAvailable('nope')).toBeFalse();
  });

  /**
   * @description An application switched off in the installation (not in the session list) is
   *   available to nobody, not even the sysadmin; a sysadmin-only application only to the
   *   sysadmin, whatever permissions another account has. Needs the web and the project portal.
   * @input Session apps [web] as the sysadmin; then every application on, the project portal
   *   marked sysadmin-only, an account with all its permissions; then the sysadmin.
   * @output project-portal false, web true, availableApps [web]; false for the account, its
   *   pageUrl null; true for the sysadmin.
   */
  it('hides switched-off and sysadmin-only applications', () => {
    requiresApps('web', 'project-portal');
    ctx.auth.session.role = 'sysadmin';
    ctx.auth.session.apps = ['web'];
    expect(service.isAvailable('project-portal')).toBeFalse();
    expect(service.isAvailable('web')).toBeTrue();
    expect(service.availableApps().map(app => app.id)).toEqual(['web']);

    ctx.auth.session.apps = null;
    const portal = appById('project-portal')! as { sysadminOnly?: boolean };
    portal.sysadminOnly = true;
    try {
      ctx.auth.session.role = 'admin';
      ctx.permissions.granted = 'all';
      expect(service.isAvailable('project-portal')).toBeFalse();
      expect(service.pageUrl('project-portal', 'logs')).toBeNull();
      ctx.auth.session.role = 'sysadmin';
      expect(service.isAvailable('project-portal')).toBeTrue();
    } finally {
      delete portal.sysadminOnly;
    }
  });
});
