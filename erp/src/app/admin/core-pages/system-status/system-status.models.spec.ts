/**
 * @file system-status.models.spec.ts
 * @path src/app/admin/core-pages/system-status/system-status.models.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the pure helpers of Core → Stav systému: order of the checks,
 *   placeholders, texts of the results and limits (with fallbacks), the history grid of 7 days ×
 *   24 hours and the downloadable report (text, JSON, file name); the texts of every limit and of
 *   the checks of the host in both languages of the admin.
 * @dependencies system-status.models.ts; admin i18n cz / en.
 */

import {
  CHECK_LIMITS, SystemCheckResult, SystemHistoryHour, SystemRun, TextLookup,
  checkLabel, fillPlaceholders, historyGrid, limitText, localHourKey, reportFileName, reportJson, reportText, resultText, sortChecks, valuesOf,
} from './system-status.models';
import adminCz from '../../../../assets/i18n/admin/cz/cz.json';
import adminEn from '../../../../assets/i18n/admin/en/en.json';

describe('system-status.models', () => {
  /** A lookup over a small dictionary (null for a missing key). */
  const lookup = (texts: Record<string, string>): TextLookup => key => texts[key] ?? null;
  const check = (key: string, status: SystemCheckResult['status'], code = 'ok', values: SystemCheckResult['values'] = {}): SystemCheckResult =>
    ({ key, status, code, values });

  /**
   * @description Problems first: failed, warnings, ok, not applicable - each group in the order of
   *   the API; the input is not changed; an unknown state goes last.
   * @input ok a, skip b, warn c, fail d, ok e, fail f, unknown g.
   * @output d, f, c, a, e, b, g; the input order unchanged.
   */
  it('sorts the checks problems first', () => {
    const input = [check('a', 'ok'), check('b', 'skip'), check('c', 'warn'), check('d', 'fail'), check('e', 'ok'), check('f', 'fail'), check('g', 'odd' as any)];
    expect(sortChecks(input).map(c => c.key)).toEqual(['d', 'f', 'c', 'a', 'e', 'b', 'g']);
    expect(input.map(c => c.key)).toEqual(['a', 'b', 'c', 'd', 'e', 'f', 'g']);
  });

  /**
   * @description Placeholders: numbers in the locale (one decimal at most), strings as they are,
   *   booleans by the words, a missing value as '?'.
   * @input '{a} {b} {c} {d} {e}' with 9.46, 'redis', true, false; cs-CZ and en-US.
   * @output '9,5 redis ano ne ?' / '9.5 redis yes no ?'.
   */
  it('fills the placeholders', () => {
    const values = { a: 9.46, b: 'redis', c: true, d: false };
    expect(fillPlaceholders('{a} {b} {c} {d} {e}', values, 'cs-CZ', ['ano', 'ne'])).toBe('9,5 redis ano ne ?');
    expect(fillPlaceholders('{a} {b} {c} {d} {e}', values, 'en-US')).toBe('9.5 redis yes no ?');
    expect(fillPlaceholders('no placeholders', {}, 'en-US')).toBe('no placeholders');
    // an age of 0 reads "<1", never "0 min ago"; another 0 stays 0
    expect(fillPlaceholders('{minutes} {hours} {remote_hours} {days} {count}', { minutes: 0, hours: 0, remote_hours: 0, days: 0, count: 0 }, 'cs-CZ'))
      .toBe('<1 <1 <1 <1 0');
    expect(fillPlaceholders('{minutes}', { minutes: 4 }, 'cs-CZ')).toBe('4');
  });

  /**
   * @description The text of a result: the own text of the key and code with the values; else the
   *   generic text of the code; else `result_unknown` with the code; without any text the code.
   *   An empty list of values (an older run) is no values. The name of a check falls back to its key.
   * @input database/slow {ms 250}; cache/crashed; cache/odd; nothing known; values [].
   * @output 'Pomalu: 250 ms.'; 'Spadlo.'; 'Výsledek: odd.'; 'odd'; {}; names.
   */
  it('builds the text of a result with fallbacks', () => {
    const texts = lookup({
      result_database_slow: 'Pomalu: {ms} ms.', result_crashed: 'Spadlo.', result_unknown: 'Výsledek: {code}.', check_database: 'Databáze',
    });
    expect(resultText(check('database', 'warn', 'slow', { ms: 250 }), texts, 'cs-CZ')).toBe('Pomalu: 250 ms.');
    expect(resultText(check('cache', 'fail', 'crashed'), texts, 'cs-CZ')).toBe('Spadlo.');
    expect(resultText(check('cache', 'fail', 'odd'), texts, 'cs-CZ')).toBe('Výsledek: odd.');
    expect(resultText(check('cache', 'fail', 'odd'), lookup({}), 'cs-CZ')).toBe('odd');
    expect(valuesOf(check('x', 'ok', 'ok', []))).toEqual({});
    expect(valuesOf(check('x', 'ok', 'ok', { ms: 1 }))).toEqual({ ms: 1 });
    expect(checkLabel('database', texts)).toBe('Databáze');
    expect(checkLabel('new_check', texts)).toBe('new_check');
  });

  /**
   * @description Limits: only for the checks that have them, with the thresholds of the API; a
   *   check without limits, or a limit without a text, gives null.
   * @input disk_space with {disk_warn_percent 15, disk_fail_percent 5}; storage; database without a text.
   * @output 'pod 15 % / 5 %'; null; null.
   */
  it('builds the limits of a check', () => {
    const texts = lookup({ limit_disk_space: 'pod {disk_warn_percent} % / {disk_fail_percent} %' });
    const thresholds = { disk_warn_percent: 15, disk_fail_percent: 5 };
    expect(limitText('disk_space', thresholds, texts, 'cs-CZ')).toBe('pod 15 % / 5 %');
    expect(limitText('storage', thresholds, texts, 'cs-CZ')).toBeNull();
    expect(limitText('database', thresholds, texts, 'cs-CZ')).toBeNull();
  });

  /**
   * @description Every limit and every result of the checks of the host (backups, containers,
   *   system_updates, host_status - API Checks\*) has its text in Czech and English, and a limit
   *   names only thresholds of the API (config system_status.thresholds).
   * @input CHECK_LIMITS; the codes of the four checks; the section system-status of cz.json, en.json.
   * @output A text for each key in both; each placeholder of a limit is a known threshold.
   */
  it('has the texts of the limits and of the host checks in both languages', () => {
    const thresholds = ['database_warn_ms', 'cache_warn_ms', 'queue_warn_minutes', 'queue_fail_minutes', 'failed_jobs_warn',
      'failed_jobs_fail', 'scheduler_warn_minutes', 'scheduler_fail_minutes', 'disk_warn_percent', 'disk_fail_percent',
      'certificate_warn_days', 'certificate_fail_days', 'backup_fail_hours', 'updates_warn_days', 'host_status_warn_minutes'];
    const codes: Record<string, string[]> = {
      backups: ['ok', 'local_only', 'remote_pending', 'remote_failed', 'remote_old', 'old', 'none', 'no_host_status'],
      containers: ['ok', 'stopped', 'unhealthy', 'starting', 'unknown', 'no_host_status'],
      system_updates: ['ok', 'pending', 'security_late', 'reboot', 'unknown', 'no_host_status'],
      host_status: ['ok', 'stale', 'missing', 'invalid'],
    };
    for (const section of [adminCz['system-status'], adminEn['system-status']] as Array<Record<string, string>>) {
      for (const key of Object.values(CHECK_LIMITS)) {
        expect(section[key]).withContext(key).toBeTruthy();
        for (const [, name] of section[key].matchAll(/\{([a-z_]+)\}/g)) expect(thresholds).withContext(key).toContain(name);
      }
      for (const [key, list] of Object.entries(codes)) {
        expect(section[`check_${key}`]).withContext(key).toBeTruthy();
        for (const code of list) expect(section[`result_${key}_${code}`]).withContext(`${key}.${code}`).toBeTruthy();
      }
    }
  });

  /**
   * @description The grid: 7 rows from 6 days ago to today, 24 local hours each; an hour of the
   *   history gets its state, runs and run; an hour without a run is `none`, an hour to come
   *   `future`; two entries in one local hour keep the worse state and add the runs (also when
   *   the better one comes second).
   * @input now 2026-12-01 10:30 local; history: today 08:00 warn (run 5), 08:00 again ok (run 6,
   *   the same local hour), 09:00 ok then fail, 3 days ago 23:00 fail, 8 days ago ok (outside).
   * @output 7 rows, last = today; today 08:00 warn 5 runs 3 run 5; 09:00 fail 2 runs run 8;
   *   07:00 none; 11:00 future; 3 days ago 23:00 fail; 168 cells.
   */
  it('builds the history grid', () => {
    const now = new Date(2026, 11, 1, 10, 30);
    const at = (days: number, hour: number) => new Date(2026, 11, 1 - days, hour).toISOString();
    const history: SystemHistoryHour[] = [
      { hour: at(0, 8), status: 'warn', runs: 2, run_id: 5 },
      { hour: at(0, 8), status: 'ok', runs: 1, run_id: 6 },
      { hour: at(0, 9), status: 'ok', runs: 1, run_id: 7 },
      { hour: at(0, 9), status: 'fail', runs: 1, run_id: 8 },
      { hour: at(3, 23), status: 'fail', runs: 6, run_id: 3 },
      { hour: at(8, 12), status: 'ok', runs: 6, run_id: 1 },
    ];

    const grid = historyGrid(history, now, 7);

    expect(grid.length).toBe(7);
    expect(grid.reduce((sum, day) => sum + day.cells.length, 0)).toBe(168);
    expect(localHourKey(grid[6].date)).toBe('2026-12-01T00');
    expect(localHourKey(grid[0].date)).toBe('2026-11-25T00');
    const today = grid[6].cells;
    expect(today[8]).toEqual(jasmine.objectContaining({ status: 'warn', runs: 3, runId: 5 }));
    expect(today[9]).toEqual(jasmine.objectContaining({ status: 'fail', runs: 2, runId: 8 }));
    expect(today[8].hour!.toISOString()).toBe(at(0, 8));
    expect(today[7]).toEqual(jasmine.objectContaining({ status: 'none', runs: 0, runId: null, hour: null }));
    expect(today[10].status).toBe('none');
    expect(today[11].status).toBe('future');
    expect(grid[3].cells[23]).toEqual(jasmine.objectContaining({ status: 'fail', runs: 6, runId: 3 }));
  });

  /**
   * @description A silent hour (JS Servery: no report although expected) is its own state without a
   *   run; in one local hour with a reported hour (DST) the reported one wins, either order.
   * @input now 2026-12-01 10:30; 06:00 silent; 07:00 silent then ok (run 4); 05:00 ok (run 3) then silent.
   * @output 06:00 silent, runId null; 07:00 ok run 4; 05:00 ok run 3.
   */
  it('keeps silent hours in the grid', () => {
    const now = new Date(2026, 11, 1, 10, 30);
    const at = (hour: number) => new Date(2026, 11, 1, hour).toISOString();
    const grid = historyGrid([
      { hour: at(6), status: 'silent', runs: 0, run_id: null },
      { hour: at(7), status: 'silent', runs: 0, run_id: null },
      { hour: at(7), status: 'ok', runs: 6, run_id: 4 },
      { hour: at(5), status: 'ok', runs: 6, run_id: 3 },
      { hour: at(5), status: 'silent', runs: 0, run_id: null },
    ], now, 7);
    const today = grid[6].cells;
    expect(today[6]).toEqual(jasmine.objectContaining({ status: 'silent', runs: 0, runId: null }));
    expect(today[7]).toEqual(jasmine.objectContaining({ status: 'ok', runId: 4 }));
    expect(today[5]).toEqual(jasmine.objectContaining({ status: 'ok', runId: 3 }));
  });

  /**
   * @description The text report: title with the host, the run (time, kind, length), the overall
   *   state with counts, every check (problems first, states aligned) with its name and result,
   *   the time of the download; a key without a text shows the key.
   * @input A failing run with database fail, disk warn, version ok; Czech texts (no status_skip).
   * @output The exact lines.
   */
  it('builds the text report', () => {
    const texts = lookup({
      report_title: 'Stav systému – {host}', report_run: 'Kontrola: {time} ({trigger}), {duration} ms',
      report_overall: 'Celkem: {status} (chyby: {failed}, varování: {warnings})', report_generated: 'Staženo: {time}',
      trigger_schedule: 'automaticky', overall_fail: 'Chyba', status_ok: 'V pořádku', status_warn: 'Varování', status_fail: 'Chyba',
      check_database: 'Databáze', check_disk_space: 'Místo na disku', check_version: 'Verze',
      result_database_unreachable: 'Databáze není dostupná ({driver}).', result_disk_space_low: 'Volno jen {free_percent} %.', result_version_ok: 'Verze {version}.',
    });
    const run: SystemRun = {
      id: 4, status: 'fail', trigger: 'schedule', created_at: '2026-12-01T09:20:00Z', duration_ms: 412, failed: 1, warnings: 1,
      checks: [check('version', 'ok', 'ok', { version: '2026.12.1' }), check('disk_space', 'warn', 'low', { free_percent: 9.5 }), check('database', 'fail', 'unreachable', { driver: 'mysql' })],
    };

    const text = reportText(run, { host: 'www.example.com', generatedAt: new Date('2026-12-01T09:30:00Z'), text: texts, locale: 'cs-CZ', formatTime: v => `T(${typeof v === 'string' ? v : v?.toISOString()})` });

    expect(text).toBe([
      'Stav systému – www.example.com',
      'Kontrola: T(2026-12-01T09:20:00Z) (automaticky), 412 ms',
      'Celkem: Chyba (chyby: 1, varování: 1)',
      '',
      '[Chyba]       Databáze - Databáze není dostupná (mysql).',
      '[Varování]    Místo na disku - Volno jen 9,5 %.',
      '[V pořádku]   Verze - Verze 2026.12.1.',
      '',
      'Staženo: T(2026-12-01T09:30:00.000Z)',
      '',
    ].join('\n'));
  });

  /**
   * @description The JSON report holds the installation, the time of the download and the run as
   *   the API sent it; the file name is safe and dated by the run.
   * @input A run; host 'www.example.com:8443'; host of only unsafe characters.
   * @output Parsed JSON equal; 'stav-systemu-www.example.com-8443-2026-12-01-1020.json'; '…-server-….txt'.
   */
  it('builds the JSON report and the file name', () => {
    const run: SystemRun = { id: 1, status: 'ok', trigger: 'manual', created_at: null, duration_ms: 1, failed: 0, warnings: 0, checks: [] };
    const generated = new Date('2026-12-01T09:30:00Z');
    expect(JSON.parse(reportJson(run, 'www.example.com', generated))).toEqual({ installation: 'www.example.com', generated_at: '2026-12-01T09:30:00.000Z', run });
    expect(reportJson(run, 'h', generated).endsWith('\n')).toBeTrue();

    const at = new Date(2026, 11, 1, 10, 20);
    expect(reportFileName('www.example.com:8443', at, 'json')).toBe('stav-systemu-www.example.com-8443-2026-12-01-1020.json');
    expect(reportFileName('::', at, 'txt')).toBe('stav-systemu-server-2026-12-01-1020.txt');
  });
});
