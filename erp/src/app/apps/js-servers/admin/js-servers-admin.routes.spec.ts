/**
 * @file js-servers-admin.routes.spec.ts
 * @path src/app/apps/js-servers/admin/js-servers-admin.routes.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the admin routes of JS Servery: the start goes to the servers, every
 *   page (servers, detail, settings, logs) is the sysadmin's only (sysadminGuard, no permission), has its manual page and loads its
 *   component.
 * @dependencies JS_SERVERS_APP.adminRoutes (through the registry), sysadminGuard.
 */

import { Type } from '@angular/core';
// the registry first - it is where the routes are imported from in the application (guards import it too)
import { appById } from '../../apps.registry';
import { sysadminGuard } from '../../../core/auth/guards/sysadmin.guard';

describe('JS_SERVERS_ADMIN_ROUTES', () => {
  const routes = () => appById('js-servers')!.adminRoutes();

  /**
   * @description '' redirects to servers; servers, servers/:id, settings and logs use the sysadmin
   *   guard, have no permission, a manual page and load their components.
   * @input The routes; loadComponent() of each page.
   * @output redirect 'servers'; guards [sysadminGuard]; help js-servers-servers / js-servers-settings
   *   / js-servers-logs; ServersComponent, ServerDetailComponent, JsServersSettingsComponent,
   *   AuditLogPageComponent.
   */
  it('lets only the sysadmin in and loads the pages', async () => {
    const all = await routes();
    expect(all[0]).toEqual(jasmine.objectContaining({ path: '', redirectTo: 'servers' }));
    const pages = all.slice(1);
    expect(pages.map(route => route.path)).toEqual(['servers', 'servers/:id', 'settings', 'logs']);
    const loaded: Type<unknown>[] = [];
    for (const route of pages) {
      expect(route.canActivate).withContext(route.path!).toEqual([sysadminGuard]);
      expect(route.data?.['permission']).withContext(route.path!).toBeUndefined();
      loaded.push(await (route.loadComponent!() as Promise<Type<unknown>>));
    }
    expect(pages.map(route => route.data?.['help'])).toEqual(['js-servers-servers', 'js-servers-servers', 'js-servers-settings', 'js-servers-logs']);
    // by name - importing the components here would import the registry of the applications
    // (and so these routes) before they are defined
    expect(loaded.map(component => component.name)).toEqual(['ServersComponent', 'ServerDetailComponent', 'JsServersSettingsComponent', 'AuditLogPageComponent']);
  });
});
