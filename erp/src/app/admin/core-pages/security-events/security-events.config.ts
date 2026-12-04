/**
 * @file security-events.config.ts
 * @path src/app/admin/core-pages/security-events/security-events.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration (buttons, table / filter / detail columns, explanation texts) of
 * the security monitoring page (core_security_events).
 * @note `createEventTypeInfo(i18n)` builds the templated "what happened" / "we recommend" texts
 * with the placeholders `{route}` / `{ip}` / `{email}` / `{user_id}` / `{occurrences}`. The
 * placeholders STAY literally in the translated text (they are not i18n variables -
 * `buildEventExplanation()` replaces them at runtime with the data of the record).
 * @note Event types (2026-11): every type the API writes - the core ones here, the ones of the
 * applications from their manifests (`securityEventTypes`, apps.registry.ts); the texts of a type
 * are `event_<type>` / `explain_<type>_what` / `explain_<type>_recommendation` of the section.
 * A confirmed attack is evidence: it only goes on to "Útok uzavřen" and a closed attack keeps its
 * state (`triageStatusValues()`); only a reviewed event or a false positive can be deleted.
 * @dependencies apps.registry (APPS - the event types of the applications).
 */
import * as Core from '../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { mapLabeledOptions } from '../../components/builders/labeled-options';
import { BadgeTones, IMPORTANCE_TONES } from '../../components/builders/badge-tones';
import { APPS } from '../../../apps/apps.registry';

const SECTION = 'security-events';

/** Event types written by the API of the core (`CoreSecurityEvent::record()`). */
export const CORE_EVENT_TYPE_VALUES: readonly string[] = [
  'login_captcha_failed', 'login_captcha_service_error', 'form_captcha_failed',
  'form_captcha_service_error', 'form_honeypot', 'throttle_exceeded', 'login_failed',
  'login_brute_force_suspected', 'login_2fa_invalid', 'login_2fa_exhausted',
  'login_2fa_resend_exhausted', 'login_2fa_session_invalid', 'login_blocked_account',
  'login_email_not_allowed', 'refresh_token_invalid', 'refresh_token_reuse',
  'refresh_blocked_account', 'refresh_email_not_allowed', 'password_confirmation_failed',
  'password_reset_email_rate_limited', 'password_reset_token_invalid',
  'account_activation_token_invalid', 'account_activation_blocked_account', 'invalid_signed_url',
  'unauthenticated_access_attempt', 'permission_denied', 'user_create_domain_not_whitelisted',
  'user_update_domain_not_whitelisted', 'scan_probe', 'method_not_allowed',
  'path_traversal_attempt', 'csp_violation', 'realtime_channel_denied',
  // Exploring the server, by a bot or by hand (RequestInspector, issue #84).
  'tool_signature', 'resource_enumeration', 'injection_attempt', 'malformed_request',
];

/**
 * @description All event types of the page: the core ones, then those of the installed
 *   applications (their manifests) - an application removed from apps.registry.ts takes its
 *   types with it.
 */
export function eventTypeValues(): string[] {
  const types = [...CORE_EVENT_TYPE_VALUES];
  for (const app of APPS) {
    for (const type of app.securityEventTypes ?? []) if (!types.includes(type)) types.push(type);
  }
  return types;
}

/** @description Translation key of the label of an event type. */
function eventTypeLabelKey(type: string): string {
  return `event_${type}`;
}

export const SEVERITY_VALUES: string[] = ['info', 'warning', 'critical'];

/** @description Shared by FORM_FIELDS / FILTER_COLUMNS and the triage modal select of `SecurityEventsComponent`. */
export const STATUS_VALUES: string[] = ['new', 'reviewed', 'false_positive', 'confirmed_attack', 'attack_closed'];

/** States an event can be deleted in one by one (the API `CoreSecurityEvent::DELETABLE_STATUSES`). */
export const DELETABLE_STATUSES: readonly string[] = ['reviewed', 'false_positive'];

/**
 * Tones of the triage states (coloured labels): new waits for a review, a confirmed attack is red,
 * a closed attack is evidence that no longer needs anything.
 */
export const STATUS_TONES: BadgeTones = {
  new: 'warning',
  reviewed: 'neutral',
  false_positive: 'neutral',
  confirmed_attack: 'danger',
  attack_closed: 'info',
};

/**
 * @description States the triage may set from the current one (the API refuses the others): a
 *   confirmed attack only stays or is closed, a closed attack keeps its state (its note can
 *   still change); "Útok uzavřen" is offered only for a confirmed attack.
 * @param current Current state of the event.
 */
export function triageStatusValues(current: string): string[] {
  if (current === 'attack_closed') return ['attack_closed'];
  if (current === 'confirmed_attack') return ['confirmed_attack', 'attack_closed'];
  return STATUS_VALUES.filter(status => status !== 'attack_closed');
}

const SEVERITY_LABEL_KEYS: Record<string, string> = {
  info: 'severity_info',
  warning: 'severity_warning',
  critical: 'severity_critical',
};

const STATUS_LABEL_KEYS: Record<string, string> = {
  new: 'status_new',
  reviewed: 'status_reviewed',
  false_positive: 'status_false_positive',
  confirmed_attack: 'status_confirmed_attack',
  attack_closed: 'status_attack_closed',
};

/** @description `{value,label}` pairs of the event types (labels `event_<type>`). */
function eventTypeOptions(i18n: AdminLocalizationService) {
  const types = eventTypeValues();
  return mapLabeledOptions(SECTION, types, Object.fromEntries(types.map(type => [type, eventTypeLabelKey(type)])), i18n);
}

export function createButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_details`), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_triage`), isActive: true, type: 'edit_button', action: 'edit', permission: 'core-security-update', icon: 'edit' },
    // Only a reviewed event or a false positive (a new one waits for its evaluation, an attack is evidence).
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_delete`), isActive: true, type: 'delete_button', action: 'delete', permission: 'core-security-delete', icon: 'delete', visibleWhen: (item: any) => isDeletable(item) },
  ];
}

/**
 * @description Whether the event can be deleted one by one - `deletable` of the API, the state for
 *   a row without it.
 * @param item Row of `core_security_events`.
 */
export function isDeletable(item: any): boolean {
  return typeof item?.deletable === 'boolean' ? item.deletable : DELETABLE_STATUSES.includes(item?.status);
}

export function createToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: i18n.getValue(`${SECTION}.toolbar_filters`), icon: '', class: 'btn-filter', isActive: false },
    { action: 'openGraphBuilder', label: i18n.getValue(`${SECTION}.toolbar_generate_reports`), icon: '', class: 'btn-neutral', showIf: true, permission: 'core-security-view' },
    { action: 'exportActiveTable', label: i18n.getValue(`${SECTION}.toolbar_export_data`), icon: '', class: 'btn-export', showIf: true },
  ];
}

/**
 * @description Mapping of the technical values to translated text for the
 * `event_type` / `severity` / `status` columns in the table and the export -
 * `TableBuilderComponent` applies it automatically by `column_name`.
 */
export function createFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  return [
    { column_name: 'event_type', type: 'select', options: eventTypeOptions(i18n) } as unknown as Core.InputDefinition,
    { column_name: 'severity', type: 'select', options: mapLabeledOptions(SECTION, SEVERITY_VALUES, SEVERITY_LABEL_KEYS, i18n) } as unknown as Core.InputDefinition,
    { column_name: 'status', type: 'select', options: mapLabeledOptions(SECTION, STATUS_VALUES, STATUS_LABEL_KEYS, i18n) } as unknown as Core.InputDefinition,
  ];
}

export function createTableColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    { key: 'last_seen_at', header: i18n.getValue(`${SECTION}.col_last_seen`), type: 'date', format: 'short' },
    { key: 'event_type', header: i18n.getValue(`${SECTION}.col_event_type`), type: 'text', primary: true },
    { key: 'severity', header: i18n.getValue(`${SECTION}.col_severity`), type: 'text', tones: IMPORTANCE_TONES },
    { key: 'ip_address', header: i18n.getValue(`${SECTION}.col_ip`), type: 'text', width: 'fit' },
    { key: 'occurrences', header: i18n.getValue(`${SECTION}.col_occurrences`), type: 'number' },
    { key: 'status', header: i18n.getValue(`${SECTION}.col_status`), type: 'text', tones: STATUS_TONES },
  ];
}

export function createFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  // Fields of the filter builder (CoreSecurityEventController::filterFields() of the API).
  return [
    { key: 'event_type', header: i18n.getValue(`${SECTION}.col_event_type`), type: 'select', options: eventTypeOptions(i18n), placeholder: i18n.getValue(`${SECTION}.filter_event_type_placeholder`), canSort: true },
    { key: 'severity', header: i18n.getValue(`${SECTION}.col_severity`), type: 'select', options: mapLabeledOptions(SECTION, SEVERITY_VALUES, SEVERITY_LABEL_KEYS, i18n), placeholder: i18n.getValue(`${SECTION}.filter_severity_placeholder`), canSort: true },
    { key: 'status', header: i18n.getValue(`${SECTION}.col_status`), type: 'select', options: mapLabeledOptions(SECTION, STATUS_VALUES, STATUS_LABEL_KEYS, i18n), placeholder: i18n.getValue(`${SECTION}.filter_status_placeholder`), canSort: true },
    // "=" for exactly one address (a link "všechny události z této IP" uses it), "contains" for a part.
    { key: 'ip_address', header: i18n.getValue(`${SECTION}.col_ip`), type: 'text', placeholder: i18n.getValue(`${SECTION}.filter_ip_placeholder`), canSort: true },
    // The day of the last occurrence (a click on a chart day sets "= that day"); the default sorting.
    { key: 'last_seen_at', header: i18n.getValue(`${SECTION}.col_last_seen`), type: 'date', placeholder: '', canSort: true },
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'number', placeholder: i18n.getValue(`${SECTION}.filter_id_placeholder`), canSort: true },
  ];
}

/**
 * @description Columns of the detail of an event - readable names; the account, the evaluation
 *   and the details are the prepared values of `toDetailsView()` (`user_label`,
 *   `reviewed_label`, `context_text`).
 */
export function createDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'id', displayName: i18n.getValue(`${SECTION}.details_id`), type: 'text' },
    { key: 'event_type', displayName: i18n.getValue(`${SECTION}.details_event_type`), type: 'text', chartable: true, chartPossibleValues: eventTypeValues() },
    { key: 'severity', displayName: i18n.getValue(`${SECTION}.details_severity`), type: 'text', chartable: true, chartPossibleValues: SEVERITY_VALUES },
    { key: 'status', displayName: i18n.getValue(`${SECTION}.details_status`), type: 'text', chartable: true, chartPossibleValues: STATUS_VALUES },
    { key: 'reviewed_label', displayName: i18n.getValue(`${SECTION}.details_reviewed`), type: 'text' },
    { key: 'notes', displayName: i18n.getValue(`${SECTION}.details_notes`), type: 'lines' },
    { key: 'ip_address', displayName: i18n.getValue(`${SECTION}.details_ip`), type: 'text' },
    { key: 'user_label', displayName: i18n.getValue(`${SECTION}.details_user`), type: 'text' },
    { key: 'occurrences', displayName: i18n.getValue(`${SECTION}.details_occurrences`), type: 'text' },
    { key: 'first_seen_at', displayName: i18n.getValue(`${SECTION}.details_first_seen`), type: 'date', format: 'medium' },
    { key: 'last_seen_at', displayName: i18n.getValue(`${SECTION}.details_last_seen`), type: 'date', format: 'medium' },
    { key: 'route', displayName: i18n.getValue(`${SECTION}.details_route`), type: 'text' },
    { key: 'method', displayName: i18n.getValue(`${SECTION}.details_method`), type: 'text' },
    { key: 'user_agent', displayName: i18n.getValue(`${SECTION}.details_user_agent`), type: 'text' },
    { key: 'context_text', displayName: i18n.getValue(`${SECTION}.details_context_data`), type: 'lines' },
  ];
}

/**
 * @description The event prepared for its detail: the account as "name (e-mail)" (`#id` of a
 *   deleted account), who evaluated it and when, the details as "key: value" lines instead of JSON.
 * @param item Row of `core_security_events` (shape of `CoreSecurityEventResource`).
 * @param formatDate Formats a date and time in the admin format of the language.
 */
export function toDetailsView(item: any, formatDate: (value: string) => string): any {
  if (!item) return item;
  const user = item.user;
  const userLabel = user
    ? [user.full_name, user.user_email ? `(${user.user_email})` : ''].filter(Boolean).join(' ')
    : (item.user_id != null ? `#${item.user_id}` : null);
  const reviewer = item.reviewed_by?.full_name ?? null;
  const reviewedLabel = reviewer || item.reviewed_at
    ? [reviewer, item.reviewed_at ? formatDate(item.reviewed_at) : ''].filter(Boolean).join(' · ')
    : null;
  return { ...item, user_label: userLabel, reviewed_label: reviewedLabel, context_text: contextLines(item.context_data) };
}

/**
 * @description The details of an event as "key: value" lines (a nested value as compact JSON);
 *   null without details.
 * @param context `context_data` of the event.
 */
export function contextLines(context: unknown): string | null {
  if (!context || typeof context !== 'object') return context ? String(context) : null;
  const lines = Object.entries(context as Record<string, unknown>)
    .filter(([, value]) => value !== null && value !== undefined && value !== '')
    .map(([key, value]) => `${key}: ${typeof value === 'object' ? JSON.stringify(value) : String(value)}`);
  return lines.length ? lines.join('\n') : null;
}

/**
 * @description `{value,label}` pairs of the triage modal select of the component - the same
 * `STATUS_VALUES` / `STATUS_LABEL_KEYS` pair as FORM_FIELDS / FILTER_COLUMNS.
 */
export function createStatusOptions(i18n: AdminLocalizationService, values: string[] = STATUS_VALUES) {
  return mapLabeledOptions(SECTION, values, STATUS_LABEL_KEYS, i18n);
}

/**
 * @description One explanation of an `event_type` - "what happened" and "what we recommend" are
 * TEMPLATES with placeholders (`{route}`, `{ip}`, `{email}`, `{user_id}`, `{occurrences}`) that
 * `buildEventExplanation()` replaces with the data of the record. The placeholders STAY
 * literally in the translated text - runtime substitution, not i18n variables.
 */
interface EventTypeInfo {
  label: string;
  whatHappened: string;
  recommendation: string;
}

/**
 * @description Builds the `EVENT_TYPE_INFO` map from the `event-explanations` i18n keys - one
 * item per `event_type`, plus a fallback for an unknown type.
 */
export function createEventTypeInfo(i18n: AdminLocalizationService): Record<string, EventTypeInfo> {
  const result: Record<string, EventTypeInfo> = {};
  for (const type of eventTypeValues()) {
    result[type] = {
      label: i18n.getValue(`${SECTION}.${eventTypeLabelKey(type)}`),
      whatHappened: i18n.getValue(`${SECTION}.explain_${type}_what`),
      recommendation: i18n.getValue(`${SECTION}.explain_${type}_recommendation`),
    };
  }
  return result;
}

/** @description Fallback for an event type without its own explanation yet. */
export function createFallbackEventInfo(i18n: AdminLocalizationService): EventTypeInfo {
  return {
    label: i18n.getValue(`${SECTION}.explain_fallback_label`),
    whatHappened: i18n.getValue(`${SECTION}.explain_fallback_what`),
    recommendation: i18n.getValue(`${SECTION}.explain_fallback_recommendation`),
  };
}

/**
 * @description Builds the explanation of a specific record - fills the real data (IP, route,
 * e-mail, user ID, occurrence count) into the template. The e-mail is read from
 * `context_data.email` (stored only by `AuthController` for login events, missing for other
 * types - the `{email}` placeholder is then replaced by a generic text).
 * @param item Row of `core_security_events` (shape of `CoreSecurityEventResource`).
 * @param i18n Needed for building the event-type-info map and the fallback text.
 */
export function buildEventExplanation(item: any, i18n: AdminLocalizationService): EventTypeInfo {
  const eventTypeInfo = createEventTypeInfo(i18n);
  const info = eventTypeInfo[item?.event_type] ?? createFallbackEventInfo(i18n);
  const email = item?.context_data?.email ?? i18n.getValue(`${SECTION}.explain_unknown_account`);
  const replacements: Record<string, string> = {
    '{route}': item?.route ?? i18n.getValue(`${SECTION}.explain_unknown_endpoint`),
    '{ip}': item?.ip_address ?? i18n.getValue(`${SECTION}.explain_unknown_ip`),
    '{email}': email,
    '{user_id}': item?.user_id != null ? String(item.user_id) : i18n.getValue(`${SECTION}.explain_unknown`),
    '{occurrences}': item?.occurrences != null ? String(item.occurrences) : '?',
  };

  const fill = (template: string): string =>
    Object.entries(replacements).reduce((text, [key, value]) => text.split(key).join(value), template);

  return {
    label: info.label,
    whatHappened: fill(info.whatHappened),
    recommendation: fill(info.recommendation),
  };
}
// ── Who tries what (issue #84, patch 2) ─────────────────────────────────────

/** Network of an IP address (API IpNetwork - local DB-IP Lite). */
export interface IpNetworkInfo {
  asn: number | null;
  org: string | null;
  country: string | null;
  /** A data centre / cloud by the name of the provider (a hint, not a verdict). */
  hosting: boolean;
}

/** One distinct request of an event (API `hits`). */
export interface SecurityEventHit {
  method: string | null;
  path: string;
  /** Names of the query parameters only, comma separated. */
  query_keys: string | null;
  /** What was found in the request (pattern, reason, tool) - never its value. */
  note: string | null;
  hits: number;
  first_at: string;
  last_at: string;
}

/** Guess of the API whether an actor is a bot or a person. */
export type ActorKind = 'bot' | 'person' | 'unclear';

/** Everything one IP or account did (GET core/security_events/actor). */
export interface SecurityActor {
  actor: {
    ip: string | null;
    user_id: number | null;
    accounts: { id: number; full_name: string }[];
    ips: string[];
    network: IpNetworkInfo | null;
  };
  summary: {
    events: number;
    occurrences: number;
    first_seen_at: string | null;
    last_seen_at: string | null;
    types: Record<string, number>;
    tools: string[];
    kind: ActorKind;
  };
  events: {
    id: number; event_type: string; severity: string; status: string; ip_address: string | null;
    route: string | null; occurrences: number; hits_count: number; note: string | null;
    first_seen_at: string; last_seen_at: string;
  }[];
}

/** Who explores the server over 1 / 7 days (GET core/security_events/overview). */
export interface SecurityOverview {
  days: number;
  kinds: Record<ActorKind, number>;
  actors: {
    ip: string; network: IpNetworkInfo | null; kind: ActorKind; events: number; occurrences: number;
    types: Record<string, number>; last_seen_at: string; signed_in: boolean;
  }[];
  paths: { path: string; hits: number; actors: number }[];
  agents: { user_agent: string; occurrences: number; actors: number }[];
  networks: (IpNetworkInfo & { actors: number; occurrences: number })[];
  /** Whether the IP databases are downloaded (without them no network is shown). */
  ip_database: boolean;
}

/** Sample of the first request of an exploring event (GET core/security_events/{id}/payload, sysadmin). */
export interface SecurityEventPayload {
  /** Method, address with its query and at most 2 KB of the body - secrets hidden. */
  sample: string;
  /** SHA-256 of the whole query + body (the same exploit from other IPs). */
  hash: string | null;
  /** Size of the body in bytes. */
  size: number | null;
  /** Days the sample is kept. */
  retention_days: number;
}

/** Most distinct requests the API keeps of one event (CoreSecurityEvent::MAX_HITS). */
export const MAX_EVENT_HITS = 50;

/**
 * @description One line of a network: "Provider (AS64500) · US · datacentrum / cloud".
 * @param network Network of the API (null = none).
 * @param i18n Localization.
 * @returns '' without a network.
 */
export function networkLabel(network: IpNetworkInfo | null | undefined, i18n: AdminLocalizationService): string {
  if (!network) return '';
  const provider = [network.org, network.asn !== null && network.asn !== undefined ? `(AS${network.asn})` : null].filter(Boolean).join(' ');
  return [provider, network.country, network.hosting ? i18n.getValue(`${SECTION}.network_hosting`) : null]
    .filter(part => !!part).join(' · ');
}

/**
 * @description The tried address of a request: "/path?names,of,parameters".
 * @param hit Request of an event.
 */
export function hitAddress(hit: Pick<SecurityEventHit, 'path' | 'query_keys'>): string {
  return '/' + hit.path.replace(/^\/+/, '') + (hit.query_keys ? `?${hit.query_keys}` : '');
}

/**
 * @description Lines of the detail about the request and its network (label - value), only the
 *   known ones.
 * @param event Event of the API (request_meta, network).
 * @param i18n Localization.
 */
export function requestMetaLines(event: any, i18n: AdminLocalizationService): { label: string; value: string }[] {
  const meta = event?.request_meta ?? {};
  const lines: { key: string; value: unknown }[] = [
    { key: 'meta_network', value: networkLabel(event?.network, i18n) },
    { key: 'meta_host', value: meta.host },
    { key: 'meta_referer', value: meta.referer },
    { key: 'meta_content_type', value: meta.content_type },
    { key: 'meta_content_length', value: meta.content_length },
    { key: 'meta_language', value: meta.accept_language },
    { key: 'meta_protocol', value: meta.protocol },
    { key: 'meta_query_keys', value: meta.query_keys },
  ];
  return lines
    .filter(line => line.value !== undefined && line.value !== null && line.value !== '')
    .map(line => ({ label: i18n.getValue(`${SECTION}.${line.key}`), value: String(line.value) }));
}

/**
 * @description Event types of an actor with their label and count, the most frequent first.
 * @param types Type → occurrences.
 * @param i18n Localization.
 */
export function typeEntries(types: Record<string, number> | null | undefined, i18n: AdminLocalizationService): { type: string; label: string; count: number }[] {
  return Object.entries(types ?? {})
    .map(([type, count]) => ({ type, label: i18n.getValue(`${SECTION}.${eventTypeLabelKey(type)}`), count: Number(count) || 0 }))
    .sort((a, b) => b.count - a.count);
}
