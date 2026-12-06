/**
 * @file booking-public.routes.ts
 * @path src/app/apps/booking/public/booking-public.routes.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Public routes of JS Rezervace (always with the language of the page in front:
 *   /cs/booking/…): the list of the events, the secret link of an event (`link/<token>` - stays a
 *   secret link, never turns into the slug), the cancel link of a reservation (`cancel/<token>`),
 *   the privacy policy of the reservations, the page of a public event (`<slug>`) and the 404 in
 *   the reservation layout; the maintenance page outside the layout and its guard; the pages for
 *   embedding into a page of the site (`embed`, `embed/<slug>` - no header / footer, not indexed).
 * @note The maintenance and the embed routes MUST stay BEFORE the 'booking' route, and `link` / `cancel` /
 *   `privacy-policy` before `:slug` (the first matching route wins).
 * @note The secret / cancel links, the maintenance page and the 404 carry SEO_NOINDEX_DATA;
 *   robots.txt disallows the secret and cancel links too.
 * @usage `publicRoutes` of BOOKING_APP (booking.app.ts), composed by app.routes.ts.
 */

import { Routes } from '@angular/router';
import { PUBLIC_AREA_DATA, PublicArea } from '../../../public/public-area';
import { legalPageRoute } from '../../../public/legal/legal-page/legal-page.config';
import { publicNotFoundRoute } from '../../../public/not-found/public-not-found.config';
import { SEO_NOINDEX_DATA } from '../../../shared/utils/seo-route-data';
import { bookingMaintenanceGuard } from './booking-public.service';
import { BOOKING_EMBED_PATHS, BOOKING_PATHS } from './booking-paths';

/** Public area of the reservations: their texts (module `booking`), home page and the dark look. */
export const BOOKING_PUBLIC_AREA: PublicArea = { translationModule: 'booking', path: 'booking', theme: 'dark' };

export const BOOKING_PUBLIC_ROUTES: Routes = [
  {
    path: 'booking/maintenance',
    title: 'booking.maintenance',
    data: { [SEO_NOINDEX_DATA]: true },
    loadComponent: () => import('./maintenance/booking-maintenance.component').then(m => m.BookingMaintenanceComponent),
  },
  // The pages for embedding into a page of the site (EmbedRegistry - e.g. the end of a page of the
  // website): the list and an event without the header / footer, not indexed; their links stay
  // inside (BOOKING_EMBED_PATHS); the maintenance is a notice of their layout (no redirect).
  // Before `booking` - its `:slug` would take `embed`.
  {
    path: 'booking/embed',
    data: { [PUBLIC_AREA_DATA]: BOOKING_PUBLIC_AREA, [SEO_NOINDEX_DATA]: true },
    providers: [{ provide: BOOKING_PATHS, useValue: BOOKING_EMBED_PATHS }],
    loadComponent: () => import('./embed/booking-embed-layout.component').then(m => m.BookingEmbedLayoutComponent),
    children: [
      {
        path: '',
        pathMatch: 'full',
        title: 'booking.list',
        loadComponent: () => import('./list/booking-list.component').then(m => m.BookingListComponent),
      },
      {
        path: ':slug',
        title: 'booking.event',
        loadComponent: () => import('./event/booking-event.component').then(m => m.BookingEventComponent),
      },
      publicNotFoundRoute('booking'),
    ],
  },
  {
    path: 'booking',
    data: { [PUBLIC_AREA_DATA]: BOOKING_PUBLIC_AREA },
    canActivateChild: [bookingMaintenanceGuard],
    loadComponent: () => import('./layout/booking-layout.component').then(m => m.BookingLayoutComponent),
    children: [
      {
        path: '',
        pathMatch: 'full',
        title: 'booking.list',
        loadComponent: () => import('./list/booking-list.component').then(m => m.BookingListComponent),
      },
      {
        path: 'link/:token',
        title: 'booking.event',
        data: { [SEO_NOINDEX_DATA]: true },
        loadComponent: () => import('./event/booking-event.component').then(m => m.BookingEventComponent),
      },
      {
        path: 'cancel/:token',
        title: 'booking.cancel',
        data: { [SEO_NOINDEX_DATA]: true },
        loadComponent: () => import('./cancel/booking-cancel.component').then(m => m.BookingCancelComponent),
      },
      // the privacy policy of the core (public/legal) in the layout and texts of the reservations
      legalPageRoute('booking', 'gdpr'),
      {
        path: ':slug',
        title: 'booking.event',
        loadComponent: () => import('./event/booking-event.component').then(m => m.BookingEventComponent),
      },
      // Unknown /booking/… address (more segments) - LAST child (404 in the layout and language).
      publicNotFoundRoute('booking'),
    ],
  },
];
