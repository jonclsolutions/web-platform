/**
 * @file logs.config.ts
 * @path src/app/admin/core-pages/logs/logs.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Audit log of the core (core_logs): sign-in, accounts, roles and permissions, legal documents,
 *   languages, external links, the own calendar, settings, retention and security monitoring.
 * @dependencies AuditLogPageConfig (admin/components/audit-log-page).
 */

import { AuditLogPageConfig } from '../../components/audit-log-page/audit-log-page.config';

/** @description Configuration of the log page (route data `auditLog`). */
export const CORE_AUDIT_LOG: AuditLogPageConfig = {
  endpoint: 'core/logs',
  section: 'core-logs',
  reportPermission: 'core-logs-view',
  // Every type the API writes into core_logs (the common ones of the core - the application log,
  // exports, attachments - are added by the page itself); AuditLogEventTypesTest of the API
  // checks that none is missing.
  eventTypes: [
    'login_success', 'login_failed', 'login_blocked', 'login_denied', 'login_captcha_failed',
    'login_2fa_challenge_sent', 'login_2fa_code_invalid', 'login_2fa_code_resent', 'logout',
    'refresh_token_reuse', 'password_confirmed', 'password_confirmation_failed',
    'password_reset_requested', 'password_reset_completed', 'password_reset_failed',
    'password_reset_email_rate_limited', 'PasswordChanged', 'password_change_denied',
    'password_notification_rate_limited', 'password_link_sent', 'account_activated',
    'resend_activation', 'resend_activation_failed', 'account_blocked', 'email_changed',
    'two_factor_disabled', 'sysadmin_created',
    'create', 'create_denied', 'update', 'update_denied', 'soft_delete', 'hard_delete', 'delete',
    'delete_denied', 'soft_delete_bulk', 'hard_delete_bulk', 'delete_bulk', 'restore', 'restore_denied',
    'force_delete_all', 'force_delete_all_denied', 'sync_permissions', 'sync_permissions_denied',
    'export', 'error',
    'email_access_rule_created', 'email_access_rule_deleted', 'email_access_primary_domain_updated',
    'email_access_change_refused', 'email_access_sessions_revoked',
    'retention_updated', 'retention_denied', 'retention_purge', 'support_key_changed', 'support_key_removed',
    'security_retention_updated', 'security_retention_denied', 'security_event_triaged',
    'security_event_deleted', 'security_events_purged', 'security_event_payload_viewed',
    'system_check_run', 'system_status_notifications_updated',
  ],
  modules: [
    'Auth', 'User', 'CoreRole', 'Legal', 'Core', 'CoreLanguage', 'CoreExternalLink', 'CoreCalendarEvent',
    'CoreSystemStatus',
  ],
};
