/**
 * @file helpdesk-logs.config.ts
 * @path src/app/apps/helpdesk/admin/helpdesk-logs.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Audit log of the application "Helpdesk" (helpdesk_logs): the event types and
 *   modules its API writes (labels `event_<value>` / `module_<value>` of the section
 *   `helpdesk-logs` of its admin texts).
 * @dependencies AuditLogPageConfig (admin/components/audit-log-page).
 */

import { AuditLogPageConfig } from '../../../admin/components/audit-log-page/audit-log-page.config';

/** @description Configuration of the log page (route data `auditLog`). */
export const HELPDESK_AUDIT_LOG: AuditLogPageConfig = {
  endpoint: 'helpdesk/logs',
  section: 'helpdesk-logs',
  reportPermission: 'helpdesk-view-logs',
  eventTypes: ['project_created', 'project_updated', 'project_closed', 'project_reopened', 'project_deleted', 'code_changed', 'key_changed', 'key_removed', 'ticket_updated', 'ticket_replied', 'ticket_note', 'ticket_deleted', 'mail_on', 'mail_off', 'error'],
  modules: ['HelpdeskTicket', 'HelpdeskProject'],
};
