/**
 * @file dashboard.models.ts
 * @path src/app/admin/components/dashboard/dashboard.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shared types and pure helpers of the dashboard parts (DashboardTrendsComponent,
 *   DashboardAttentionComponent, DashboardActivityComponent): the answers of the API
 *   core/dashboard/trends and core/dashboard/attention, the change of a metric against the
 *   previous period, the text of a value (a count or money) and the kind of a log row (the colour
 *   of its action).
 * @dependencies AuditLog event types of the API (AuditLog::ERROR_EVENTS, AUTH_EVENTS, CHANGE_EVENTS).
 */

/** @description Translation section of the texts every dashboard shares. */
export const DASHBOARD_TEXTS = 'dashboard';

/** @description Periods of the metrics (API TrendRange::keys() - `all` = the whole history by month, no comparison). */
export const TREND_RANGES = ['1m', '3m', '6m', 'all'] as const;

/** @description One period of the metrics. */
export type TrendRangeKey = typeof TREND_RANGES[number];

/** @description Default period (API TrendRange::DEFAULT). */
export const DEFAULT_TREND_RANGE: TrendRangeKey = '3m';

/** @description How the change of a metric is coloured: more is neutral / good / bad. */
export type TrendTone = 'neutral' | 'up_good' | 'up_bad';

/** @description What the values of a metric are: counts / plain sums, or money (the e-shop). */
export type TrendUnit = 'count' | 'money';

/** @description One metric over time (API DashboardContext::trend()). */
export interface TrendMetric {
  key: string;
  /** Section of the nodes (`<section>.group_<group>`), null = none. */
  group: string | null;
  tone: TrendTone;
  /** Kind of the values (API DashboardContext::metric() - `count` when missing). */
  unit?: TrendUnit;
  /** Currency of a money metric (ISO 4217, e.g. EUR), else null. */
  currency?: string | null;
  /** Counts (or sums / averages) of the current period by bucket (oldest first). */
  current: number[];
  /** Counts of the previous period by bucket. */
  previous: number[];
  current_sum: number;
  previous_sum: number;
  /** Count of all records now (e.g. all accounts), null = not shown. */
  total: number | null;
  /** Retention of the records in days when shorter than a year, else null. */
  kept_days: number | null;
  /** A share in percent shown with the count (`<section>.trend_<key>_ratio`), null = none. */
  ratio: number | null;
  /** Filter of the chart of this metric (e.g. the area of the log), null = none. */
  filter: TrendFilter | null;
  /** Series narrowed by the chosen value of the filter (the chart), null = none chosen. */
  filtered: TrendSeries | null;
}

/** @description Counts of the two periods (a whole metric or its narrowed part). */
export interface TrendSeries {
  current: number[];
  previous: number[];
  current_sum: number;
  previous_sum: number;
}

/** @description The filter of the chart of one metric (API DashboardContext::trend() filterBy). */
export interface TrendFilter {
  key: string;
  /** Values to choose from - those of the records of the metric (codes, e.g. areas of a log). */
  options: string[];
  /** Chosen value, null = all. */
  value: string | null;
}

/** @description Nodes of one section of the metrics. */
export interface TrendGroup {
  /** Section key ('' = without a section). */
  key: string;
  metrics: TrendMetric[];
}

/**
 * @description The metrics by their sections, in the order of their first metric (the order of
 *   the API).
 * @param metrics Metrics of the answer.
 * @returns Sections with their metrics.
 */
export function groupMetrics(metrics: readonly TrendMetric[]): TrendGroup[] {
  const groups: TrendGroup[] = [];
  for (const metric of metrics) {
    const key = metric.group ?? '';
    let group = groups.find(g => g.key === key);
    if (!group) {
      group = { key, metrics: [] };
      groups.push(group);
    }
    group.metrics.push(metric);
  }
  return groups;
}

/** @description Answer of GET core/dashboard/trends. */
export interface TrendsData {
  module: string;
  today: string;
  range: TrendRangeKey;
  days: number;
  bucket: 'day' | 'week' | 'month';
  /** There is a previous period to compare with (false for `all`). */
  compare: boolean;
  from: string;
  to: string;
  previous_from: string | null;
  previous_to: string | null;
  /** First day (YYYY-MM-DD) of each bucket of the current period. */
  labels: string[];
  metrics: TrendMetric[];
}

/** @description One matter that needs attention (API DashboardContext::attention()). */
export interface AttentionItem {
  key: string;
  count: number;
  /** Admin page of the matter, optionally with its list preset (`?preset=…`). */
  link: string;
  severity: 'info' | 'warning' | 'danger';
  /** The count means something (false = a state, e.g. checks that do not run - label only). */
  countable?: boolean;
}

/** @description Row of a module audit log (core_logs, web_logs …). */
export interface ActivityLogRow {
  id: number;
  created_at: string;
  origin?: string | null;
  event_type: string;
  module: string;
  description: string;
  user_plain?: string | null;
}

/**
 * @description Filters of the activity (log list presets of the API, `all` = none). A dashboard
 *   offers those that make sense for its log (an application log has no sign-ins:
 *   APP_ACTIVITY_FILTERS).
 */
export const ACTIVITY_FILTERS = ['all', 'auth', 'changes', 'errors'] as const;

/** @description One filter of the activity. */
export type ActivityFilter = typeof ACTIVITY_FILTERS[number];

/** @description Filters of the activity of an application log (no sign-ins there). */
export const APP_ACTIVITY_FILTERS: readonly ActivityFilter[] = ['all', 'changes', 'errors'];

/** @description Change of a metric against the previous period. */
export interface TrendDelta {
  /** Rounded percent, null when the previous period had nothing. */
  pct: number | null;
  direction: 'up' | 'down' | 'flat' | 'new';
  /** Meaning of the change by the tone of the metric. */
  mood: 'good' | 'bad' | 'neutral';
}

/**
 * @description Change of a metric: the percent against the previous period, its direction and
 *   whether it is good or bad (only a metric with a tone has a mood - more logins are neither).
 * @param metric The metric.
 * @returns The change; `new` when the previous period had nothing and this one has something.
 */
export function trendDelta(metric: Pick<TrendMetric, 'current_sum' | 'previous_sum' | 'tone'>): TrendDelta {
  const { current_sum: now, previous_sum: before, tone } = metric;
  const direction: TrendDelta['direction'] = before === 0 ? (now > 0 ? 'new' : 'flat') : now > before ? 'up' : now < before ? 'down' : 'flat';
  const pct = before === 0 ? null : Math.round(((now - before) / before) * 100);
  const rising = direction === 'up' || direction === 'new';
  const falling = direction === 'down';
  let mood: TrendDelta['mood'] = 'neutral';
  if (tone === 'up_bad') mood = rising ? 'bad' : falling ? 'good' : 'neutral';
  if (tone === 'up_good') mood = rising ? 'good' : falling ? 'bad' : 'neutral';
  return { pct, direction, mood };
}

/**
 * @description A value of a metric in the admin language: an amount of money with its currency
 *   (whole units - "1 284 €"), else a number ("1 284", a sum keeps up to one decimal).
 * @param value The value.
 * @param metric Its metric (unit and currency).
 * @param locale Locale of the admin (AdminLocalizationService.getDateLocale()).
 * @returns The text.
 */
export function formatMetricValue(value: number, metric: Pick<TrendMetric, 'unit' | 'currency'>, locale: string): string {
  if (metric.unit === 'money' && metric.currency) {
    return new Intl.NumberFormat(locale, { style: 'currency', currency: metric.currency, maximumFractionDigits: 0 }).format(value);
  }
  return new Intl.NumberFormat(locale, { maximumFractionDigits: 1 }).format(value);
}

/**
 * @description Points of the small line of a node (SVG polyline in a 100 × 24 box).
 * @param values Counts by bucket.
 * @returns "x,y x,y …" (an empty text for fewer than two values).
 */
export function sparklinePoints(values: readonly number[]): string {
  if (values.length < 2) return '';
  const max = Math.max(1, ...values);
  const step = 100 / (values.length - 1);
  return values.map((v, i) => `${round1(i * step)},${round1(22 - (v / max) * 20)}`).join(' ');
}

/** @description A number with one decimal (coordinates of the small line). */
function round1(value: number): number {
  return Math.round(value * 10) / 10;
}

/**
 * @description Path and query of an admin link for `[routerLink]` / `[queryParams]`.
 * @param link `/admin/x?preset=y`.
 * @returns `{ path: '/admin/x', query: { preset: 'y' } }` (query null without one).
 */
export function linkParts(link: string): { path: string; query: Record<string, string> | null } {
  const [path, query] = link.split('?');
  return { path, query: query ? Object.fromEntries(new URLSearchParams(query).entries()) : null };
}

/** @description Kind of a log row - the colour of its action in the activity. */
export type ActivityKind = 'auth' | 'warn' | 'create' | 'update' | 'delete' | 'restore' | 'export' | 'error' | 'other';

/** @description Event types of an error (API AuditLog::ERROR_EVENTS). */
const ERROR_EVENTS = new Set(['error', 'log_error', 'log_critical', 'log_alert', 'log_emergency']);

/** @description Event types of a deletion. */
const DELETE_EVENTS = new Set(['delete', 'soft_delete', 'hard_delete', 'force_delete_all', 'delete_bulk', 'soft_delete_bulk', 'hard_delete_bulk']);

/** @description A refused / failed action (login_failed, update_denied, refresh_token_reuse …). */
const REFUSED = /(_failed|_denied|_blocked|_invalid|_reuse|_rate_limited|_refused)$/;

/** @description Sign-in, sign-out, passwords and the state of an account (also of the client portal). */
const AUTH = /^(login|logout|password|two_factor|account_|PasswordChanged|resend_activation|portal_login|portal_logout)/;

/**
 * @description Own event types of an application by their ending (reservation_created,
 *   template_update, reservations_bulk_cancelled …).
 */
const CREATED = /_(created?)$/;
const UPDATED = /_(updated?)$/;
const REMOVED = /_(deleted?|cancell?ed|cancel)$/;

/**
 * @description Kind of a log row by its event type.
 * @param type `event_type` of the row.
 * @returns The kind (`other` for an unknown type).
 */
export function activityKind(type: string): ActivityKind {
  if (ERROR_EVENTS.has(type)) return 'error';
  if (REFUSED.test(type)) return 'warn';
  if (AUTH.test(type)) return 'auth';
  if (type === 'create') return 'create';
  if (type === 'update' || type === 'sync_permissions') return 'update';
  if (DELETE_EVENTS.has(type)) return 'delete';
  if (type === 'restore') return 'restore';
  if (type.startsWith('export') || type === 'generate_report') return 'export';
  if (CREATED.test(type)) return 'create';
  if (UPDATED.test(type)) return 'update';
  if (REMOVED.test(type)) return 'delete';
  return 'other';
}
