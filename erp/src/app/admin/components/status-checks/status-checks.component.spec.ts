/**
 * @file status-checks.component.spec.ts
 * @path src/app/admin/components/status-checks/status-checks.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of StatusChecksComponent: the results of a run problems first with the
 *   badge, the name, the sentence and the limits; without thresholds no limits; a check unknown to
 *   this version falls back to its key and the generic sentence; without texts the states show
 *   their codes; the checks that do not apply only named in one line.
 * @dependencies src/testing/admin-test-helpers.ts (i18n stub).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';

import { StatusChecksComponent } from './status-checks.component';
import { SystemCheckResult } from '../../core-pages/system-status/system-status.models';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('StatusChecksComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<StatusChecksComponent>;
  let el: HTMLElement;

  const texts: Record<string, string> = {
    'system-status.check_database': 'Databáze', 'system-status.result_database_unreachable': 'Nedostupná ({driver}).',
    'system-status.limit_database': 'Varování nad {database_warn_ms} ms', 'system-status.status_fail': 'Chyba',
    'system-status.result_unknown': 'Výsledek: {code}.',
  };
  const checks: SystemCheckResult[] = [
    { key: 'version', status: 'ok', code: 'ok', values: { version: '2026.12.1' } },
    { key: 'database', status: 'fail', code: 'unreachable', values: { driver: 'mysql' } },
    { key: 'brand_new', status: 'warn', code: 'odd', values: [] },
  ];
  /** Renders the list. */
  const render = (thresholds: Record<string, number> | null) => {
    fixture.componentRef.setInput('checks', checks);
    fixture.componentRef.setInput('thresholds', thresholds);
    fixture.detectChanges();
    el = fixture.nativeElement;
  };

  beforeEach(async () => {
    ctx = createAdminTestContext({ granted: 'all' });
    ctx.i18n.getValue.and.callFake((path: string) => texts[path] ?? 'Cannot load text');
    await TestBed.configureTestingModule({ imports: [StatusChecksComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(StatusChecksComponent);
  });

  afterEach(() => fixture.destroy());

  /**
   * @description Problems first; the failing database with its badge, name, sentence and limit;
   *   an unknown check with its key as the name and the generic sentence; no limit line without a
   *   limit text.
   * @input database fail, brand_new warn, version ok; thresholds database_warn_ms 200.
   * @output order fail, warn, ok; 'Chyba', 'Databáze', 'Nedostupná (mysql).', 'Varování nad 200 ms';
   *   brand_new: its key as the name, 'Výsledek: odd.'.
   */
  it('lists the results problems first', () => {
    render({ database_warn_ms: 200 });

    const rows = Array.from(el.querySelectorAll('.ss-check'));
    expect(rows.map(row => row.className.match(/ss-check--(\w+)/)![1])).toEqual(['fail', 'warn', 'ok']);
    expect(rows[0].querySelector('.ss-badge')!.textContent!.trim()).toBe('Chyba');
    expect(rows[0].querySelector('.ss-check-name')!.textContent!.trim()).toBe('Databáze');
    expect(rows[0].querySelector('.ss-check-result span')!.textContent!.trim()).toBe('Nedostupná (mysql).');
    expect(rows[0].querySelector('.ss-check-limit')!.textContent!.trim()).toBe('Varování nad 200 ms');
    expect(rows[1].querySelector('.ss-check-name')!.textContent!.trim()).toBe('brand_new');
    expect(rows[1].querySelector('.ss-check-result span')!.textContent!.trim()).toBe('Výsledek: odd.');
    expect(rows[2].querySelector('.ss-check-limit')).toBeNull();
  });

  /**
   * @description The checks that do not apply are no rows - one muted line names them (in their
   *   order); without such checks no line.
   * @input The 3 checks + skip certificate + skip report (no text: its key).
   * @output 3 rows; '.ss-checks-skipped' 'Netýká se: HTTPS certifikát, report'; the 3 checks alone: no line.
   */
  it('names the checks that do not apply in one line', () => {
    texts['system-status.status_skip'] = 'Netýká se';
    texts['system-status.check_certificate'] = 'HTTPS certifikát';
    fixture.componentRef.setInput('checks', [...checks, { key: 'certificate', status: 'skip', code: 'not_https', values: [] }, { key: 'report', status: 'skip', code: 'not_configured', values: [] }]);
    fixture.detectChanges();
    el = fixture.nativeElement;
    expect(el.querySelectorAll('.ss-check').length).toBe(3);
    expect(el.querySelector('.ss-checks-skipped')!.textContent!.trim()).toBe('Netýká se: HTTPS certifikát, report');

    render(null);
    expect(el.querySelector('.ss-checks-skipped')).toBeNull();
  });

  /**
   * @description Without thresholds there are no limits; without texts the states show their codes.
   * @input thresholds null; then every text missing.
   * @output no .ss-check-limit; badge 'fail'.
   */
  it('works without thresholds and texts', () => {
    render(null);
    expect(el.querySelector('.ss-check-limit')).toBeNull();

    ctx.i18n.getValue.and.returnValue('Cannot load text');
    fixture.componentRef.setInput('checks', [...checks]);
    fixture.detectChanges();
    expect(el.querySelector('.ss-badge')!.textContent!.trim()).toBe('fail');
  });
});
