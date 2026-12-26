/**
 * @file booking-admin.routes.spec.ts
 * @path src/app/apps/booking/admin/booking-admin.routes.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the admin routes of JS Rezervace: the start goes to the dashboard,
 *   every page has its permission and manual page and loads its component; the settings of an
 *   event ask before leaving with unsaved changes; the log page gets its configuration.
 * @dependencies BOOKING_APP.adminRoutes (through the registry), unsavedTextsGuard, BOOKING_AUDIT_LOG.
 */

import { Type } from '@angular/core';
// the registry first - it is where the routes are imported from in the application
import { appById } from '../../apps.registry';
import { unsavedTextsGuard } from '../../../admin/components/translation-editor/unsaved-texts.guard';
import { BOOKING_AUDIT_LOG } from './booking-logs.config';

describe('BOOKING_ADMIN_ROUTES', () => {
  const routes = () => appById('booking')!.adminRoutes();

  /**
   * @description '' redirects to the dashboard; each page has its permission, manual page and
   *   component; the event detail, the texts and their visual editor have the leave guard; the
   *   logs get their configuration.
   * @input The routes; loadComponent() of each page.
   * @output paths, permissions, help pages, component names; canDeactivate of events/:id, texts
   *   and texts/editor; auditLog.
   */
  it('protects and loads the pages', async () => {
    const all = await routes();
    expect(all[0]).toEqual(jasmine.objectContaining({ path: '', redirectTo: 'dashboard' }));
    const pages = all.slice(1);
    expect(pages.map(route => route.path)).toEqual(['dashboard', 'reservations', 'events', 'events/:id', 'texts', 'texts/editor', 'settings', 'logs']);
    expect(pages.map(route => route.data?.['permission'])).toEqual([
      'booking-view-dashboard', 'booking-reservations-view', 'booking-events-manage', 'booking-events-manage', 'booking-settings-view', 'booking-settings-view', 'booking-settings-view', 'booking-view-logs',
    ]);
    expect(pages.map(route => route.data?.['help'])).toEqual([
      'booking-dashboard', 'booking-reservations', 'booking-events', 'booking-events', 'booking-texts', 'booking-texts', 'booking-settings', 'booking-logs',
    ]);
    expect(pages.map(route => route.canDeactivate ?? null)).toEqual([null, null, null, [unsavedTextsGuard], [unsavedTextsGuard], [unsavedTextsGuard], null, null]);
    expect(pages[7].data?.['auditLog']).toBe(BOOKING_AUDIT_LOG);
    const loaded: Type<unknown>[] = [];
    for (const route of pages) {
      loaded.push(await (route.loadComponent!() as Promise<Type<unknown>>));
    }
    expect(loaded.map(component => component.name)).toEqual([
      'BookingDashboardComponent', 'ReservationsComponent', 'EventsComponent', 'EventDetailComponent', 'BookingTextsComponent', 'BookingTextEditorComponent', 'BookingSettingsComponent', 'AuditLogPageComponent',
    ]);
  });

  /**
   * @description The manifest: amber JS Rezervace with its tab permission, the maintenance switch
   *   of the public pages and every menu item pointing at a route.
   * @input appById('booking').
   * @output id, colour, maintenance fields; the menu paths are routes of the application.
   */
  it('describes the application for the core', async () => {
    const app = appById('booking')!;
    expect([app.id, app.color, app.tabPermission, app.logsPage]).toEqual(['booking', 'amber', 'view-booking', 'logs']);
    expect(app.maintenance).toEqual(jasmine.objectContaining({ endpoint: 'booking/maintenance', activeField: 'is_booking_active', permission: 'booking-set-maintenance-mode' }));
    const paths = (await routes()).map(route => route.path);
    for (const item of app.nav.flatMap(group => group.items)) {
      expect(paths).toContain(item.path);
    }
  });
});
