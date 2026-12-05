/**
 * @file booking.app.ts
 * @path src/app/apps/booking/booking.app.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manifest of JS Rezervace - reservation events with their own links and settings,
 *   the reservations of the visitors (also made by the administration), the public reservation
 *   pages with their own maintenance and pause, their texts in the languages of the reservations
 *   (translation module `booking`) - what the core needs to know about it (apps.registry.ts).
 * @dependencies AppManifest; its admin and public route tables.
 */

import type { AppManifest } from '../app-manifest';
import { BOOKING_ADMIN_ROUTES } from './admin/booking-admin.routes';
import { BOOKING_PUBLIC_AREA, BOOKING_PUBLIC_ROUTES } from './public/booking-public.routes';

export const BOOKING_APP: AppManifest = {
  id: 'booking',
  icon: 'calendar',
  color: 'amber',
  nameKey: 'module_booking',
  descriptionKey: 'app_description_booking',
  tabPermission: 'view-booking',
  adminI18n: true,
  nav: [
    {
      key: 'booking-overview', labelKey: 'nav_group_overview',
      items: [
        { path: 'dashboard', permission: 'booking-view-dashboard', labelKey: 'nav_dashboard', keywords: ['nástěnka', 'přehled', 'dnešní rezervace', 'dashboard', 'overview'], icon: 'bar-chart' },
      ],
    },
    {
      key: 'booking-main', labelKey: 'nav_group_booking',
      items: [
        { path: 'reservations', permission: 'booking-reservations-view', labelKey: 'nav_booking_reservations', keywords: ['rezervace', 'termíny', 'objednání', 'návštěvníci', 'reservations', 'bookings', 'appointments'], icon: 'calendar' },
        { path: 'events', permission: 'booking-events-manage', labelKey: 'nav_booking_events', keywords: ['rezervační události', 'sloty', 'otevírací doba', 'kapacita', 'odkaz', 'events', 'slots', 'opening hours', 'capacity'], icon: 'clock' },
      ],
    },
    {
      key: 'booking-system', labelKey: 'nav_group_system',
      items: [
        { path: 'texts', permission: 'booking-settings-view', labelKey: 'nav_booking_texts', keywords: ['texty rezervací', 'překlady', 'jazyky', 'názvy stránek', 'booking texts', 'translations', 'languages', 'page titles'], icon: 'code' },
        { path: 'settings', permission: 'booking-settings-view', labelKey: 'nav_booking_settings', keywords: ['nastavení rezervací', 'pozastavení', 'texty e-mailů', 'settings', 'pause', 'e-mails'], icon: 'settings' },
        { path: 'logs', permission: 'booking-view-logs', labelKey: 'nav_booking_logs', keywords: ['logy rezervací', 'záznamy', 'audit', 'logs'], icon: 'file-lines' },
      ],
    },
  ],
  // one address holding the most times of an event; unknown cancel links (audit 2026-12-04 B9)
  securityEventTypes: ['booking_email_limit', 'booking_ip_limit', 'booking_cancel_token_invalid'],
  maintenance: { endpoint: 'booking/maintenance', permission: 'booking-set-maintenance-mode', activeField: 'is_booking_active', messageField: 'maintenance_message', showsMessage: true },
  logsPage: 'logs',
  // the window "Jazyky" of the texts of the reservations (which central languages they offer)
  languagesPage: 'texts',
  // what a language lacks outside the texts page (AppManifest::contentMissing() of the API)
  missingPartLinks: {
    booking_events: '/admin/booking/events',
    booking_pause: '/admin/booking/settings',
    booking_email: '/admin/booking/settings?tab=emails&email-template={lang}',
  },
  adminRoutes: BOOKING_ADMIN_ROUTES,
  // the public reservation pages (/<language>/booking/…) - their texts are the module `booking`
  publicArea: BOOKING_PUBLIC_AREA,
  publicRoutes: BOOKING_PUBLIC_ROUTES,
};
