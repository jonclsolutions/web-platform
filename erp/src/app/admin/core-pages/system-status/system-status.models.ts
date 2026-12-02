/**
 * @file system-status.models.ts
 * @path src/app/admin/core-pages/system-status/system-status.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Data of Core → Stav systému (API `core/system-status`, sysadmin only) and the pure
 *   helpers of the page: the order of the checks (problems first), the text of a result from the
 *   admin i18n (`system-status.result_<key>_<code>` with the values filled in), the limits of a
 *   check, the 7 × 24 grid of the history and the downloadable report (TXT / JSON) - kept out of
 *   the component so they are tested on their own.
 * @note The API sends only states, codes and a few safe values (numbers, short identifiers) - the
 *   texts are built here; a code without a text falls back to a generic sentence, a missing value
 *   shows as '?'.
 * @dependencies none (plain functions; the translation lookup is passed in)
 */

/** State of one check (`skip` = does not apply to this installation). */
export type CheckStatus = 'ok' | 'warn' | 'fail' | 'skip';

/** Overall state of a run. */
export type RunStatus = 'ok' | 'warn' | 'fail';

/** Result of one check. */
export interface SystemCheckResult {
  key: string;
  status: CheckStatus;
  code: string;
  /** Measured values (numbers, short identifiers) - an empty list from an older run. */
  values: Record<string, number | string | boolean> | unknown[];
}

/** A run without its checks (the list of the last runs). */
export interface SystemRunSummary {
  id: number;
  status: RunStatus;
  /** schedule = the scheduler, manual = "Zkontrolovat teď", watchdog = the queue worker (the scheduler stopped). */
  trigger: 'schedule' | 'manual' | 'watchdog';
  created_at: string | null;
  duration_ms: number;
  failed: number;
  warnings: number;
}

/** A run with every check. */
export interface SystemRun extends SystemRunSummary {
  checks: SystemCheckResult[];
}

/**
 * One hour of the history: its worst state, the number of runs and its worst run; `silent` = an
 * hour with no report although one was expected (JS Servery - no run, run_id null).
 */
export interface SystemHistoryHour {
  /** Start of the hour, ISO (UTC). */
  hour: string;
  status: RunStatus | 'silent';
  runs: number;
  run_id: number | null;
}

/** Answer of GET core/system-status. */
export interface SystemStatusOverview {
  latest: SystemRun | null;
  /** The newest run is older than `stale_after_minutes` (or there is none). */
  stale: boolean;
  history: SystemHistoryHour[];
  recent: SystemRunSummary[];
  settings: {
    interval_minutes: number;
    retention_days: number;
    manual_cooldown_seconds: number;
    stale_after_minutes: number;
    thresholds: Record<string, number>;
  };
  /** Seconds until "Zkontrolovat teď" may run again (0 = now). */
  manual_retry_after: number;
}

/** One cell of the history grid. */
export interface HistoryCell {
  /** Start of the hour (local). */
  start: Date;
  /**
   * Start of the hour of the API (`history[].hour`) the cell shows - asked for its runs and named
   * in their heading; the same as `start` in a time zone of whole hours, half an hour off in one
   * like +05:30. Null without a run.
   */
  hour: Date | null;
  /** Worst state of the hour, `none` = no run, `silent` = no report although expected, `future` = not yet. */
  status: RunStatus | 'silent' | 'none' | 'future';
  runs: number;
  /** Run opened by a click (the worst of the hour), null without one. */
  runId: number | null;
}

/** One day (row) of the history grid. */
export interface HistoryDay {
  /** Midnight of the day (local). */
  date: Date;
  cells: HistoryCell[];
}

/** Translation lookup of the section `system-status`: the text, or null when it has none. */
export type TextLookup = (key: string) => string | null;

/** Order of the states on the page: problems first. */
export const STATUS_ORDER: readonly CheckStatus[] = ['fail', 'warn', 'ok', 'skip'];

/**
 * Limits shown under a check: check key → its text key (`limit_<key>`) - the placeholders are the
 * threshold names of the API (`{database_warn_ms}` …).
 */
export const CHECK_LIMITS: Readonly<Record<string, string>> = {
  database: 'limit_database',
  cache: 'limit_cache',
  queue_worker: 'limit_queue_worker',
  failed_jobs: 'limit_failed_jobs',
  scheduler: 'limit_scheduler',
  disk_space: 'limit_disk_space',
  certificate: 'limit_certificate',
  backups: 'limit_backups',
  system_updates: 'limit_system_updates',
  host_status: 'limit_host_status',
};

/**
 * @description The checks of a run, problems first (failed, warnings, ok, not applicable), each
 *   group in the order of the API.
 * @param checks Checks of a run.
 * @returns A new sorted array.
 */
export function sortChecks(checks: readonly SystemCheckResult[]): SystemCheckResult[] {
  const rank = (status: CheckStatus) => {
    const index = STATUS_ORDER.indexOf(status);
    return index < 0 ? STATUS_ORDER.length : index;
  };
  return checks.map((check, index) => ({ check, index }))
    .sort((a, b) => rank(a.check.status) - rank(b.check.status) || a.index - b.index)
    .map(entry => entry.check);
}

/** Values that are an age in whole minutes / hours / days: 0 reads "<1" ("before <1 min", never "0 min"). */
export const DURATION_VALUES: readonly string[] = ['minutes', 'hours', 'remote_hours', 'days'];

/**
 * @description Fills the `{name}` placeholders of a text: numbers in the locale of the admin
 *   (9.5 → "9,5"), an age of 0 (DURATION_VALUES) as "<1", strings as they are, booleans by the
 *   given words; a value that is missing becomes '?'.
 * @param template Text with placeholders.
 * @param values Values by name.
 * @param locale Locale of the numbers (e.g. 'cs-CZ').
 * @param yesNo Words of true / false.
 * @returns The filled text.
 */
export function fillPlaceholders(template: string, values: Record<string, unknown>, locale: string, yesNo: [string, string] = ['yes', 'no']): string {
  return template.replace(/\{([a-z_]+)\}/g, (_, name: string) => {
    const value = values[name];
    if (value === 0 && DURATION_VALUES.includes(name)) return '<1';
    if (typeof value === 'number') return new Intl.NumberFormat(locale, { maximumFractionDigits: 1 }).format(value);
    if (typeof value === 'boolean') return value ? yesNo[0] : yesNo[1];
    if (typeof value === 'string') return value;
    return '?';
  });
}

/**
 * @description Values of a result as an object (an empty list of an older run = no values).
 * @param check Result.
 * @returns The values by name.
 */
export function valuesOf(check: SystemCheckResult): Record<string, number | string | boolean> {
  return Array.isArray(check.values) ? {} : check.values;
}

/**
 * @description Sentence of a result: `result_<key>_<code>`, else the generic `result_<code>`
 *   (e.g. `result_crashed`), else `result_unknown` with the code; values filled in.
 * @param check Result.
 * @param text Lookup of the section.
 * @param locale Locale of the numbers.
 * @returns The sentence.
 */
export function resultText(check: SystemCheckResult, text: TextLookup, locale: string): string {
  const template = text(`result_${check.key}_${check.code}`) ?? text(`result_${check.code}`) ?? text('result_unknown') ?? '{code}';
  return fillPlaceholders(template, { ...valuesOf(check), code: check.code }, locale);
}

/**
 * @description Name of a check (`check_<key>`), the key itself without a text.
 * @param key Key of the check.
 * @param text Lookup of the section.
 * @returns The name.
 */
export function checkLabel(key: string, text: TextLookup): string {
  return text(`check_${key}`) ?? key;
}

/**
 * @description The limits of a check with the configured thresholds (null for a check without
 *   limits).
 * @param key Key of the check.
 * @param thresholds Thresholds of the API settings.
 * @param text Lookup of the section.
 * @param locale Locale of the numbers.
 * @returns The text or null.
 */
export function limitText(key: string, thresholds: Record<string, number>, text: TextLookup, locale: string): string | null {
  const textKey = CHECK_LIMITS[key];
  const template = textKey ? text(textKey) : null;
  return template ? fillPlaceholders(template, thresholds, locale) : null;
}

/**
 * @description Key of a local hour (day + hour), used to match the history to the grid.
 * @param date Time.
 * @returns e.g. '2026-12-01T10'.
 */
export function localHourKey(date: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}`;
}

/**
 * @description The history as a grid of `days` rows (the oldest first, today last) × 24 local
 *   hours: the worst state of the hour (two UTC hours falling into one local hour on the change
 *   of the time keep the worse one), `none` without a run, `future` for the hours to come.
 * @param history Hours of the API.
 * @param now Current time.
 * @param days Number of days (the retention).
 * @returns The rows.
 */
export function historyGrid(history: readonly SystemHistoryHour[], now: Date, days: number): HistoryDay[] {
  // an hour with a run always wins over a silent one (two API hours in one local hour - DST)
  const rank: Record<string, number> = { silent: 0, ok: 1, warn: 2, fail: 3 };
  const byHour = new Map<string, SystemHistoryHour>();
  for (const entry of history) {
    const key = localHourKey(new Date(entry.hour));
    const known = byHour.get(key);
    if (!known) {
      byHour.set(key, entry);
    } else {
      const worse = rank[entry.status] >= rank[known.status] ? entry : known;
      byHour.set(key, { ...worse, runs: entry.runs + known.runs });
    }
  }

  const rows: HistoryDay[] = [];
  for (let offset = days - 1; offset >= 0; offset--) {
    const date = new Date(now.getFullYear(), now.getMonth(), now.getDate() - offset);
    const cells: HistoryCell[] = [];
    for (let hour = 0; hour < 24; hour++) {
      const start = new Date(date.getFullYear(), date.getMonth(), date.getDate(), hour);
      const entry = byHour.get(localHourKey(start));
      if (entry) {
        cells.push({ start, hour: new Date(entry.hour), status: entry.status, runs: entry.runs, runId: entry.run_id });
      } else {
        cells.push({ start, hour: null, status: start.getTime() > now.getTime() ? 'future' : 'none', runs: 0, runId: null });
      }
    }
    rows.push({ date, cells });
  }
  return rows;
}

/** What the report needs besides the run. */
export interface ReportContext {
  /** Host of the installation (window.location.host). */
  host: string;
  /** Time of the download. */
  generatedAt: Date;
  /** Lookup of the section. */
  text: TextLookup;
  /** Locale of the numbers. */
  locale: string;
  /** Formats a time in the format of the administration. */
  formatTime: (value: string | Date | null) => string;
}

/**
 * @description The report as text: installation, time and kind of the run, the overall state and
 *   every check (problems first) with its state, name and result; the time of the download. Only
 *   what the page shows - no secrets.
 * @param run The run.
 * @param ctx Context.
 * @returns The text (lines end with \n).
 */
export function reportText(run: SystemRun, ctx: ReportContext): string {
  const t = (key: string) => ctx.text(key) ?? key;
  // width of the widest "[state]", so the names of the checks line up
  const width = Math.max(...STATUS_ORDER.map(status => t(`status_${status}`).length)) + 2;
  const lines = [
    fillPlaceholders(t('report_title'), { host: ctx.host }, ctx.locale),
    fillPlaceholders(t('report_run'), {
      time: ctx.formatTime(run.created_at), trigger: t(`trigger_${run.trigger}`), duration: run.duration_ms,
    }, ctx.locale),
    fillPlaceholders(t('report_overall'), {
      status: t(`overall_${run.status}`), failed: run.failed, warnings: run.warnings,
    }, ctx.locale),
    '',
    ...sortChecks(run.checks).map(check =>
      `${`[${t(`status_${check.status}`)}]`.padEnd(width)} ${checkLabel(check.key, ctx.text)} - ${resultText(check, ctx.text, ctx.locale)}`),
    '',
    fillPlaceholders(t('report_generated'), { time: ctx.formatTime(ctx.generatedAt) }, ctx.locale),
  ];
  return lines.join('\n') + '\n';
}

/**
 * @description The report as JSON: the installation, the time of the download and the run as the
 *   API sent it.
 * @param run The run.
 * @param host Host of the installation.
 * @param generatedAt Time of the download.
 * @returns Pretty-printed JSON.
 */
export function reportJson(run: SystemRun, host: string, generatedAt: Date): string {
  return JSON.stringify({ installation: host, generated_at: generatedAt.toISOString(), run }, null, 2) + '\n';
}

/**
 * @description File name of the report: `stav-systemu-<host>-<yyyy-mm-dd-hhmm>.<ext>` (only
 *   letters, digits, dots and dashes).
 * @param host Host of the installation.
 * @param at Time of the run.
 * @param extension 'txt' or 'json'.
 * @returns The file name.
 */
export function reportFileName(host: string, at: Date, extension: 'txt' | 'json'): string {
  const pad = (n: number) => String(n).padStart(2, '0');
  const stamp = `${at.getFullYear()}-${pad(at.getMonth() + 1)}-${pad(at.getDate())}-${pad(at.getHours())}${pad(at.getMinutes())}`;
  const safeHost = host.replace(/[^A-Za-z0-9.-]+/g, '-').replace(/^-+|-+$/g, '') || 'server';
  return `stav-systemu-${safeHost}-${stamp}.${extension}`;
}
