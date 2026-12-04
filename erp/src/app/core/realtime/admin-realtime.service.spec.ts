/**
 * @file admin-realtime.service.spec.ts
 * @path src/app/core/realtime/admin-realtime.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AdminRealtimeService: the endpoints of the admin, the reactions to
 *   an ended session, changed permissions and a re-connection (version check).
 * @dependencies AdminRealtimeService, fake client factory, stubs of DataHandler / AuthService /
 *   AuthGuard / Router / NewVersionService
 */

import { TestBed, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { DOCUMENT } from '@angular/common';
import { RedirectCommand, Router, UrlTree } from '@angular/router';
import { of, throwError } from 'rxjs';
import { AdminRealtimeService, RECONNECT_SPREAD_MS } from './admin-realtime.service';
import { REALTIME_CLIENT_FACTORY, RealtimeClient, RealtimeClientOptions } from './realtime-connection';
import { DataHandler } from '../services/data-handler.service';
import { AuthService } from '../auth/auth.service';
import { AuthGuard } from '../auth/guards/auth.guard';
import { NewVersionService } from '../../admin/components/releases/new-version.service';

describe('AdminRealtimeService', () => {
  let service: AdminRealtimeService;
  let dataHandler: { getQuietly: jasmine.Spy; postQuietly: jasmine.Spy };
  let auth: { refreshAccessToken: jasmine.Spy; openLoginPage: jasmine.Spy };
  let guard: { recheckCurrent: jasmine.Spy };
  let router: { navigateByUrl: jasmine.Spy };
  let newVersion: { check: jasmine.Spy };
  let handlers: Map<string, (data?: unknown) => void>;
  let options: RealtimeClientOptions;
  let client: RealtimeClient & { disconnect: jasmine.Spy };
  let doc: { hidden: boolean; visibility: (() => void) | null };

  beforeEach(() => {
    handlers = new Map();
    client = {
      connection: { bind: () => {} },
      subscribe: () => ({ bind: (event: string, cb: (data?: unknown) => void) => handlers.set(event, cb) }),
      disconnect: jasmine.createSpy('disconnect'),
    };
    dataHandler = {
      getQuietly: jasmine.createSpy('getQuietly').and.returnValue(of({ enabled: true, key: 'k', path: '/realtime', channel: 'private-admin.x' })),
      postQuietly: jasmine.createSpy('postQuietly').and.returnValue(of({ auth: 'k:s' })),
    };
    auth = { refreshAccessToken: jasmine.createSpy('refreshAccessToken').and.returnValue(of({})), openLoginPage: jasmine.createSpy('openLoginPage') };
    guard = { recheckCurrent: jasmine.createSpy('recheckCurrent').and.returnValue(null) };
    router = { navigateByUrl: jasmine.createSpy('navigateByUrl') };
    newVersion = { check: jasmine.createSpy('check') };
    doc = { hidden: false, visibility: null };
    TestBed.configureTestingModule({
      providers: [
        { provide: DataHandler, useValue: dataHandler },
        { provide: AuthService, useValue: auth },
        { provide: AuthGuard, useValue: guard },
        { provide: Router, useValue: router },
        { provide: NewVersionService, useValue: newVersion },
        { provide: DOCUMENT, useValue: {
          get hidden() { return doc.hidden; },
          location: { protocol: 'https:', hostname: 'a.cz', port: '' },
          addEventListener: (_event: string, cb: () => void) => (doc.visibility = cb),
          removeEventListener: () => (doc.visibility = null),
        } },
        { provide: REALTIME_CLIENT_FACTORY, useValue: (_key: string, opts: RealtimeClientOptions) => { options = opts; return Promise.resolve(client); } },
      ],
    });
    service = TestBed.inject(AdminRealtimeService);
  });

  afterEach(() => service.stop());

  /** A signal of the channel. */
  const signal = (type: string) => handlers.get('signal')!({ v: 1, type, ids: {} });

  /**
   * @description The admin asks `realtime` for its connection and `realtime/auth` for the
   *   authorization; the subscription makes it connected; start() twice connects once.
   * @input start() twice; customHandler of socket 1.2; subscription succeeded.
   * @output getQuietly('realtime') once; postQuietly('realtime/auth', {socket_id, channel_name});
   *   connected() true, state$ connected.
   */
  it('connects the session through the admin endpoints', fakeAsync(() => {
    service.start();
    service.start();
    flushMicrotasks();
    expect(dataHandler.getQuietly).toHaveBeenCalledOnceWith('realtime');
    options.channelAuthorization.customHandler({ socketId: '1.2', channelName: 'private-admin.x' }, () => {});
    expect(dataHandler.postQuietly).toHaveBeenCalledOnceWith('realtime/auth', { socket_id: '1.2', channel_name: 'private-admin.x' });
    handlers.get('pusher:subscription_succeeded')!();
    expect(service.connected()).toBeTrue();
    let state = '';
    service.state$.subscribe(s => (state = s));
    expect(state).toBe('connected');
    const seen: string[] = [];
    service.on('core.apps.changed').subscribe(s => seen.push(s.type));
    signal('core.apps.changed');
    expect(seen).toEqual(['core.apps.changed']);
  }));

  /**
   * @description An ended session is checked at once: a refused refresh opens the login page
   *   saying why ('ended' - R-08) and stops listening; a session that is still valid (a newer
   *   session of this browser) stays and connects again with its own channel (R-11).
   * @input auth.session.ended with a refresh that fails; again with a refresh that succeeds.
   * @output openLoginPage('ended') once + disconnected; for the valid session no login, the old
   *   client disconnected and the configuration asked again.
   */
  it('signs out a session that ended elsewhere', fakeAsync(() => {
    service.start();
    flushMicrotasks();
    auth.refreshAccessToken.and.returnValue(throwError(() => new Error('401')));
    signal('auth.session.ended');
    expect(auth.openLoginPage).toHaveBeenCalledOnceWith('ended');
    expect(client.disconnect).toHaveBeenCalled();

    service.start();
    flushMicrotasks();
    client.disconnect.calls.reset();
    dataHandler.getQuietly.calls.reset();
    auth.refreshAccessToken.and.returnValue(of({}));
    signal('auth.session.ended');
    flushMicrotasks();
    expect(auth.openLoginPage).toHaveBeenCalledTimes(1);
    expect(client.disconnect).toHaveBeenCalled();
    expect(dataHandler.getQuietly).toHaveBeenCalledOnceWith('realtime');
  }));

  /**
   * @description Changed permissions reload the session and check the open page again: still
   *   allowed - stays; refused - goes where the guard says (403 page with state, or a URL tree);
   *   a failed refresh opens the login page.
   * @input auth.permissions.changed with recheckCurrent() null; RedirectCommand; UrlTree; a
   *   failing refresh.
   * @output no navigation; navigateByUrl(redirectTo, options); navigateByUrl(tree); openLoginPage.
   */
  it('follows changed permissions', fakeAsync(() => {
    service.start();
    flushMicrotasks();
    signal('auth.permissions.changed');
    expect(auth.refreshAccessToken).toHaveBeenCalledTimes(1);
    expect(router.navigateByUrl).not.toHaveBeenCalled();

    const tree = {} as UrlTree;
    guard.recheckCurrent.and.returnValue(new RedirectCommand(tree, { state: { deniedUrl: '/admin/x' } }));
    signal('auth.permissions.changed');
    expect(router.navigateByUrl).toHaveBeenCalledWith(tree, { state: { deniedUrl: '/admin/x' } });

    guard.recheckCurrent.and.returnValue(tree);
    signal('auth.permissions.changed');
    expect(router.navigateByUrl).toHaveBeenCalledWith(tree);

    auth.refreshAccessToken.and.returnValue(throwError(() => new Error('401')));
    signal('auth.permissions.changed');
    expect(auth.openLoginPage).toHaveBeenCalledWith('ended');
  }));

  /**
   * @description A re-connection (e.g. after a deployment) checks the version of the frontend and
   *   reloads the permissions - a signal of changed permissions may have been missed meanwhile
   *   (R-07); a hidden tab shown again (resync 'visible') does neither.
   *   The checks wait a random pause of up to RECONNECT_SPREAD_MS (A2-06); stop() cancels it.
   * @input subscription succeeded twice (random 0.5); hidden 10 s and shown while connected; a
   *   re-connection and stop() before the pause ends.
   * @output nothing until 5 s, then newVersion.check() and refreshAccessToken() once each;
   *   nothing more for the tab shown again; nothing after stop().
   */
  it('checks the version and the permissions after a re-connection', fakeAsync(() => {
    spyOn(Math, 'random').and.returnValue(0.5);
    service.start();
    flushMicrotasks();
    handlers.get('pusher:subscription_succeeded')!();
    expect(newVersion.check).not.toHaveBeenCalled();
    handlers.get('pusher:subscription_succeeded')!();
    // spread: half of RECONNECT_SPREAD_MS with this random value (A2-06)
    tick(RECONNECT_SPREAD_MS / 2 - 1);
    expect(newVersion.check).not.toHaveBeenCalled();
    tick(1);
    expect(newVersion.check).toHaveBeenCalledTimes(1);
    expect(auth.refreshAccessToken).toHaveBeenCalledTimes(1);
    expect(guard.recheckCurrent).toHaveBeenCalledTimes(1);

    doc.hidden = true;
    doc.visibility!();
    tick(10_000);
    doc.hidden = false;
    doc.visibility!();
    tick(RECONNECT_SPREAD_MS);
    expect(newVersion.check).toHaveBeenCalledTimes(1);
    expect(auth.refreshAccessToken).toHaveBeenCalledTimes(1);

    handlers.get('pusher:subscription_succeeded')!();
    service.stop();
    tick(RECONNECT_SPREAD_MS);
    expect(newVersion.check).toHaveBeenCalledTimes(1);
  }));
});
