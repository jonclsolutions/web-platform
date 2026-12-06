/**
 * @file booking-admin.routes.ts
 * @path src/app/apps/booking/admin/booking-admin.routes.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Admin pages of JS Rezervace (/admin/booking/…): dashboard, reservations, events with
 *   the detail of one event, the texts of the public pages, settings and the log - each with its
 *   permission and its manual page.
 * @dependencies the page components (lazy), BOOKING_AUDIT_LOG, unsavedTextsGuard (the settings of an
 *   event and the texts ask before leaving with unsaved changes).
 */

import { Routes } from '@angular/router';
import { unsavedTextsGuard } from '../../../admin/components/translation-editor/unsaved-texts.guard';
import { BOOKING_AUDIT_LOG } from './booking-logs.config';

export const BOOKING_ADMIN_ROUTES: Routes = [
  { path: '', redirectTo: 'dashboard', pathMatch: 'full' },
  { path: 'dashboard', loadComponent: () => import('./dashboard/booking-dashboard.component').then(m => m.BookingDashboardComponent), data: { help: 'booking-dashboard', permission: 'booking-view-dashboard' } },
  { path: 'reservations', loadComponent: () => import('./reservations/reservations.component').then(m => m.ReservationsComponent), data: { help: 'booking-reservations', permission: 'booking-reservations-view' } },
  { path: 'events', loadComponent: () => import('./events/events.component').then(m => m.EventsComponent), data: { help: 'booking-events', permission: 'booking-events-manage' } },
  // the settings of one event - part of the page Events (the same rule and manual page)
  { path: 'events/:id', loadComponent: () => import('./event-detail/event-detail.component').then(m => m.EventDetailComponent), canDeactivate: [unsavedTextsGuard], data: { help: 'booking-events', permission: 'booking-events-manage' } },
  { path: 'texts', loadComponent: () => import('./texts/booking-texts.component').then(m => m.BookingTextsComponent), canDeactivate: [unsavedTextsGuard], data: { help: 'booking-texts', permission: 'booking-settings-view' } },
  // the visual text editor - the texts right on the public reservation pages (the same as the website)
  { path: 'texts/editor', loadComponent: () => import('./texts/booking-text-editor/booking-text-editor.component').then(m => m.BookingTextEditorComponent), canDeactivate: [unsavedTextsGuard], data: { help: 'booking-texts', permission: 'booking-settings-view' } },
  { path: 'settings', loadComponent: () => import('./settings/booking-settings.component').then(m => m.BookingSettingsComponent), data: { help: 'booking-settings', permission: 'booking-settings-view' } },
  { path: 'logs', loadComponent: () => import('../../../admin/components/audit-log-page/audit-log-page.component').then(m => m.AuditLogPageComponent), data: { help: 'booking-logs', permission: 'booking-view-logs', auditLog: BOOKING_AUDIT_LOG } },
];
