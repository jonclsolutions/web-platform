/**
 * @file admin-navigation.config.spec.ts
 * @path src/app/admin/admin-navigation.config.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Consistency of the admin navigation: every page of the sidebar of a module (CORE_NAV
 *   and the `nav` of every application of the registry) exists in the route table of the module and
 *   the route requires exactly the same permission (or the sysadmin guard for a role-only page),
 *   and every page route of the table is listed - so a tab / menu item never leads to a page the
 *   router refuses, and a renamed key cannot drift apart. The admin route table mounts every
 *   application below its id. A sub-page (a path with '/': the project page
 *   `projects/:id/:section`, the templates `projects/templates`) is no menu item - it requires the
 *   permission of its parent page.
 * @dependencies
 * - adminRoutes(), loadAdmin() (admin-routing.module.ts), admin-navigation.config, apps.registry.
 */

import { Route, Routes } from '@angular/router';

import { adminRoutes, loadAdmin } from './admin-routing.module';
import { ACCOUNT_PAGES, CORE_MODULE, adminModules, navOf, pagesOf, tabPermissionOf } from './admin-navigation.config';
import { APPS, appRouteTables, hasApp } from '../apps/apps.registry';
import { sysadminGuard } from '../core/auth/guards/sysadmin.guard';
import { useAllCorePages } from '../../testing/core-pages';

describe('admin navigation config', () => {
  useAllCorePages();
  let routes: Routes;
  beforeAll(async () => { routes = adminRoutes(await appRouteTables()); });
  /** Children of the admin layout route. */
  const layoutChildren = (): Route[] => routes.find(route => route.path === '')!.children!;
  /** Page routes (with a component) of one module of the route table. */
  const routesOf = (module: string): Route[] =>
    (layoutChildren().find(route => route.path === module)?.children ?? []).filter(route => !!route.component || !!route.loadComponent);

  /**
   * @description The modules are the core and the applications of the registry; each has a tab
   *   permission and a sidebar; the admin mounts every application below its id.
   * @input adminModules(); the route table.
   * @output ['core', …ids of the registry]; view-core + the tab permission of every manifest; a
   *   route `<id>` with the route table of the manifest for every application.
   */
  it('mounts the core and every application', async () => {
    expect(adminModules()).toEqual([CORE_MODULE, ...APPS.map(app => app.id)]);
    expect(adminModules().map(tabPermissionOf)).toEqual(['view-core', ...APPS.map(app => app.tabPermission)]);
    for (const app of APPS) {
      const route = layoutChildren().find(r => r.path === app.id);
      expect(route?.children).withContext(app.id).toBe(await app.adminRoutes());
      expect(navOf(app.id).length).withContext(`${app.id} sidebar`).toBeGreaterThan(0);
    }
    expect(tabPermissionOf('nope')).toBeNull();
    expect(navOf('nope')).toEqual([]);
  });

  /**
   * @description The router gets the admin only when it is opened, with the pages of the help topics of all modules.
   * @input loadAdmin().
   * @output One route without a path with the manual and the layout; help pages of the core and of every application.
   */
  it('loads the admin with the help pages', async () => {
    const [admin, ...others] = await loadAdmin();
    expect([admin.path, others.length, admin.children!.map(route => route.path)]).toEqual(['', 0, ['intranet', '']]);
    const pages = (admin.providers![0] as { useValue: { module: string }[] }).useValue;
    expect(new Set(pages.map(page => page.module))).toEqual(new Set(adminModules()));
  });

  /**
   * @description Every configured page is a route with the same permission; role-only pages use
   *   the sysadmin guard; a page open to every signed-in user (null) has no route permission;
   *   every page names its page of the manual (`data.help`).
   * @input The pages of every module; the route tables.
   * @output For each page: a route with that path, data.permission equal (none + sysadminGuard
   *   for a role-only page), data.help set.
   */
  it('requires the same permission as the routes', () => {
    for (const module of adminModules()) {
      for (const page of pagesOf(module)) {
        const route = routesOf(module).find(r => r.path === page.path);
        expect(route).withContext(`${module}/${page.path} route`).toBeDefined();
        expect(route!.data?.['help']).withContext(`${module}/${page.path} help`).toBeTruthy();
        if (page.sysadminOnly) {
          expect(route!.canActivate).withContext(`${module}/${page.path}`).toContain(sysadminGuard);
          expect(route!.data?.['permission']).withContext(`${module}/${page.path}`).toBeUndefined();
        } else {
          expect(route!.data?.['permission'] ?? null).withContext(`${module}/${page.path}`).toBe(page.permission);
        }
      }
    }
  });

  /**
   * @description Every page route of a table is in the sidebar exactly once; the section keys are
   *   unique over all modules; the core and every application with a welcome page start with it.
   * @input The route tables and sidebars of every module.
   * @output Sorted route paths = sorted sidebar paths + the account pages in the core (no
   *   duplicates); the account pages need no permission and have help; unique section keys; first
   *   page 'welcome-page' for the core and the applications that have one.
   */
  it('lists every page route once, welcome page first', () => {
    for (const module of adminModules()) {
      const routePaths = routesOf(module).map(r => r.path!).filter(path => !path.includes('/')).sort();
      // The core also holds the pages of the own account (bottom of every sidebar).
      const accountPaths = module === CORE_MODULE ? ACCOUNT_PAGES.map(p => p.path) : [];
      const pagePaths = [...pagesOf(module).map(p => p.path), ...accountPaths].sort();
      expect(pagePaths).withContext(module).toEqual(routePaths);
      expect(new Set(routePaths).size).withContext(`${module} duplicates`).toBe(routePaths.length);
    }
    for (const page of ACCOUNT_PAGES) {
      const route = routesOf(CORE_MODULE).find(r => r.path === page.path);
      expect(route?.data?.['permission'] ?? null).withContext(page.path).toBeNull();
      expect(route?.data?.['help']).withContext(`${page.path} help`).toBeTruthy();
    }
    const keys = adminModules().flatMap(module => navOf(module).map(group => group.key));
    expect(new Set(keys).size).toBe(keys.length);
    for (const module of adminModules().filter(m => pagesOf(m).some(page => page.path === 'welcome-page'))) {
      expect(pagesOf(module)[0].path).withContext(module).toBe('welcome-page');
    }
  });

  /**
   * @description A sub-page (path with '/') belongs to a listed page and requires the same
   *   permission (e.g. project-portal/projects/:id/:section = project-portal/projects).
   * @input Routes with '/' in the path of every module.
   * @output The parent path is a configured page with the same permission; with the project
   *   portal installed, its project sub-pages and the templates exist.
   */
  it('protects detail sub-pages like their parent page', () => {
    const detailPaths: string[] = [];
    for (const module of adminModules()) {
      for (const route of routesOf(module).filter(r => r.path!.includes('/'))) {
        const parentPath = route.path!.split('/')[0];
        const parent = pagesOf(module).find(page => page.path === parentPath);
        expect(parent).withContext(`${module}/${route.path} parent`).toBeDefined();
        expect(route.data?.['permission'] ?? null).withContext(`${module}/${route.path}`).toBe(parent!.permission);
        detailPaths.push(`${module}/${route.path}`);
      }
    }
    if (hasApp('project-portal')) {
      expect(detailPaths).toContain('project-portal/projects/:id/:section');
      expect(detailPaths).toContain('project-portal/projects/templates');
    }
  });

  /**
   * @description Every lazy page of the applications loads a component.
   * @input loadComponent of every page route of the applications.
   * @output A component class (function) for each.
   */
  it('loads every page of the applications', async () => {
    for (const app of APPS) {
      for (const route of routesOf(app.id)) {
        expect(typeof await (route.loadComponent as () => Promise<unknown>)()).withContext(`${app.id}/${route.path}`).toBe('function');
      }
    }
  });
});
