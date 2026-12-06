/**
 * @file booking-logs.config.ts
 * @path src/app/apps/booking/admin/booking-logs.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The log page of JS Rezervace (/admin/booking/logs) - the shared audit log page with
 *   the endpoint, the texts and the event types / modules of the reservations.
 * @dependencies AuditLogPageConfig.
 */

import { AuditLogPageConfig } from '../../../admin/components/audit-log-page/audit-log-page.config';

export const BOOKING_AUDIT_LOG: AuditLogPageConfig = {
  endpoint: 'booking/logs',
  section: 'booking-logs',
  reportPermission: 'booking-view-logs',
  eventTypes: [
    'event_created', 'event_updated', 'event_deleted', 'event_link_regenerated',
    'reservation_created', 'reservation_updated', 'reservation_cancelled', 'reservations_bulk_cancelled',
    'reservations_paused', 'reservations_resumed', 'mail_texts_updated', 'footer_updated', 'maintenance_status_changed', 'unauthorized_maintenance_toggle_attempt',
    'notifications_on', 'notifications_off',
    'export_csv', 'export_xlsx', 'export_json', 'export_txt', 'error',
  ],
  modules: ['BookingEvent', 'BookingReservation', 'BookingSetting', 'BookingNotifications', 'Export'],
};
