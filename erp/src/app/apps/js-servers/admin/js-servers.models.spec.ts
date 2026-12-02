/**
 * @file js-servers.models.spec.ts
 * @path src/app/apps/js-servers/admin/js-servers.models.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the helpers of JS Servery: problems first, the counts of the states,
 *   the history for the shared grid, the SSH commands, the age in minutes and the domain rule.
 * @dependencies js-servers.models.
 */

import { DOMAIN_PATTERN, JsServer, ageText, asciiDomain, minutesSince, reportToCommand, sortServers, sshCommands, stateCounts, toGridHistory } from './js-servers.models';

describe('js-servers.models', () => {
  const server = (id: number, name: string, state: JsServer['state']): JsServer => ({
    id, name, domain: `${id}.cz`, report_id: 'srv_x', is_blocked: state === 'blocked', state, secret_rotated_at: null,
    last_report_at: null, last_status: null, last_version: null, last_failed: 0, last_warnings: 0, created_at: null, updated_at: null,
  });

  /**
   * @description Problems first (fail, silent, warn, never, ok, blocked), then by name, then id;
   *   the counts of every state (also 0); the input is not changed.
   * @input ok B, blocked A, fail C, silent D, warn E, never F, ok A (id 9), ok A (id 1).
   * @output fail C, silent D, warn E, never F, ok A#1, ok A#9, ok B, blocked A; counts ok 3, fail 1 …
   */
  it('puts the problems first and counts the states', () => {
    const servers = [server(2, 'B', 'ok'), server(3, 'A', 'blocked'), server(4, 'C', 'fail'), server(5, 'D', 'silent'),
      server(6, 'E', 'warn'), server(7, 'F', 'never'), server(9, 'A', 'ok'), server(1, 'A', 'ok')];

    expect(sortServers(servers).map(s => `${s.state} ${s.name}#${s.id}`))
      .toEqual(['fail C#4', 'silent D#5', 'warn E#6', 'never F#7', 'ok A#1', 'ok A#9', 'ok B#2', 'blocked A#3']);
    expect(servers[0].name).toBe('B');
    expect(stateCounts(servers)).toEqual({ fail: 1, silent: 1, warn: 1, never: 1, ok: 3, blocked: 1 });
    expect(stateCounts([])).toEqual({ fail: 0, silent: 0, warn: 0, never: 0, ok: 0, blocked: 0 });
  });

  /**
   * @description The history in the shape of the grid, the SSH commands, the age in whole
   *   minutes (never negative, null without a time) and the domain rule of the API.
   * @input An hour with report 7; firma.cz; 90 s ago, in the future, null; domains; ages 0, 59,
   *   60, 1439, 1440 minutes.
   * @output run_id 7; two lines; the report-to command; 1, 0, null; valid / invalid as the API; ago_now, 59 min, 1 h,
   *   23 h, 1 d.
   */
  it('has the small helpers', () => {
    expect(toGridHistory([{ hour: '2026-12-01T14:00:00Z', status: 'fail', runs: 3, report_id: 7 }]))
      .toEqual([{ hour: '2026-12-01T14:00:00Z', status: 'fail', runs: 3, run_id: 7 }]);
    expect(sshCommands('firma.cz')).toBe('ssh deploy@firma.cz\ncd /srv/app && ./deploy.sh status');
    expect(reportToCommand('firma.cz')).toBe('ssh -t deploy@firma.cz /srv/app/deploy.sh report-to');
    const now = Date.now();
    expect(minutesSince(new Date(now - 90_000).toISOString(), now)).toBe(1);
    expect(minutesSince(new Date(now + 90_000).toISOString(), now)).toBe(0);
    expect(minutesSince(null, now)).toBeNull();
    expect([0, 59, 60, 1439, 1440].map(ageText)).toEqual([
      { key: 'ago_now', values: {} }, { key: 'ago_minutes', values: { minutes: 59 } }, { key: 'ago_hours', values: { hours: 1 } },
      { key: 'ago_hours', values: { hours: 23 } }, { key: 'ago_days', values: { days: 1 } },
    ]);
    for (const valid of ['firma.cz', 'www.jonclsolutions.com', 'xn--hkyrky-ptac70bc.cz']) expect(DOMAIN_PATTERN.test(valid)).withContext(valid).toBeTrue();
    for (const invalid of ['localhost', 'https://x.cz', 'x.cz:443', '1.2.3.4', '-a.cz', 'a..cz', 'X.CZ']) expect(DOMAIN_PATTERN.test(invalid)).withContext(invalid).toBeFalse();
  });

  /**
   * @description A silent hour of the API (no report, report_id null) stays silent in the grid; a
   *   domain is lower-cased and one with diacritics turned into its ASCII form - what is no host
   *   name is left as typed (DOMAIN_PATTERN refuses it), an empty one stays empty.
   * @input A silent hour; ' Firma.CZ ', 'pekárna.cz', 'Pekárna.CZ', 'https://pekárna.cz', 'pek árna.cz',
   *   'á..cz', 'pek%árna.cz' (the parser refuses it), ''.
   * @output status silent, run_id null; 'firma.cz', 'xn--pekrna-rta.cz' ×2 (valid), the URL and the
   *   spaced one unchanged (invalid), 'á..cz' invalid, the refused one as typed, ''.
   */
  it('keeps silent hours and converts domains', () => {
    expect(toGridHistory([{ hour: '2026-12-01T14:00:00Z', status: 'silent', runs: 0, report_id: null }]))
      .toEqual([{ hour: '2026-12-01T14:00:00Z', status: 'silent', runs: 0, run_id: null }]);
    expect(asciiDomain(' Firma.CZ ')).toBe('firma.cz');
    expect(asciiDomain('pekárna.cz')).toBe('xn--pekrna-rta.cz');
    expect(asciiDomain('Pekárna.CZ')).toBe('xn--pekrna-rta.cz');
    expect(DOMAIN_PATTERN.test(asciiDomain('pekárna.cz'))).toBeTrue();
    expect(asciiDomain('https://pekárna.cz')).toBe('https://pekárna.cz');
    expect(asciiDomain('pek árna.cz')).toBe('pek árna.cz');
    expect(DOMAIN_PATTERN.test(asciiDomain('á..cz'))).toBeFalse();
    expect(asciiDomain('pek%árna.cz')).toBe('pek%árna.cz');
    expect(asciiDomain('')).toBe('');
  });
});
