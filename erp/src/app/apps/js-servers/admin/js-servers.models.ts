/**
 * @file js-servers.models.ts
 * @path src/app/apps/js-servers/admin/js-servers.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Types of the API of JS Servery (js-servers/servers…, js-servers/settings) and pure helpers of its pages:
 *   the state of a server, problems first, the counts of the states, the history in the shape of
 *   the shared grid, the commands for SSH, the age of a report, the check of a domain (the same
 *   rule as the API), the downloaded report as JSON.
 * @dependencies system-status.models of the core (RunStatus, SystemCheckResult, SystemHistoryHour).
 */

import type { RunStatus, SystemCheckResult, SystemHistoryHour, SystemRun } from '../../../admin/core-pages/system-status/system-status.models';

/** State of a server in the overview (API JsServersServer::state()). */
export type ServerState = 'blocked' | 'never' | 'silent' | 'ok' | 'warn' | 'fail';

/** A registered server (never its key). */
export interface JsServer {
  id: number;
  name: string;
  domain: string;
  /** Own note of the administrators (issue #89), null without one. */
  note?: string | null;
  report_id: string;
  is_blocked: boolean;
  state: ServerState;
  /** When the key was last replaced. */
  secret_rotated_at: string | null;
  last_report_at: string | null;
  /** The first accepted report (the history marks silent hours after it). */
  first_report_at?: string | null;
  /** Since when it is blocked. */
  blocked_at?: string | null;
  /** The last refused report of this server and why. */
  refused_at?: string | null;
  refused_reason?: RefusalReason | null;
  last_status: RunStatus | null;
  last_version: string | null;
  last_failed: number;
  last_warnings: number;
  created_at: string | null;
  updated_at: string | null;
}

/** Why the central installation refused a report of a known server (API ReportReceiver). */
export type RefusalReason = 'time' | 'blocked' | 'signature' | 'invalid' | 'replay';

/** What a server needs - shown ONCE (adding, a new key). */
export interface ServerCredentials {
  report_id: string;
  key: string;
  url: string;
  /** The three lines for the `.env` of the server. */
  env: string;
}

/** Answer of adding a server and of a new key. */
export interface ServerWithCredentials {
  server: JsServer;
  credentials: ServerCredentials;
}

/** A report without its checks. */
export interface ServerReportSummary {
  id: number;
  status: RunStatus;
  trigger: 'schedule' | 'manual' | 'watchdog';
  received_at: string | null;
  run_at: string | null;
  duration_ms: number;
  version: string;
  environment: string;
  failed: number;
  warnings: number;
}

/** A report with its checks (a run of the system status of the server). */
export interface ServerReport extends ServerReportSummary {
  checks: SystemCheckResult[];
}

/** One hour of the history of a server; `silent` = no report in an hour after its first one (report_id null). */
export interface ServerHistoryHour {
  hour: string;
  status: RunStatus | 'silent';
  runs: number;
  report_id: number | null;
}

/** Answer of `js-servers/servers/{id}/reports`. */
export interface ServerOverview {
  server: JsServer;
  latest: ServerReport | null;
  history: ServerHistoryHour[];
  recent: ServerReportSummary[];
  settings: { retention_days: number; silent_after_minutes: number };
}

/** Order of the states in the overview - problems first. */
export const STATE_ORDER: readonly ServerState[] = ['fail', 'silent', 'warn', 'never', 'ok', 'blocked'];

/** States that need the sysadmin (the filter "Jen problémy"). */
export const PROBLEM_STATES: readonly ServerState[] = ['fail', 'silent', 'warn', 'never'];

/**
 * @description A domain as the API takes it: lower case, a domain with diacritics (pekárna.cz)
 *   turned into its ASCII form (xn--pekrna-rta.cz) by the URL parser of the browser; anything that
 *   is no host name (a scheme, a path, spaces) is returned as typed, so DOMAIN_PATTERN refuses it.
 * @param value Typed domain.
 * @returns The domain to check and send.
 */
export function asciiDomain(value: string): string {
  const domain = value.trim().toLowerCase();
  if (!domain || /[\s/:@?#]/.test(domain) || /^[\x00-\x7f]*$/.test(domain)) return domain;
  try {
    return new URL(`http://${domain}`).hostname;
  } catch {
    return domain;
  }
}

/** A host name - the same rule as the API (ServerRequest::DOMAIN_PATTERN). */
export const DOMAIN_PATTERN = /^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/;

/**
 * @description The servers problems first (STATE_ORDER), then by name.
 * @param servers Servers.
 * @returns A new sorted array.
 */
export function sortServers(servers: readonly JsServer[]): JsServer[] {
  return [...servers].sort((a, b) =>
    STATE_ORDER.indexOf(a.state) - STATE_ORDER.indexOf(b.state) || a.name.localeCompare(b.name) || a.id - b.id);
}

/**
 * @description How many servers are in each state.
 * @param servers Servers.
 * @returns Count per state (every state present, also 0).
 */
export function stateCounts(servers: readonly JsServer[]): Record<ServerState, number> {
  const counts = Object.fromEntries(STATE_ORDER.map(state => [state, 0])) as Record<ServerState, number>;
  for (const server of servers) counts[server.state]++;
  return counts;
}

/**
 * @description The history of a server in the shape of the shared grid (StatusHistoryGridComponent).
 * @param history Hours of the API.
 * @returns Hours with `run_id` = the id of the report opened by a click.
 */
export function toGridHistory(history: readonly ServerHistoryHour[]): SystemHistoryHour[] {
  return history.map(hour => ({ hour: hour.hour, status: hour.status, runs: hour.runs, run_id: hour.report_id }));
}

/**
 * @description The commands to connect to the server and see its state (the user `deploy`, the
 *   installation in /srv/app - docs/deploy/setup_hosting.md).
 * @param domain Domain of the server.
 * @returns Two lines.
 */
export function sshCommands(domain: string): string {
  return `ssh deploy@${domain}\ncd /srv/app && ./deploy.sh status`;
}

/**
 * @description The command that connects a server to JS Servery, run on the own computer (not on
 *   the server): it waits for the three STATUS_REPORT_* lines, writes them into .env, restarts the
 *   containers and sends the first report (deploy.sh report-to).
 * @param domain Domain of the server.
 * @returns One line.
 */
export function reportToCommand(domain: string): string {
  return `ssh -t deploy@${domain} /srv/app/deploy.sh report-to`;
}

/** Answer of `js-servers/settings`: the own choice of the e-mails and how their delivery goes. */
export interface AlertSettings {
  /** The signed-in sysadmin gets the e-mails. */
  email: boolean;
  /** Accounts that get them now (sysadmins with the e-mails on, active, allowed). */
  recipients: number;
  /** E-mails waiting for the next run (not delivered yet). */
  pending: number;
  /** Time of the last run of the evaluation (null = unknown). */
  last_run_at: string | null;
  /** A server is silent after this many minutes without a report. */
  silent_after_minutes: number;
  /** The evaluation runs every this many minutes. */
  interval_minutes: number;
  /** The same problem opens again at most once in this many minutes. */
  cooldown_minutes: number;
}

/**
 * @description Whole minutes since a time (never below 0).
 * @param iso ISO time (null = none).
 * @param now Current time (ms).
 * @returns Minutes, null without a time.
 */
export function minutesSince(iso: string | null, now: number): number | null {
  return iso ? Math.max(0, Math.floor((now - new Date(iso).getTime()) / 60_000)) : null;
}

/**
 * @description The text of an age: its key in the section `js-servers` and its values -
 *   "právě teď" / "před 3 min" / "před 2 h" / "před 1 d".
 * @param minutes Whole minutes.
 * @returns { key, values } of the text.
 */
export function ageText(minutes: number): { key: string; values: Record<string, number> } {
  if (minutes < 1) return { key: 'ago_now', values: {} };
  if (minutes < 60) return { key: 'ago_minutes', values: { minutes } };
  if (minutes < 1440) return { key: 'ago_hours', values: { hours: Math.floor(minutes / 60) } };
  return { key: 'ago_days', values: { days: Math.floor(minutes / 1440) } };
}

/**
 * @description A report in the shape of a run of the system status (the shared report text of
 *   Core → Stav systému): its time is the time of the run at the server, else when it came.
 * @param report The report.
 * @returns The run.
 */
export function reportAsRun(report: ServerReport): SystemRun {
  return {
    id: report.id, status: report.status, trigger: report.trigger, created_at: report.run_at ?? report.received_at,
    duration_ms: report.duration_ms, failed: report.failed, warnings: report.warnings, checks: report.checks,
  };
}

/**
 * @description The downloaded report as JSON: the server (never its key), the time of the
 *   download and the report as the API sent it.
 * @param server The server.
 * @param report The report.
 * @param generatedAt Time of the download.
 * @returns Pretty-printed JSON.
 */
export function serverReportJson(server: JsServer, report: ServerReport, generatedAt: Date): string {
  return JSON.stringify({
    server: { name: server.name, domain: server.domain, report_id: server.report_id }, generated_at: generatedAt.toISOString(), report,
  }, null, 2) + '\n';
}
