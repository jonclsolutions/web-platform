/**
 * @file realtime-connection.spec.ts
 * @path src/app/core/realtime/realtime-connection.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of RealtimeConnection: configuration, the client options (same origin,
 *   path of the server, our channel authorization), the states, the signals (only in the shape of
 *   a signal), re-connections, a hidden tab (paused / shown again), retries after failures, a
 *   restart and stale attempts.
 * @dependencies RealtimeConnection, fake client / document
 */

import { TestBed, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';
import {
  HIDDEN_DISCONNECT_MS, REALTIME_CLIENT_FACTORY, REALTIME_CONNECTION_FACTORY, RETRY_DELAYS_MS, RealtimeClient,
  RealtimeClientOptions, RealtimeConfig, RealtimeConnection, RealtimeSignal, VISIBLE_RESYNC_MS, loadPusherClient,
} from './realtime-connection';

/** Channel of the fake client. */
class FakeChannel {
  readonly handlers = new Map<string, (data: unknown) => void>();
  bind(event: string, callback: (data: unknown) => void): void { this.handlers.set(event, callback); }
  fire(event: string, data?: unknown): void { this.handlers.get(event)!(data); }
}

/** Client of the tests (shape of pusher-js used by the connection). */
class FakeClient implements RealtimeClient {
  readonly channels = new Map<string, FakeChannel>();
  stateHandler: ((change: { current?: string } | undefined) => void) | null = null;
  readonly disconnect = jasmine.createSpy('disconnect');
  readonly connection = { bind: (_event: string, callback: (change: { current?: string } | undefined) => void) => { this.stateHandler = callback; } };
  subscribe(channel: string): FakeChannel {
    const created = new FakeChannel();
    this.channels.set(channel, created);
    return created;
  }
}

describe('RealtimeConnection', () => {
  const CONFIG: RealtimeConfig = { enabled: true, key: 'k', path: '/realtime', channel: 'private-admin.abc' };
  let doc: any;
  let listeners: Map<string, () => void>;
  let config: jasmine.Spy;
  let authorize: jasmine.Spy;
  let clients: FakeClient[];
  let options: RealtimeClientOptions[];
  let factory: jasmine.Spy;
  let connection: RealtimeConnection;

  /** The channel of the newest client. */
  const channel = () => clients[clients.length - 1].channels.get(CONFIG.channel!)!;

  beforeEach(() => {
    listeners = new Map();
    doc = {
      hidden: false,
      location: { protocol: 'https:', hostname: 'example.com', port: '' },
      addEventListener: jasmine.createSpy('addEventListener').and.callFake((event: string, cb: () => void) => listeners.set(event, cb)),
      removeEventListener: jasmine.createSpy('removeEventListener').and.callFake((event: string) => listeners.delete(event)),
    };
    config = jasmine.createSpy('config').and.returnValue(of(CONFIG));
    authorize = jasmine.createSpy('authorize').and.returnValue(of({ auth: 'k:sig' }));
    clients = [];
    options = [];
    factory = jasmine.createSpy('factory').and.callFake((_key: string, opts: RealtimeClientOptions) => {
      const client = new FakeClient();
      clients.push(client);
      options.push(opts);
      return Promise.resolve(client);
    });
    connection = new RealtimeConnection({ config, authorize }, factory, doc as Document);
  });

  afterEach(() => connection.stop());

  /**
   * @description Starting asks for the configuration once and opens a client on the origin of
   *   the page (wss on 443, the path of the server), subscribes the channel of the session; the
   *   subscription makes it "connected". A second start does nothing.
   * @input start() twice on https://example.com; subscription succeeded.
   * @output config once; factory('k', {wsHost example.com, wss 443, forceTLS, wsPath /realtime,
   *   ws/wss only, no stats}); channel subscribed; states connecting → connected.
   */
  it('connects to the channel of the session on the same origin', fakeAsync(() => {
    const states: string[] = [];
    connection.state$.subscribe(s => states.push(s));
    connection.start();
    connection.start();
    flushMicrotasks();

    expect(config).toHaveBeenCalledTimes(1);
    expect(factory).toHaveBeenCalledOnceWith('k', jasmine.any(Object));
    expect(options[0]).toEqual(jasmine.objectContaining({
      cluster: '', wsHost: 'example.com', wsPort: 443, wssPort: 443, forceTLS: true, wsPath: '/realtime',
      enabledTransports: ['ws', 'wss'], disableStats: true,
    }));
    expect(clients[0].channels.has(CONFIG.channel!)).toBeTrue();
    expect(connection.isConnected()).toBeFalse();
    channel().fire('pusher:subscription_succeeded');
    expect(connection.isConnected()).toBeTrue();
    expect(states).toEqual(['off', 'connecting', 'connected']);
  }));

  /**
   * @description A plain http page with its own port (development) connects without TLS on it.
   * @input http://localhost:4200.
   * @output wsPort / wssPort 4200, forceTLS false.
   */
  it('uses the port of a plain http page', fakeAsync(() => {
    doc.location = { protocol: 'http:', hostname: 'localhost', port: '4200' };
    connection.start();
    flushMicrotasks();
    expect(options[0]).toEqual(jasmine.objectContaining({ wsHost: 'localhost', wsPort: 4200, wssPort: 4200, forceTLS: false }));
  }));

  /**
   * @description A plain http page without a port uses 80.
   * @input http://intranet.
   * @output wsPort 80.
   */
  it('uses port 80 for a plain http page without a port', fakeAsync(() => {
    doc.location = { protocol: 'http:', hostname: 'intranet', port: '' };
    connection.start();
    flushMicrotasks();
    expect(options[0].wsPort).toBe(80);
  }));

  /**
   * @description The library asks our API to authorize the subscription; a refusal is passed on
   *   as an error.
   * @input customHandler with socket 1.2 and the channel - answered; then refused.
   * @output authorize('1.2', channel); callback(null, {auth}); then callback(Error, null).
   */
  it('authorizes the subscription through the API', fakeAsync(() => {
    connection.start();
    flushMicrotasks();
    const callback = jasmine.createSpy('callback');
    options[0].channelAuthorization.customHandler({ socketId: '1.2', channelName: CONFIG.channel! }, callback);
    expect(authorize).toHaveBeenCalledOnceWith('1.2', CONFIG.channel);
    expect(callback).toHaveBeenCalledOnceWith(null, { auth: 'k:sig' });

    authorize.and.returnValue(throwError(() => new Error('403')));
    options[0].channelAuthorization.customHandler({ socketId: '1.2', channelName: CONFIG.channel! }, callback);
    expect(callback.calls.mostRecent().args[0]).toEqual(jasmine.any(Error));
    expect(callback.calls.mostRecent().args[1]).toBeNull();
    expect(options[0].channelAuthorization).toEqual(jasmine.objectContaining({ transport: 'ajax', endpoint: '' }));
  }));

  /**
   * @description Only messages in the shape of a signal are passed on; on() filters a type or a
   *   family of types.
   * @input signal core.apps.changed {app: 2}; portal.thread.message; then null, v 2, a bad type,
   *   ids null, a text.
   * @output all signals: the two; on('core.apps.changed'): the first; on('portal.thread.*'): the second.
   */
  it('passes on signals only', fakeAsync(() => {
    const all: RealtimeSignal[] = [];
    const exact: RealtimeSignal[] = [];
    const family: RealtimeSignal[] = [];
    connection.signals$.subscribe(s => all.push(s));
    connection.on('core.apps.changed').subscribe(s => exact.push(s));
    connection.on('portal.thread.*').subscribe(s => family.push(s));
    connection.start();
    flushMicrotasks();

    channel().fire('signal', { v: 1, type: 'core.apps.changed', ids: { app: 2 }, extra: 'dropped' });
    channel().fire('signal', { v: 1, type: 'portal.thread.message', ids: { thread: 1 } });
    for (const bad of [null, { v: 2, type: 'core.apps.changed', ids: {} }, { v: 1, type: 'Bad Type', ids: {} },
      { v: 1, type: 'core.apps.changed', ids: null }, 'text', { v: 1, type: 5, ids: {} }]) {
      channel().fire('signal', bad);
    }

    expect(all).toEqual([
      { v: 1, type: 'core.apps.changed', ids: { app: 2 } },
      { v: 1, type: 'portal.thread.message', ids: { thread: 1 } },
    ]);
    expect(exact.length).toBe(1);
    expect(family.map(s => s.type)).toEqual(['portal.thread.message']);
  }));

  /**
   * @description The library's own reconnecting shows in the state; a subscription after an
   *   interruption is a re-connection (resync$); a refused subscription is unavailable.
   * @input subscribed; state_change unavailable, connecting, initialized, connected, undefined;
   *   subscribed again; subscription_error.
   * @output unavailable, connecting, connecting, (unchanged), unavailable; connected + one resync;
   *   unavailable.
   */
  it('follows the reconnecting of the library', fakeAsync(() => {
    const resyncs = jasmine.createSpy('resync');
    connection.resync$.subscribe(resyncs);
    connection.start();
    flushMicrotasks();
    channel().fire('pusher:subscription_succeeded');
    expect(resyncs).not.toHaveBeenCalled();

    const change = (current?: string) => clients[0].stateHandler!(current === undefined ? undefined : { current });
    change('unavailable');
    expect(connection.state()).toBe('unavailable');
    change('connecting');
    expect(connection.state()).toBe('connecting');
    change('initialized');
    expect(connection.state()).toBe('connecting');
    change('connected');
    expect(connection.state()).toBe('connecting');
    change(undefined);
    expect(connection.state()).toBe('unavailable');
    channel().fire('pusher:subscription_succeeded');
    expect(connection.state()).toBe('connected');
    expect(resyncs).toHaveBeenCalledOnceWith('reconnect');
    channel().fire('pusher:subscription_error');
    expect(connection.state()).toBe('unavailable');
    connection.stop();
  }));

  /**
   * @description No realtime for this session: switched off, incomplete or no answer - the
   *   owners keep their polling; no client is created.
   * @input config enabled false; config without a channel; config failing.
   * @output unavailable each time, factory never called.
   */
  it('stays unavailable without a usable configuration', fakeAsync(() => {
    for (const answer of [of({ ...CONFIG, enabled: false }), of({ ...CONFIG, channel: null }), of(null as any), throwError(() => new Error('down'))]) {
      connection.stop();
      config.and.returnValue(answer);
      connection.start();
      flushMicrotasks();
      expect(connection.state()).toBe('unavailable');
    }
    expect(factory).not.toHaveBeenCalled();
  }));

  /**
   * @description Answers of an attempt that was stopped meanwhile are ignored; a client created
   *   too late is closed at once; a library that cannot load leaves it unavailable.
   * @input config pending → stop → answer; config answered, factory pending → stop → resolves;
   *   factory rejecting; config failing after stop.
   * @output no client; the late client disconnected; unavailable; still off.
   */
  it('ignores stale attempts', fakeAsync(() => {
    const pending = new Subject<RealtimeConfig>();
    config.and.returnValue(pending);
    connection.start();
    connection.stop();
    pending.next(CONFIG);
    expect(factory).not.toHaveBeenCalled();

    let resolve!: (client: FakeClient) => void;
    factory.and.returnValue(new Promise<FakeClient>(r => (resolve = r)));
    config.and.returnValue(of(CONFIG));
    connection.start();
    connection.stop();
    const late = new FakeClient();
    resolve(late);
    flushMicrotasks();
    expect(late.disconnect).toHaveBeenCalled();
    expect(connection.state()).toBe('off');

    factory.and.returnValue(Promise.reject(new Error('chunk')));
    connection.start();
    flushMicrotasks();
    expect(connection.state()).toBe('unavailable');

    connection.stop();
    factory.and.returnValue(Promise.reject(new Error('chunk')));
    connection.start();
    connection.stop();
    flushMicrotasks();
    expect(connection.state()).toBe('off');

    const failing = new Subject<RealtimeConfig>();
    config.and.returnValue(failing);
    connection.start();
    connection.stop();
    failing.error(new Error('down'));
    expect(connection.state()).toBe('off');
  }));

  /**
   * @description A hidden tab closes the connection after a while and opens it again when shown
   *   (a resync, it may have missed signals); shown again in time - nothing happens; after stop()
   *   the visibility is not followed.
   * @input subscribed; hidden for HIDDEN_DISCONNECT_MS; shown; subscribed; hidden 1 s, shown;
   *   hidden again twice; stop().
   * @output disconnected + off; config asked again + new client; resync once; no new client for
   *   the short hiding; listener removed on stop.
   */
  it('pauses in a hidden tab and resyncs when shown', fakeAsync(() => {
    const resyncs = jasmine.createSpy('resync');
    connection.resync$.subscribe(resyncs);
    connection.start();
    flushMicrotasks();
    channel().fire('pusher:subscription_succeeded');
    const visibility = () => listeners.get('visibilitychange')!();

    doc.hidden = true;
    visibility();
    visibility(); // hidden twice - one timer
    tick(HIDDEN_DISCONNECT_MS - 1);
    expect(clients[0].disconnect).not.toHaveBeenCalled();
    tick(1);
    expect(clients[0].disconnect).toHaveBeenCalled();
    expect(connection.state()).toBe('off');

    doc.hidden = false;
    visibility();
    flushMicrotasks();
    expect(config).toHaveBeenCalledTimes(2);
    expect(clients.length).toBe(2);
    channel().fire('pusher:subscription_succeeded');
    expect(resyncs).toHaveBeenCalledOnceWith('reconnect');

    doc.hidden = true;
    visibility();
    tick(1000);
    doc.hidden = false;
    visibility();
    tick(HIDDEN_DISCONNECT_MS);
    expect(clients.length).toBe(2);
    expect(clients[1].disconnect).not.toHaveBeenCalled();
    expect(resyncs).toHaveBeenCalledTimes(1); // 1 s hidden - nothing was skipped

    doc.hidden = true;
    visibility();
    connection.stop();
    expect(doc.removeEventListener).toHaveBeenCalledWith('visibilitychange', jasmine.any(Function));
    tick(HIDDEN_DISCONNECT_MS);
    expect(connection.state()).toBe('off');
  }));

  /**
   * @description A tab hidden for a while but shown before the pause keeps its connection and
   *   says resync 'visible' (its owners skipped signals while hidden - audit R-04); not when it
   *   is not connected.
   * @input connected; hidden VISIBLE_RESYNC_MS, shown; hidden VISIBLE_RESYNC_MS - 1, shown; the
   *   library unavailable, hidden long (< pause), shown.
   * @output one resync 'visible'; none for the short absence; none while not connected; one client.
   */
  it('says visible when a hidden tab is shown again', fakeAsync(() => {
    const resyncs = jasmine.createSpy('resync');
    connection.resync$.subscribe(resyncs);
    connection.start();
    flushMicrotasks();
    channel().fire('pusher:subscription_succeeded');
    const visibility = (hidden: boolean) => { doc.hidden = hidden; listeners.get('visibilitychange')!(); };

    visibility(true);
    tick(VISIBLE_RESYNC_MS);
    visibility(false);
    expect(resyncs).toHaveBeenCalledOnceWith('visible');
    visibility(true);
    tick(VISIBLE_RESYNC_MS - 1);
    visibility(false);
    expect(resyncs).toHaveBeenCalledTimes(1);

    clients[0].stateHandler!({ current: 'unavailable' });
    visibility(true);
    tick(VISIBLE_RESYNC_MS * 2);
    visibility(false);
    expect(resyncs).toHaveBeenCalledTimes(1);
    expect(clients.length).toBe(1);
    connection.stop();
  }));

  /**
   * @description A failed attempt is tried again after RETRY_DELAYS_MS (the last delay repeats):
   *   a failing configuration, a library that cannot load, a refused channel or a connection the
   *   library gives up ('failed' / 'disconnected' - e.g. over capacity: the client is closed);
   *   success resets the delays; realtime switched off by the API is not tried again; a retry
   *   due while the tab is hidden waits until it is shown; events of a closed client are ignored.
   * @input config failing ×3 (30 s, 60 s); then ok + subscribed; subscription_error; library
   *   'failed', 'disconnected'; the old client's 'disconnected'; factory rejecting; hidden at the
   *   retry, shown; enabled false + 10 min; stop() with a retry pending.
   * @output config asked at 0, 30 s, 90 s; connected; retry after 30 s each (delays reset); old
   *   clients disconnected; nothing from the old client; state off while hidden, connects when
   *   shown; no retry for "off" or after stop().
   */
  it('tries again after a failure', fakeAsync(() => {
    config.and.returnValue(throwError(() => new Error('down')));
    connection.start();
    expect(connection.state()).toBe('unavailable');
    tick(RETRY_DELAYS_MS[0] - 1);
    expect(config).toHaveBeenCalledTimes(1);
    tick(1);
    expect(config).toHaveBeenCalledTimes(2);
    tick(RETRY_DELAYS_MS[1] - 1);
    expect(config).toHaveBeenCalledTimes(2);
    config.and.returnValue(of(CONFIG));
    tick(1);
    flushMicrotasks();
    expect(config).toHaveBeenCalledTimes(3);
    channel().fire('pusher:subscription_succeeded');
    expect(connection.state()).toBe('connected');

    // refused channel: the socket is closed, tried again after the FIRST delay (reset)
    channel().fire('pusher:subscription_error');
    expect(clients[0].disconnect).toHaveBeenCalled();
    expect(connection.state()).toBe('unavailable');
    tick(RETRY_DELAYS_MS[0]);
    flushMicrotasks();
    expect(clients.length).toBe(2);
    channel().fire('pusher:subscription_succeeded');

    for (const given of ['failed', 'disconnected']) {
      const client = clients[clients.length - 1];
      client.stateHandler!({ current: given });
      expect(client.disconnect).toHaveBeenCalled();
      expect(connection.state()).toBe('unavailable');
      // a late event of the closed client changes nothing
      client.stateHandler!({ current: 'connecting' });
      client.channels.get(CONFIG.channel!)!.fire('pusher:subscription_succeeded');
      expect(connection.state()).toBe('unavailable');
      tick(RETRY_DELAYS_MS[0]);
      flushMicrotasks();
      channel().fire('pusher:subscription_succeeded');
      expect(connection.state()).toBe('connected');
    }

    // the library cannot load; the retry falls into a hidden tab - it waits for the tab
    factory.and.callFake(() => Promise.reject(new Error('chunk')));
    clients[clients.length - 1].stateHandler!({ current: 'failed' });
    tick(RETRY_DELAYS_MS[0]);
    flushMicrotasks();
    expect(connection.state()).toBe('unavailable');
    doc.hidden = true;
    listeners.get('visibilitychange')!();
    tick(RETRY_DELAYS_MS[1]);
    expect(connection.state()).toBe('off');
    const asked = config.calls.count();
    factory.and.callFake((_key: string, opts: RealtimeClientOptions) => {
      const client = new FakeClient();
      clients.push(client);
      options.push(opts);
      return Promise.resolve(client);
    });
    doc.hidden = false;
    listeners.get('visibilitychange')!();
    flushMicrotasks();
    expect(config.calls.count()).toBe(asked + 1);
    channel().fire('pusher:subscription_succeeded');
    expect(connection.state()).toBe('connected');

    // switched off by the API: not tried again; stop() cancels a planned retry
    connection.stop();
    config.calls.reset();
    config.and.returnValue(of({ ...CONFIG, enabled: false }));
    connection.start();
    tick(RETRY_DELAYS_MS[RETRY_DELAYS_MS.length - 1] * 2);
    expect(config).toHaveBeenCalledTimes(1);
    connection.stop();
    config.and.returnValue(throwError(() => new Error('down')));
    connection.start();
    connection.stop();
    tick(RETRY_DELAYS_MS[0] * 2);
    expect(config).toHaveBeenCalledTimes(2);
  }));

  /**
   * @description The last delay repeats however many attempts fail.
   * @input config failing for 1 + 6 attempts.
   * @output asked at the sum of the delays, the last one repeated.
   */
  it('repeats the last retry delay', fakeAsync(() => {
    config.and.returnValue(throwError(() => new Error('down')));
    connection.start();
    let elapsed = 0;
    for (let attempt = 0; attempt < 6; attempt++) {
      const delay = RETRY_DELAYS_MS[Math.min(attempt, RETRY_DELAYS_MS.length - 1)];
      tick(delay);
      elapsed += delay;
      expect(config).toHaveBeenCalledTimes(attempt + 2);
    }
    expect(elapsed).toBe(30_000 + 60_000 + 120_000 + 3 * 300_000);
    connection.stop();
  }));

  /**
   * @description restart() opens the connection again with a fresh configuration (the session of
   *   the tab changed); not started - nothing.
   * @input restart() before start; started + subscribed; restart().
   * @output no config; the old client disconnected, config asked again, a new client, connecting.
   */
  it('restarts with a fresh configuration', fakeAsync(() => {
    connection.restart();
    expect(config).not.toHaveBeenCalled();
    connection.start();
    flushMicrotasks();
    channel().fire('pusher:subscription_succeeded');
    connection.restart();
    flushMicrotasks();
    expect(clients[0].disconnect).toHaveBeenCalled();
    expect(config).toHaveBeenCalledTimes(2);
    expect(clients.length).toBe(2);
    expect(connection.state()).toBe('connecting');
    connection.stop();
  }));

  /**
   * @description A tab shown while still connected (no pause happened) does not connect again.
   * @input connected; visibilitychange while visible.
   * @output one client only.
   */
  it('does not reconnect a tab that was never paused', fakeAsync(() => {
    connection.start();
    flushMicrotasks();
    listeners.get('visibilitychange')!();
    flushMicrotasks();
    expect(clients.length).toBe(1);
  }));

  /**
   * @description Without another provider the factory of the clients is the lazy pusher-js one.
   * @input TestBed.inject(REALTIME_CLIENT_FACTORY).
   * @output loadPusherClient.
   */
  it('provides the lazy pusher-js factory by default', () => {
    expect(TestBed.inject(REALTIME_CLIENT_FACTORY)).toBe(loadPusherClient);
  });

  /**
   * @description The factory of the connections creates a RealtimeConnection for the endpoints
   *   of an owner (nothing is opened before start()).
   * @input TestBed.inject(REALTIME_CONNECTION_FACTORY)({config, authorize}).
   * @output a RealtimeConnection in the state off; config not asked.
   */
  it('creates connections for the endpoints of an owner', () => {
    const created = TestBed.inject(REALTIME_CONNECTION_FACTORY)({ config, authorize });
    expect(created instanceof RealtimeConnection).toBeTrue();
    expect(created.state()).toBe('off');
    expect(config).not.toHaveBeenCalled();
  });

  /**
   * @description The default factory loads pusher-js (its own chunk) and creates a client.
   * @input loadPusherClient('k', options of a page on a closed local port).
   * @output an object with subscribe() and disconnect(); disconnected again.
   */
  it('loads pusher-js on demand', async () => {
    const client = await loadPusherClient('k', {
      cluster: '', wsHost: '127.0.0.1', wsPort: 9, wssPort: 9, forceTLS: false, wsPath: '/realtime',
      enabledTransports: ['ws'], disableStats: true,
      channelAuthorization: { transport: 'ajax', endpoint: '', customHandler: () => {} },
    });
    expect(typeof client.subscribe).toBe('function');
    client.disconnect();
  });
});
