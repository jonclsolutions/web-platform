/**
 * @file booking-public.routes.spec.ts
 * @path src/app/apps/booking/public/booking-public.routes.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the public route table of JS Rezervace: the maintenance page before
 *   the layout, the order of the children (secret link, cancel link and privacy policy before the
 *   slug, the 404 last), the titles of the page titles, noindex of the private pages, the guard of
 *   the layout and the lazy components; the manifest exposes the area and the routes.
 * @dependencies BOOKING_PUBLIC_ROUTES, BOOKING_PUBLIC_AREA, apps.registry (the manifest of booking).
 */

import { Route } from '@angular/router';
import { BOOKING_PUBLIC_AREA, BOOKING_PUBLIC_ROUTES } from './booking-public.routes';
import { appById } from '../../apps.registry';
import { PUBLIC_AREA_DATA } from '../../../public/public-area';
import { SEO_NOINDEX_DATA } from '../../../shared/utils/seo-route-data';
import { bookingMaintenanceGuard } from './booking-public.service';
import { BookingMaintenanceComponent } from './maintenance/booking-maintenance.component';
import { BookingLayoutComponent } from './layout/booking-layout.component';
import { BookingListComponent } from './list/booking-list.component';
import { BookingEventComponent } from './event/booking-event.component';
import { BookingCancelComponent } from './cancel/booking-cancel.component';

describe('BOOKING_PUBLIC_ROUTES', () => {
  const [maintenance, layout] = BOOKING_PUBLIC_ROUTES;
  const child = (path: string) => layout.children!.find(route => route.path === path) as Route;

  /**
   * @description Maintenance first and noindex; the layout with the area and the guard; children
   *   in the right order with their titles; private pages noindex.
   * @input The table.
   * @output booking/maintenance, then booking; '', link/:token, cancel/:token, privacy-policy,
   *   :slug, **; titles booking.*; noindex on link, cancel, maintenance and 404.
   */
  it('orders the pages and marks the private ones', () => {
    expect(maintenance.path).toBe('booking/maintenance');
    expect(maintenance.title).toBe('booking.maintenance');
    expect(maintenance.data?.[SEO_NOINDEX_DATA]).toBeTrue();
    expect(layout.path).toBe('booking');
    expect(layout.data?.[PUBLIC_AREA_DATA]).toBe(BOOKING_PUBLIC_AREA);
    expect(layout.canActivateChild).toEqual([bookingMaintenanceGuard]);
    expect(layout.children!.map(route => route.path)).toEqual(['', 'link/:token', 'cancel/:token', 'privacy-policy', ':slug', '**']);
    expect(layout.children!.map(route => route.title)).toEqual([
      'booking.list', 'booking.event', 'booking.cancel', 'booking.privacy-policy', 'booking.event', 'booking.not-found',
    ]);
    expect(child('link/:token').data?.[SEO_NOINDEX_DATA]).toBeTrue();
    expect(child('cancel/:token').data?.[SEO_NOINDEX_DATA]).toBeTrue();
    expect(child(':slug').data?.[SEO_NOINDEX_DATA]).toBeUndefined();
    expect(child('**').data?.[SEO_NOINDEX_DATA]).toBeTrue();
    expect(BOOKING_PUBLIC_AREA).toEqual({ translationModule: 'booking', path: 'booking', theme: 'dark' });
    expect(appById('booking')!.publicArea).toBe(BOOKING_PUBLIC_AREA);
    expect(appById('booking')!.publicRoutes).toBe(BOOKING_PUBLIC_ROUTES);
  });

  /**
   * @description Every page loads its component.
   * @input loadComponent of the maintenance page, the layout and its pages.
   * @output BookingMaintenanceComponent, BookingLayoutComponent, BookingListComponent,
   *   BookingEventComponent ×2, BookingCancelComponent.
   */
  it('loads the components of the pages', async () => {
    const load = (route: Route) => (route.loadComponent as () => Promise<unknown>)();
    expect(await load(maintenance)).toBe(BookingMaintenanceComponent);
    expect(await load(layout)).toBe(BookingLayoutComponent);
    expect(await load(child(''))).toBe(BookingListComponent);
    expect(await load(child('link/:token'))).toBe(BookingEventComponent);
    expect(await load(child(':slug'))).toBe(BookingEventComponent);
    expect(await load(child('cancel/:token'))).toBe(BookingCancelComponent);
  });
});
