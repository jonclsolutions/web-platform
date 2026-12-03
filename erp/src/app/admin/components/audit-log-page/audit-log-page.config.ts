/**
 * @file audit-log-page.config.ts
 * @path src/app/admin/components/audit-log-page/audit-log-page.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of the read-only audit log page (AuditLogPageComponent) shared by
 *   the core and every application: what a log page differs in (endpoint, translation section,
 *   report permission, the event types and modules its API writes) and the builders of its
 *   buttons and columns. The labels of the columns, filters and toolbar are the same for every log
 *   (core translation section `audit-log`); the page section holds only the table header and the
 *   labels of its event types (`event_<value>`) and modules (`module_<value>`).
 * @note Logs audit (2026-11-30, LG-08 - LG-10): every log also lists the types and modules the
 *   core writes into any log (the application log `log_*`, exports, reports, attachments - texts
 *   in `audit-log`); the table, the filter, the chart and the detail show the labels (a value
 *   without a text stays as it is). Filters of the day (Od / Do) and sorting by the time. The
 *   detail is readable: who, what it concerns, the changes "old → new" and the other details
 *   as lines; "deleted account #id" of an account deleted for good is translated.
 * @usage Route `{ path: 'logs', loadComponent: () => import('…/audit-log-page.component')…,
 *   data: { help, permission, auditLog: SHOP_AUDIT_LOG } }`.
 * @dependencies AdminLocalizationService (texts).
 */

import * as Core from '../../../shared/imports/core-providers';
import { DatePipe } from '@angular/common';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { adminDateFormat } from '../../shared-date/admin-date-format';

/** @description Route data key of the configuration. */
export const AUDIT_LOG_ROUTE_DATA = 'auditLog';

/** @description Translation section of the labels shared by every log page. */
export const AUDIT_LOG_SECTION = 'audit-log';

/**
 * @description Event types the core writes into the log of any module: the application log
 *   (DatabaseLogHandler, `log_<level>`), the exports and reports (LogDataExport) and the
 *   downloads of attachments (AttachmentDownloadController). Their texts are in `audit-log`.
 */
export const AUDIT_LOG_COMMON_EVENT_TYPES: readonly string[] = [
  'log_emergency', 'log_alert', 'log_critical', 'log_error', 'log_warning', 'log_notice', 'log_info',
  'export_csv', 'export_xlsx', 'export_json', 'export_txt',
  'export_raw_csv', 'export_raw_xlsx', 'export_raw_json', 'export_raw_txt', 'generate_report',
  'attachment_download', 'attachment_view',
];

/** @description Modules the core writes into the log of any module (texts in `audit-log`). */
export const AUDIT_LOG_COMMON_MODULES: readonly string[] = ['Application', 'Export', 'Attachment'];

/** @description Largest export offered by default (the newest records) - all on purpose (LG-03). */
export const AUDIT_LOG_EXPORT_LIMIT = 50000;

/** @description Rows of one page of an export of the log (the server allows at most 5000). */
export const AUDIT_LOG_EXPORT_PAGE_SIZE = 5000;

/** @description Author of a row of an account deleted for good (AuditLogPseudonymizer of the API). */
const DELETED_ACCOUNT_PATTERN = /^deleted account #(\d+)$/;

/** @description What one log page differs in. */
export interface AuditLogPageConfig {
  /** API endpoint of the log (`core/logs`, `shop/logs`, …). */
  endpoint: string;
  /** Translation section of the page: `table_header`, `event_<value>`, `module_<value>`. */
  section: string;
  /** Permission of the report (graph) action; '' = everybody who may open the page (e.g. a
   *  sysadmin-only application, which has no permissions). */
  reportPermission: string;
  /** Event types written to the log by the API (filter, chart). */
  eventTypes: string[];
  /** Modules written to the log by the API (filter, chart). */
  modules: string[];
}

/**
 * @description Translation key of a stored value: prefix + the value in snake case
 *   ('PasswordChanged' → 'event_password_changed', 'ShopOrder (Checkout)' →
 *   'module_shop_order_checkout', 'Translation:web' → 'module_translation_web').
 * @param prefix 'event_' or 'module_'.
 * @param value Value stored by the API.
 * @returns Key inside the page section.
 */
export function auditLogLabelKey(prefix: 'event_' | 'module_', value: string): string {
  const snake = value
    .replace(/([a-z0-9])([A-Z])/g, '$1_$2')
    .replace(/[^A-Za-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .toLowerCase();
  return prefix + snake;
}

/**
 * @description Text shared by every log page.
 * @param i18n Admin localization service.
 * @param key Key inside `audit-log`.
 */
function shared(i18n: AdminLocalizationService, key: string): string {
  return i18n.getValue(`${AUDIT_LOG_SECTION}.${key}`);
}

/**
 * @description Options of a select filter with the labels of the page section.
 * @param config Page configuration.
 * @param prefix 'event_' or 'module_'.
 * @param values Stored values.
 * @param i18n Admin localization service.
 */
function options(config: AuditLogPageConfig, prefix: 'event_' | 'module_', values: readonly string[], i18n: AdminLocalizationService): { value: string; label: string }[] {
  return values.map(value => ({ value, label: auditLogLabel(config, prefix, value, i18n) }));
}

/**
 * @description Label of a stored value: the text of the page section, then the shared one
 *   (`audit-log`), otherwise the value itself (a type without a text is still readable).
 * @param config Page configuration.
 * @param prefix 'event_' or 'module_'.
 * @param value Stored value.
 * @param i18n Admin localization service.
 */
export function auditLogLabel(config: AuditLogPageConfig, prefix: 'event_' | 'module_', value: string, i18n: AdminLocalizationService): string {
  const key = auditLogLabelKey(prefix, value);
  const own = i18n.getMergedSection(config.section)?.[key];
  if (typeof own === 'string' && own !== '') return own;
  const common = i18n.getMergedSection(AUDIT_LOG_SECTION)?.[key];
  return typeof common === 'string' && common !== '' ? common : value;
}

/**
 * @description Event types of a log page: its own, then the common ones of the core (once each).
 * @param config Page configuration.
 */
export function auditLogEventTypes(config: AuditLogPageConfig): string[] {
  return [...new Set([...config.eventTypes, ...AUDIT_LOG_COMMON_EVENT_TYPES])];
}

/**
 * @description Modules of a log page: its own, then the common ones of the core (once each).
 * @param config Page configuration.
 */
export function auditLogModules(config: AuditLogPageConfig): string[] {
  return [...new Set([...config.modules, ...AUDIT_LOG_COMMON_MODULES])];
}

/**
 * @description Select definitions of the event type and the module - the table, the detail and
 *   the export show their labels instead of the stored values.
 * @param config Page configuration.
 * @param i18n Admin localization service.
 */
export function createAuditLogInputDefinitions(config: AuditLogPageConfig, i18n: AdminLocalizationService): Core.InputDefinition[] {
  return [
    { column_name: 'event_type', type: 'select', options: options(config, 'event_', auditLogEventTypes(config), i18n) },
    { column_name: 'module', type: 'select', options: options(config, 'module_', auditLogModules(config), i18n) },
  ] as unknown as Core.InputDefinition[];
}

/**
 * @description Author of a row for people: "Smazaný účet #5" for an account deleted for good
 *   (stored in English by the API), otherwise as stored.
 * @param value `user_plain` of the row.
 * @param i18n Admin localization service.
 */
export function auditLogAuthor(value: unknown, i18n: AdminLocalizationService): string {
  const text = typeof value === 'string' ? value : '';
  const deleted = DELETED_ACCOUNT_PATTERN.exec(text);
  return deleted ? shared(i18n, 'deleted_account').replace('{id}', deleted[1]) : text;
}

/**
 * @description Row buttons (the log is read-only: details only).
 * @param i18n Admin localization service.
 */
export function createAuditLogButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: shared(i18n, 'btn_details'), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
  ];
}

/**
 * @description Toolbar: filters, reports (report permission of the page), export.
 * @param config Page configuration.
 * @param i18n Admin localization service.
 */
export function createAuditLogToolbarButtons(config: AuditLogPageConfig, i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: shared(i18n, 'toolbar_filters'), icon: '', class: 'btn-filter', isActive: false },
    { action: 'openGraphBuilder', label: shared(i18n, 'toolbar_generate_reports'), icon: '', class: 'btn-neutral', showIf: true, permission: config.reportPermission },
    { action: 'exportActiveTable', label: shared(i18n, 'toolbar_export_data'), icon: '', class: 'btn-export', showIf: true },
  ];
}

/**
 * @description Columns of the log table.
 * @param i18n Admin localization service.
 */
export function createAuditLogTableColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: shared(i18n, 'col_id'), type: 'text' },
    { key: 'created_at', header: shared(i18n, 'col_time'), type: 'date', format: 'short' },
    { key: 'user_plain', header: shared(i18n, 'col_user'), type: 'text' },
    { key: 'event_type', header: shared(i18n, 'col_action'), type: 'text' },
    { key: 'module', header: shared(i18n, 'col_module'), type: 'text', width: 'fit' },
    { key: 'description', header: shared(i18n, 'col_description'), type: 'text', primary: true },
    { key: 'origin', header: shared(i18n, 'col_ip'), type: 'text', width: 'fit' },
  ];
}

/**
 * @description Fields of the filter builder (2026-11-30): event type and module with the labels of
 *   the page, author, IP / origin, description, day, ID.
 * @param config Page configuration.
 * @param i18n Admin localization service.
 */
export function createAuditLogFilterColumns(config: AuditLogPageConfig, i18n: AdminLocalizationService): Core.FilterColumns[] {
  // Fields of the filter builder (AuditLogController::filterFields() of the API); the first one is
  // the field of a new condition.
  return [
    {
      key: 'event_type', header: shared(i18n, 'filter_event_label'), type: 'select',
      options: options(config, 'event_', auditLogEventTypes(config), i18n), placeholder: shared(i18n, 'filter_event_placeholder'), canSort: true,
    },
    {
      key: 'module', header: shared(i18n, 'col_module'), type: 'select',
      options: options(config, 'module_', auditLogModules(config), i18n), placeholder: shared(i18n, 'filter_module_placeholder'), canSort: true,
    },
    { key: 'user_plain', header: shared(i18n, 'col_user'), type: 'text', placeholder: shared(i18n, 'filter_user_placeholder'), canSort: true },
    // IP / origin: "=" for an exact address (10.0.0.1 is not 10.0.0.10), "contains" for a part.
    { key: 'origin', header: shared(i18n, 'col_ip'), type: 'text', placeholder: shared(i18n, 'filter_ip_placeholder'), canSort: true },
    { key: 'description', header: shared(i18n, 'col_description'), type: 'text', placeholder: '', canSort: false },
    // The day of the event (LG-09) - one field with = > ≥ < ≤ instead of the pair od / do.
    { key: 'created_at', header: shared(i18n, 'col_time'), type: 'date', placeholder: '', canSort: true },
    { key: 'id', header: shared(i18n, 'col_id'), type: 'number', placeholder: shared(i18n, 'filter_id_placeholder'), canSort: true },
    // The rows of one action (request / job) - the link from the history of a record (issue #82).
    { key: 'request_id', header: shared(i18n, 'col_request_id'), type: 'text', placeholder: '', canSort: false },
  ];
}

/**
 * @description Detail / chart columns of a log entry (event type and module chartable): readable
 *   names, who did it, what it concerns, the changes and the other details as lines (prepared by
 *   toAuditLogDetailsView()).
 * @param config Page configuration.
 * @param i18n Admin localization service.
 */
export function createAuditLogDetailsColumns(config: AuditLogPageConfig, i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'id', displayName: shared(i18n, 'details_id'), type: 'text' },
    { key: 'created_at', displayName: shared(i18n, 'details_time'), type: 'date', format: 'medium' },
    { key: 'event_type', displayName: shared(i18n, 'details_event_type'), type: 'text', chartable: true, chartPossibleValues: auditLogEventTypes(config) },
    { key: 'module', displayName: shared(i18n, 'details_module'), type: 'text', chartable: true, chartPossibleValues: auditLogModules(config) },
    { key: 'description', displayName: shared(i18n, 'details_description'), type: 'lines' },
    { key: 'author_label', displayName: shared(i18n, 'details_user'), type: 'text' },
    { key: 'origin', displayName: shared(i18n, 'details_ip'), type: 'text' },
    { key: 'affected_label', displayName: shared(i18n, 'details_affected'), type: 'text' },
    { key: 'changes_text', displayName: shared(i18n, 'details_changes'), type: 'lines' },
    { key: 'context_text', displayName: shared(i18n, 'details_context_data'), type: 'lines' },
    { key: 'request_id', displayName: shared(i18n, 'col_request_id'), type: 'text' },
  ];
}

/**
 * @description A log row prepared for its detail: the author for people, what it concerns
 *   ("User #3"), the changes "old → new" by record and the other details as "key: value" lines.
 * @param item Row of the log (AuditLogResource).
 * @param i18n Admin localization service.
 */
export function toAuditLogDetailsView(item: any, i18n: AdminLocalizationService): any {
  if (!item) return item;
  const context = item.context_data && typeof item.context_data === 'object' ? { ...item.context_data } : null;
  const changes = context?.changes;
  if (context) delete context.changes;
  const affected = item.affected_entity_type
    ? `${item.affected_entity_type}${item.affected_entity_id != null ? ` #${item.affected_entity_id}` : ''}`
    : null;
  return {
    ...item,
    author_label: auditLogAuthor(item.user_plain, i18n) || null,
    affected_label: affected,
    changes_text: changeLines(changes, i18n),
    context_text: valueLines(context, i18n),
  };
}

/**
 * @description The recorded changes (ModelChanges of the API) as lines: a heading per record
 *   ("User #3 · upraveno") and its attributes ("full_name: Eva Malá → Eva Hlavní").
 * @param changes `context_data.changes`.
 * @param i18n Admin localization service.
 */
export function changeLines(changes: unknown, i18n: AdminLocalizationService): string | null {
  if (!Array.isArray(changes) || changes.length === 0) return null;
  const lines: string[] = [];
  for (const entry of changes) {
    if (!entry || typeof entry !== 'object') continue;
    if (typeof entry._more === 'number') {
      lines.push(shared(i18n, 'change_more').replace('{count}', String(entry._more)));
      continue;
    }
    const eventKey = `change_${entry.event}`;
    const eventText = i18n.getMergedSection(AUDIT_LOG_SECTION)?.[eventKey] ?? entry.event;
    lines.push(`${entry.model ?? '?'}${entry.id != null ? ` #${entry.id}` : ''} · ${eventText}`);
    for (const [attribute, pair] of Object.entries(entry.changes ?? {})) {
      const [before, after] = Array.isArray(pair) ? pair : [undefined, pair];
      lines.push(`  ${attribute}: ${plain(before, i18n)} → ${plain(after, i18n)}`);
    }
    for (const [attribute, value] of Object.entries(entry.values ?? {})) {
      lines.push(`  ${attribute}: ${plain(value, i18n)}`);
    }
  }
  return lines.length ? lines.join('\n') : null;
}

/**
 * @description An object as "key: value" lines (a nested value as compact JSON); null when empty.
 *   A moment of the API in the zone of the browser, as in the changes (audit 2026-12-03, 2nd round R5).
 * @param data Object.
 * @param i18n Admin localization (the date format); without it the values as they came.
 */
export function valueLines(data: Record<string, unknown> | null, i18n?: AdminLocalizationService): string | null {
  if (!data) return null;
  const lines = Object.entries(data)
    .filter(([, value]) => value !== null && value !== undefined && value !== '')
    .map(([key, value]) => `${key}: ${plain(value, i18n)}`);
  return lines.length ? lines.join('\n') : null;
}

/** @description A moment of the API (ISO 8601 with "Z" or an offset - ModelChanges, issue #86). */
const ISO_MOMENT = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/;

/**
 * @description One value as text ("-" for nothing, JSON for an object); a moment of the API in the
 *   zone of the browser and the date format of the admin, as every other time of the page (audit
 *   2026-12-03 U2 - it showed UTC).
 * @param value Value.
 * @param i18n Admin localization (the date format); without it the text as it came.
 */
function plain(value: unknown, i18n?: AdminLocalizationService): string {
  if (value === null || value === undefined || value === '') return '-';
  if (i18n && typeof value === 'string' && ISO_MOMENT.test(value)) {
    return new DatePipe(i18n.getDateLocale()).transform(value, adminDateFormat(i18n, 'datetime_seconds'))!;
  }
  return typeof value === 'object' ? JSON.stringify(value) : String(value);
}
