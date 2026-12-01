/**
 * @file js-servers-logs.config.ts
 * @path src/app/apps/js-servers/admin/js-servers-logs.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Audit log of the application "JS Servery" (js_servers_logs): the event types and
 *   modules its API writes (labels `event_<value>` / `module_<value>` of the section
 *   `js-servers-logs` of its admin texts).
 * @note Sysadmin only: the report (graph) action needs no permission (`reportPermission: ''`).
 * @dependencies AuditLogPageConfig (admin/components/audit-log-page).
 */

import { AuditLogPageConfig } from '../../../admin/components/audit-log-page/audit-log-page.config';

/** @description Configuration of the log page (route data `auditLog`). */
export const JS_SERVERS_AUDIT_LOG: AuditLogPageConfig = {
  endpoint: 'js-servers/logs',
  section: 'js-servers-logs',
  // the page is the sysadmin's only (no permissions in this application)
  reportPermission: '',
  eventTypes: ['create', 'update', 'block', 'unblock', 'key_rotated', 'hard_delete', 'alerts_on', 'alerts_off', 'export', 'error'],
  modules: ['JsServersServer', 'JsServersAlerts', 'Export'],
};
