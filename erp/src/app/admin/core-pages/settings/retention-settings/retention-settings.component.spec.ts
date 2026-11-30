/**
 * @file retention-settings.component.spec.ts
 * @path src/app/admin/core-pages/settings/retention-settings/retention-settings.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of RetentionSettingsComponent ("Data retention" tab, VT-10): loading and
 *   its error / retry, the period options and labels, read-only mode without the update
 *   permission, saving the periods and the confirmed immediate clean-up, the link to the own
 *   retention of the security monitoring, the protected period of the audit logs (at least a
 *   year, shorter only with core-logs-delete after the number of deleted rows).
 * @dependencies
 * - src/testing/admin-test-helpers.ts (DataHandler spy, i18n / permission stubs, alert / confirm spies).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';
import { RETENTION_OPTIONS, RetentionSetting, RetentionSettingsComponent } from './retention-settings.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('RetentionSettingsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<RetentionSettingsComponent>;
  let component: RetentionSettingsComponent;

  const rows: RetentionSetting[] = [
    { data_key: 'job_applications', retention_days: 180, last_run_at: '2026-11-04T03:45:00Z', last_deleted_count: 2 },
    { data_key: 'sales_orders', retention_days: null, last_run_at: null, last_deleted_count: null },
    { data_key: 'raw_requests', retention_days: 400, last_run_at: null, last_deleted_count: null },
  ];
  const dh = () => ctx.dataHandler as any;

  /** Creates the component with the granted permissions; `answer` is the GET answer. */
  function create(granted: string[] | 'all' = 'all', answer: any = of(rows)): void {
    ctx = createAdminTestContext({ granted });
    dh().get.and.returnValue(answer);
    TestBed.configureTestingModule({ imports: [RetentionSettingsComponent], providers: ctx.providers });
    fixture = TestBed.createComponent(RetentionSettingsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  }

  /**
   * @description Loads the settings (a copy - edits never touch the answer), renders a row per
   *   kind with its last run, a select with the standard periods (plus a custom API value) and
   *   translated labels.
   * @input GET rows (180, off, custom 400).
   * @output get('core/retention_settings'); 3 rows, 3 selects; last run text; actions in the
   *   sticky card header; options: standard
   *   list, 400 added in order; labels 'option_off' / 'option_180' / '{n}' days.
   */
  it('loads and renders the settings', () => {
    create();
    expect(dh().get).toHaveBeenCalledWith('core/retention_settings');
    expect(component.settings).toEqual(rows);
    expect(component.settings[0]).not.toBe(rows[0]);
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelectorAll('.rs-row').length).toBe(3);
    expect(el.querySelectorAll('select.rs-select').length).toBe(3);
    expect(el.querySelector('.rs-row-last')!.textContent).toContain('retention-settings.last_run');
    // The actions are in the card header that sticks to the top (no floating bar at the bottom).
    expect(el.querySelector('.rs-card-header .rs-actions')).not.toBeNull();
    expect(el.querySelector('.rs-card-header')!.hasAttribute('appStickyBar')).toBeTrue();

    expect(component.optionsFor(rows[0])).toBe(RETENTION_OPTIONS);
    expect(component.optionsFor(rows[2])).toEqual([null, 30, 90, 180, 365, 400, 730, 1095, 1825, 3650]);
    ctx.i18n.getValue.and.callFake((p: string) => (p === 'retention-settings.option_days' ? '{n} days' : p));
    expect(component.periodLabel(null)).toBe('retention-settings.option_off');
    expect(component.periodLabel(180)).toBe('retention-settings.option_180');
    expect(component.periodLabel(400)).toBe('400 days');
  });

  /**
   * @description A language switch re-renders the tab at once (OnPush).
   * @input getValue returns 'EN:<path>'; translations$.next({}).
   * @output card title 'EN:retention-settings.card_title'.
   */
  it('re-renders after a language switch', () => {
    create();
    ctx.i18n.getValue.and.callFake((p: string) => `EN:${p}`);
    ctx.i18n.translations$.next({});
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.rs-card-title').textContent).toContain('EN:retention-settings.card_title');
  });

  /**
   * @description Without the update permission the periods are read-only and nothing can be
   *   saved or run; a failed load shows the error with a retry; an empty answer gives no rows.
   * @input Granted only the view permission; GET fails, then retry with null.
   * @output No select / actions, '.rs-readonly' ×3; save / purgeNow do nothing; error then retry
   *   → get twice, settings [].
   */
  it('is read-only without the update permission and handles a failed load', async () => {
    create(['core-legal-config-view']);
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('select')).toBeNull();
    expect(el.querySelector('.rs-actions')).toBeNull();
    expect(el.querySelectorAll('.rs-readonly').length).toBe(3);
    component.save();
    await component.purgeNow();
    expect(dh().put).not.toHaveBeenCalled();
    expect(dh().post).not.toHaveBeenCalled();

    TestBed.resetTestingModule();
    create('all', throwError(() => new Error('x')));
    expect(component.loadError).toBeTrue();
    expect(fixture.nativeElement.querySelector('.rs-error')).not.toBeNull();
    dh().get.and.returnValue(of(null));
    (fixture.nativeElement.querySelector('.rs-error button') as HTMLButtonElement).click();
    expect(dh().get).toHaveBeenCalledTimes(2);
    expect(component.settings).toEqual([]);
    expect(component.loadError).toBeFalse();
  });

  /**
   * @description Save sends every period, takes the answer and confirms; a second save while
   *   saving is ignored; a failure resets the flag.
   * @input job_applications → 365; save (answer echoes); save while saving; save failing.
   * @output put('core/retention_settings', { settings: [...] }) once; alert saved; the next load
   *   asks the API again (cache dropped); saving false.
   */
  it('saves the periods', () => {
    create();
    component.settings[0].retention_days = 365;
    dh().put.and.returnValue(of([{ ...rows[0], retention_days: 365 }]));
    component.save();
    expect(dh().put).toHaveBeenCalledWith('core/retention_settings', { settings: [
      { data_key: 'job_applications', retention_days: 365 },
      { data_key: 'sales_orders', retention_days: null },
      { data_key: 'raw_requests', retention_days: 400 },
    ] });
    expect(component.settings).toEqual([{ ...rows[0], retention_days: 365 }]);
    expect(ctx.alert.open).toHaveBeenCalledWith('retention-settings.saved_title', 'retention-settings.saved_message', 'success');
    // The saved values are read again on the next visit (the cache was dropped).
    component.load();
    expect(dh().get).toHaveBeenCalledTimes(2);

    component.saving = true;
    component.save();
    expect(dh().put).toHaveBeenCalledTimes(1);
    component.saving = false;
    dh().put.and.returnValue(throwError(() => new Error('x')));
    component.save();
    expect(component.saving).toBeFalse();
  });

  /**
   * @description "Run now" asks first; on confirm it posts, shows the total deleted count and
   *   takes the new settings; cancelled / busy does nothing; a failure resets the flag.
   * @input confirm false; confirm true with deleted {a: 2, b: null, c: 3}; busy; failure; answer null.
   * @output no post; post('core/retention_settings/purge', {}); alert count 5; settings replaced;
   *   purging false; with null answer count 0 and the old settings kept.
   */
  it('runs the clean-up after a confirmation', async () => {
    create();
    ctx.i18n.getValue.and.callFake((p: string) => (p === 'retention-settings.purge_done_message' ? '{count} deleted' : p));
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.purgeNow();
    expect(dh().post).not.toHaveBeenCalled();

    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    dh().post.and.returnValue(of({ deleted: { a: 2, b: null, c: 3 }, settings: [rows[1]] }));
    await component.purgeNow();
    expect(ctx.confirm.open).toHaveBeenCalledWith('retention-settings.purge_confirm_title', 'retention-settings.purge_confirm_message');
    expect(dh().post).toHaveBeenCalledWith('core/retention_settings/purge', {});
    expect(ctx.alert.open).toHaveBeenCalledWith('retention-settings.purge_done_title', '5 deleted', 'success');
    expect(component.settings).toEqual([rows[1]]);
    expect(component.purging).toBeFalse();

    component.purging = true;
    await component.purgeNow();
    expect(dh().post).toHaveBeenCalledTimes(1);
    component.purging = false;

    dh().post.and.returnValue(throwError(() => new Error('x')));
    await component.purgeNow();
    expect(component.purging).toBeFalse();

    dh().post.and.returnValue(of(null));
    await component.purgeNow();
    expect(ctx.alert.open).toHaveBeenCalledWith('retention-settings.purge_done_title', '0 deleted', 'success');
    expect(component.settings).toEqual([rows[1]]);
  });

  /**
   * @description A clean-up with a failed kind of data shows a warning with the names of the
   *   failed kinds (label, else the key) and the count of the rest.
   * @input confirm true; answer deleted {cookie_consents: 4, raw_requests: null}, failed
   *   ['raw_requests', 'expired_portal_sessions'].
   * @output alert warning 'retention-settings.purge_failed_title', "Raw requests, expired_portal_sessions / 4".
   */
  it('reports the kinds of data whose clean-up failed', async () => {
    create();
    ctx.i18n.getValue.and.callFake((p: string) =>
      p === 'retention-settings.purge_failed_message' ? '{keys} / {count}'
        : p === 'retention-settings.key_raw_requests' ? 'Raw requests' : p);
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    dh().post.and.returnValue(of({ deleted: { cookie_consents: 4, raw_requests: null }, failed: ['raw_requests', 'expired_portal_sessions'], settings: rows }));
    await component.purgeNow();
    expect(ctx.alert.open).toHaveBeenCalledWith('retention-settings.purge_failed_title', 'Raw requests, expired_portal_sessions / 4', 'warning');
  });

  /**
   * @description The settings are cached (switching the tabs of the settings or leaving the page
   *   and coming back makes no request) and served as a copy - edits never change the cache.
   * @input load twice; edit a period; a new component (same session).
   * @output one GET; the new component shows the original 180.
   */
  it('keeps the settings in the cache between visits', () => {
    create();
    component.settings[0].retention_days = 30;
    component.load();
    fixture.destroy();
    const again = TestBed.createComponent(RetentionSettingsComponent);
    again.detectChanges();
    expect(dh().get).toHaveBeenCalledTimes(1);
    expect(again.componentInstance.settings[0].retention_days).toBe(180);
  });

  /**
   * @description The security monitoring keeps its records for its own period - an account that
   *   sees it gets a link to its Overview tab; others do not.
   * @input granted core-legal-config-view + core-security-view; then only core-legal-config-view.
   * @output a link to /admin/core/security-events?tab=overview; then none.
   */
  it('links the retention of the security monitoring', () => {
    create(['core-legal-config-view', 'core-security-view']);
    fixture.detectChanges();
    const link = () => (fixture.nativeElement as HTMLElement).querySelector('a.rs-link');
    expect(link()?.getAttribute('href')).toBe('/admin/core/security-events?tab=overview');
    expect(link()?.textContent).toContain('retention-settings.security_link');
    fixture.destroy();
    TestBed.resetTestingModule();
    create(['core-legal-config-view']);
    fixture.detectChanges();
    expect(link()).toBeNull();
  });

  /** Rows with the audit logs (730 days). */
  const withLogs: RetentionSetting[] = [...rows, { data_key: 'audit_logs', retention_days: 730, last_run_at: null, last_deleted_count: null }];

  /**
   * @description The audit logs are kept at least a year and never switched off; an account
   *   without core-logs-delete is offered only the stored period and longer, with a hint.
   * @input editor without core-logs-delete; then with it.
   * @output options 730…3650 + hint logs_locked_hint; then 365…3650; never null.
   */
  it('protects the period of the audit logs', () => {
    create(['core-legal-config-view', 'core-legal-config-update'], of(withLogs));
    const logs = component.settings[3];
    expect(component.optionsFor(logs)).toEqual([730, 1095, 1825, 3650]);
    expect(component.isLogsLocked(logs)).toBeTrue();
    expect(fixture.nativeElement.textContent).toContain('retention-settings.logs_locked_hint');
    fixture.destroy();
    TestBed.resetTestingModule();

    create(['core-legal-config-view', 'core-legal-config-update', 'core-logs-delete'], of(withLogs));
    expect(component.optionsFor(component.settings[3])).toEqual([365, 730, 1095, 1825, 3650]);
    expect(component.isLogsLocked(component.settings[3])).toBeFalse();
    expect(component.optionsFor(component.settings[0])).toContain(null);
  });

  /**
   * @description A shorter period of the audit logs first says how many log rows go and saves only
   *   after the confirmation (the API then asks for the password); a failed count saves nothing; a
   *   longer period saves at once.
   * @input stored 730 → 365: impact {deleted_count 1234}, confirm false, then true; impact failing;
   *   1095.
   * @output get impact?retention_days=365; confirm logs_shorten_title with the count; one PUT; none
   *   after the failure; 1095 without the count.
   */
  it('asks before a shorter period of the audit logs', async () => {
    create('all', of(withLogs));
    ctx.i18n.getValue.and.callFake((p: string) => p === 'retention-settings.logs_shorten_message' ? '{count}/{days}' : p);
    ctx.i18n.getDateLocale.and.returnValue('en-US');
    dh().get.and.callFake((url: string) => url.startsWith('core/retention_settings/impact') ? of({ retention_days: 365, deleted_count: 1234 }) : of(withLogs));
    dh().put.and.returnValue(of(withLogs.map(r => r.data_key === 'audit_logs' ? { ...r, retention_days: 365 } : r)));
    component.settings[3].retention_days = 365;

    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.save();
    expect(dh().get).toHaveBeenCalledWith('core/retention_settings/impact?retention_days=365');
    expect(ctx.confirm.open).toHaveBeenCalledWith('retention-settings.logs_shorten_title', '1,234/365', { confirm: 'retention-settings.logs_shorten_confirm' });
    expect(dh().put).not.toHaveBeenCalled();

    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    await component.save();
    expect(dh().put).toHaveBeenCalledTimes(1);

    component.settings[3].retention_days = 365;
    (component as any).stored = { audit_logs: 730 };
    dh().get.and.returnValue(throwError(() => new Error('x')));
    await component.save();
    expect(dh().put).toHaveBeenCalledTimes(1);

    dh().get.calls.reset();
    component.settings[3].retention_days = 1095;
    await component.save();
    expect(dh().get).not.toHaveBeenCalled();
    expect(dh().put).toHaveBeenCalledTimes(2);
  });

  /**
   * @description The immediate clean-up names the audit log rows it deletes (by the stored period).
   * @input impact {retention_days 730, deleted_count 12}; confirm false.
   * @output confirm message purge_confirm_message + ' ' + the note with 12 / 730.
   */
  it('names the log rows the immediate clean-up deletes', async () => {
    create('all', of(withLogs));
    ctx.i18n.getValue.and.callFake((p: string) => p === 'retention-settings.purge_confirm_logs' ? '{count}/{days}' : p);
    ctx.i18n.getDateLocale.and.returnValue('en-US');
    dh().get.and.returnValue(of({ retention_days: 730, deleted_count: 12 }));
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.purgeNow();
    expect(dh().get).toHaveBeenCalledWith('core/retention_settings/impact');
    expect(ctx.confirm.open).toHaveBeenCalledWith('retention-settings.purge_confirm_title', 'retention-settings.purge_confirm_message 12/730');
  });
});
