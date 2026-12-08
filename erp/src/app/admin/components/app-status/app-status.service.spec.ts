/**
 * @file app-status.service.spec.ts
 * @path src/app/admin/components/app-status/app-status.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AppStatusService: one shared load of `core/apps/status` (reused for
 *   30 s, forced on demand), the failed state, the switch permission from the manifest and the
 *   switch request to the endpoint of the application with the written, saved or default
 *   maintenance text, the quiet poll (no loading, no dialog, stale answers ignored), the colour
 *   and text of a state.
 * @dependencies src/testing/admin-test-helpers.ts (DataHandler spy, permission stub).
 */

import { TestBed } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';

import { AppStatus, AppStatusService } from './app-status.service';
import { appById } from '../../../apps/apps.registry';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';
import { requiresApps } from '../../../../testing/requires-apps';

describe('AppStatusService', () => {
  let ctx: AdminTestContext;
  let service: AppStatusService;
  const web: AppStatus = { id: 'web', health: 'ok', active: true, maintenance_message: 'Saved text', diagnostics: null, checked_at: 'x' };
  /** @description Every request of the states (load and poll - both in the background). */
  const get = () => (ctx.dataHandler as any).getInBackground as jasmine.Spy;

  beforeEach(() => {
    ctx = createAdminTestContext({ granted: [] });
    TestBed.configureTestingModule({ providers: ctx.providers });
    get().and.returnValue(of([web]));
    service = TestBed.inject(AppStatusService);
  });

  /**
   * @description The first load asks the API in the background (no loading overlay, no error
   *   dialog - not DataHandler.get); a second one within 30 s reuses the answer, a forced one asks
   *   again; a failure sets `failed` and keeps the last states; a non-list answer = no states.
   * @input load(); load(); load(true); failing load(true).
   * @output 1, 1, 2 background requests, no DataHandler.get; statusOf('web') = web; failed true,
   *   statuses kept; loading false; then an answer {} → [].
   */
  it('loads once and reloads on demand', () => {
    service.load();
    service.load();
    expect(get().calls.count()).toBe(1);
    expect(get()).toHaveBeenCalledWith('core/apps/status');
    expect((ctx.dataHandler as any).get).not.toHaveBeenCalled();
    expect(service.statusOf('web')).toEqual(web);
    expect(service.statusOf('nope')).toBeUndefined();
    service.load(true);
    expect(get().calls.count()).toBe(2);

    get().and.returnValue(throwError(() => new Error('down')));
    service.load(true);
    expect(service.failed()).toBeTrue();
    expect(service.statuses()).toEqual([web]);
    expect(service.loading()).toBeFalse();

    get().and.returnValue(of({}));
    service.load(true);
    expect(service.statuses()).toEqual([]);
  });

  /**
   * @description poll() asks quietly (getInBackground - no error dialog) without the loading state; a
   *   failure sets `failed`, the next success clears it; an answer overtaken by a newer request
   *   is ignored; no poll while a load runs.
   * @input poll() ok; poll() failing; poll() ok; a slow poll overtaken by load(true); poll() during a load.
   * @output loading never true; statuses / failed as described; the slow answer not applied; skipped poll.
   */
  it('polls quietly and ignores stale answers', () => {
    const quiet = (ctx.dataHandler as any).getInBackground as jasmine.Spy;
    quiet.and.returnValue(of([web]));
    service.poll();
    expect(quiet).toHaveBeenCalledWith('core/apps/status');
    expect(service.statusOf('web')).toEqual(web);
    expect(service.loading()).toBeFalse();

    quiet.and.returnValue(throwError(() => new Error('down')));
    service.poll();
    expect(service.failed()).toBeTrue();
    quiet.and.returnValue(of([web]));
    service.poll();
    expect(service.failed()).toBeFalse();

    const slow = new Subject<AppStatus[]>();
    quiet.and.returnValue(slow);
    service.poll();
    const fresh = { ...web, health: 'warning' as const };
    get().and.returnValue(of([fresh]));
    service.load(true);
    slow.next([web]);
    slow.complete();
    expect(service.statusOf('web')).toEqual(fresh);

    const running = new Subject<AppStatus[]>();
    get().and.returnValue(running);
    service.load(true);
    quiet.calls.reset();
    service.poll();
    expect(quiet).not.toHaveBeenCalled();
    running.complete();
  });

  /**
   * @description Switching needs the maintenance permission of the application's manifest.
   * @input No permission; web-set-maintenance-mode; unknown application.
   * @output false; true; false.
   */
  it('knows who may switch an application', () => {
    requiresApps('web');
    expect(service.canSwitch('web')).toBeFalse();
    ctx.permissions.granted = new Set(['web-set-maintenance-mode']);
    expect(service.canSwitch('web')).toBeTrue();
    expect(service.canSwitch('nope')).toBeFalse();
  });

  /**
   * @description The switch goes to the application endpoint with its field names, the saved
   *   text (else the default) and the password; the state changes at once and is reloaded.
   * @input statuses [web saved text]; setActive(web, false, 'pw', 'Default'); without a saved text.
   * @output PUT web/settings {is_web_active: false, web_maintenance_message: 'Saved text',
   *   confirm_password: 'pw'}; web offline; status reloaded; then 'Default'.
   */
  it('switches an application through its endpoint', () => {
    requiresApps('web');
    (ctx.dataHandler as any).put.and.returnValue(of({}));
    service.load();
    get().and.returnValue(of([{ ...web, active: false, health: 'offline', maintenance_message: null }]));

    service.setActive(appById('web')!, false, 'pw', 'Default').subscribe();
    expect((ctx.dataHandler as any).put).toHaveBeenCalledWith('web/settings', {
      is_web_active: false, web_maintenance_message: 'Saved text', confirm_password: 'pw',
    });
    expect(get().calls.count()).toBe(2);
    expect(service.statusOf('web')!.health).toBe('offline');

    service.setActive(appById('web')!, true, 'pw', 'Default').subscribe();
    expect((ctx.dataHandler as any).put.calls.mostRecent().args[1].web_maintenance_message).toBe('Default');
  });
  /**
   * @description A text written in the dialog (an application whose page shows it) is saved
   *   trimmed, a blank one as none (the page shows its translated default); the local state
   *   carries it at once. Without a written text the saved one is kept.
   * @input setActive(web, false, 'pw', 'Default', '  Inventory  '); with '   '; without a text.
   * @output 'Inventory' (also in statusOf before the reload); null; the saved 'Saved text'.
   */
  it('saves the maintenance text written in the dialog', () => {
    requiresApps('web');
    (ctx.dataHandler as any).put.and.returnValue(of({}));
    service.load();
    get().and.returnValue(new Subject());
    const sent = () => (ctx.dataHandler as any).put.calls.mostRecent().args[1].web_maintenance_message;

    service.setActive(appById('web')!, false, 'pw', 'Default', '  Inventory  ').subscribe();
    expect(sent()).toBe('Inventory');
    expect(service.statusOf('web')!.maintenance_message).toBe('Inventory');

    service.setActive(appById('web')!, false, 'pw', 'Default', '   ').subscribe();
    expect(sent()).toBeNull();

    service.statuses.set([web]);
    service.setActive(appById('web')!, false, 'pw', 'Default').subscribe();
    expect(sent()).toBe('Saved text');
  });

  /**
   * @description Colour and text of a state: switched on (with / without errors), admin only (no
   *   public part: grey when quiet, amber with errors), maintenance, unreadable, loading.
   * @input ok+true, warning+true, ok+null, warning+null, offline+false, error+null, undefined.
   * @output tones ok, warning, neutral, warning, offline, error, unknown; keys state_on,
   *   state_on_errors, state_admin, state_admin_errors, state_maintenance, state_error, state_unknown.
   */
  it('names the colour and the text of a state', () => {
    const st = (health: AppStatus['health'], active: boolean | null): AppStatus => ({ ...web, health, active });
    const cases = [st('ok', true), st('warning', true), st('ok', null), st('warning', null), st('offline', false), st('error', null), undefined];
    expect(cases.map(c => service.toneOf(c))).toEqual(['ok', 'warning', 'neutral', 'warning', 'offline', 'error', 'unknown']);
    expect(cases.map(c => service.labelKeyOf(c))).toEqual([
      'state_on', 'state_on_errors', 'state_admin', 'state_admin_errors', 'state_maintenance', 'state_error', 'state_unknown',
    ]);
  });

  /**
   * @description Instant updates (backlog B-02, audit R-13): a switch made by a colleague
   *   (core.apps.changed) or a re-connection refreshes the loaded states quietly - on every page
   *   that shows them; nothing before the first load; a resync 'visible' does nothing; a signal
   *   while a request runs polls once more when it ends (R-06), after a load as after a poll.
   * @input signal before any load; load(); signal; resync 'visible'; resync; a pending poll +
   *   two signals; answer; a pending load + a signal; answer.
   * @output no request; after the load: one quiet request for the signal; none for 'visible'; one
   *   for the resync; one more (not two) after the pending poll; the forced load, then one quiet
   *   request after it.
   */
  it('follows the signals of the applications', () => {
    const quiet = (ctx.dataHandler as any).getInBackground as jasmine.Spy;
    quiet.and.returnValue(of([web]));
    ctx.realtime.emit('core.apps.changed');
    expect(quiet).not.toHaveBeenCalled();

    service.load();
    // the load runs in the background too - count only the refreshes after it
    quiet.calls.reset();
    ctx.realtime.emit('core.apps.changed');
    expect(quiet).toHaveBeenCalledTimes(1);
    ctx.realtime.resync('visible');
    expect(quiet).toHaveBeenCalledTimes(1);
    ctx.realtime.resync();
    expect(quiet).toHaveBeenCalledTimes(2);

    const pending = new Subject<AppStatus[]>();
    quiet.and.returnValue(pending);
    service.poll();
    expect(quiet).toHaveBeenCalledTimes(3);
    ctx.realtime.emit('core.apps.changed');
    ctx.realtime.emit('core.apps.changed');
    expect(quiet).toHaveBeenCalledTimes(3);
    quiet.and.returnValue(of([web]));
    pending.next([web]);
    pending.complete();
    expect(quiet).toHaveBeenCalledTimes(4);

    const loading = new Subject<AppStatus[]>();
    get().and.returnValue(loading);
    service.load(true);
    expect(quiet).toHaveBeenCalledTimes(5);
    ctx.realtime.emit('core.apps.changed');
    expect(quiet).toHaveBeenCalledTimes(5);
    loading.next([web]);
    loading.complete();
    expect(quiet).toHaveBeenCalledTimes(6);
  });
});
