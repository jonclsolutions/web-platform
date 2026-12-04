/**
 * @file realtime-connection.ts
 * @path src/app/core/realtime/realtime-connection.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One connection of the instant updates (backlog B-02): asks the API for its
 *   configuration (key, path, the channel of THIS session), opens a WebSocket to the realtime
 *   server of the installation (Laravel Reverb, Pusher protocol, same origin `/realtime/app/…`),
 *   lets the API authorize the one private channel and passes on its SIGNALS - a type and ids,
 *   never data (the owners load the data through the usual API).
 * @note Never the only way: while it is not `connected` the owners keep their polling; after a
 *   re-connection (`resync$` 'reconnect') they load what they may have missed. A hidden tab
 *   closes the connection after HIDDEN_DISCONNECT_MS and opens it again when it is shown; shown
 *   again sooner (the connection kept), it still says `resync$` 'visible' after VISIBLE_RESYNC_MS
 *   - the owners skip signals while hidden (audit R-04).
 * @note A failed attempt (configuration, library, authorization of the channel, a connection
 *   refused by the server - e.g. over capacity) is tried again after RETRY_DELAYS_MS (audit
 *   R-12); realtime switched off by the API (`enabled: false`) is not.
 * @note The client library (pusher-js) is loaded only when a connection is opened (its own
 *   chunk - not part of the initial bundle); the factory is replaceable in the tests.
 * @usage new RealtimeConnection({ config: () => …, authorize: (socketId, channel) => … }, factory, document)
 * @dependencies pusher-js (lazy), rxjs, Angular signals
 */

import { DOCUMENT } from '@angular/common';
import { InjectionToken, Signal, inject, signal } from '@angular/core';
import { BehaviorSubject, Observable, Subject, distinctUntilChanged, filter } from 'rxjs';

/** Configuration of the API (`GET realtime` of the admin / the portal). */
export interface RealtimeConfig {
  enabled: boolean;
  key: string | null;
  path: string | null;
  channel: string | null;
}

/** One signal: what changed, the ids of the changed records - never their data. */
export interface RealtimeSignal {
  v: number;
  type: string;
  ids: Record<string, number>;
}

/** Where the configuration and the authorization of the channel come from. */
export interface RealtimeEndpoints {
  /** Connection of this session (null fields / enabled false = no realtime, keep polling). */
  config(): Observable<RealtimeConfig>;
  /** Authorization of the subscription to the channel of this session. */
  authorize(socketId: string, channel: string): Observable<{ auth: string }>;
}

/** State of the connection: off (not started / paused), connecting, connected (subscribed), unavailable. */
export type RealtimeState = 'off' | 'connecting' | 'connected' | 'unavailable';

/** Minimal shape of a channel of the client library. */
export interface RealtimeClientChannel {
  bind(event: string, callback: (data: unknown) => void): void;
}

/** Minimal shape of the client library (pusher-js) used here. */
export interface RealtimeClient {
  connection: { bind(event: string, callback: (change: { current?: string } | undefined) => void): void };
  subscribe(channel: string): RealtimeClientChannel;
  disconnect(): void;
}

/** Options passed to the client library (pusher-js). */
export interface RealtimeClientOptions {
  cluster: string;
  wsHost: string;
  wsPort: number;
  wssPort: number;
  forceTLS: boolean;
  wsPath: string;
  enabledTransports: string[];
  disableStats: boolean;
  channelAuthorization: {
    transport: 'ajax';
    endpoint: string;
    customHandler: (
      params: { socketId: string; channelName: string },
      callback: (error: Error | null, data: { auth: string } | null) => void
    ) => void;
  };
}

/** Creates a client (loads the library when needed). */
export type RealtimeClientFactory = (key: string, options: RealtimeClientOptions) => Promise<RealtimeClient>;

/** Event of every signal (RealtimeHub::EVENT of the API). */
export const REALTIME_EVENT = 'signal';

/** A hidden tab keeps the connection this long, then closes it (opens it again when shown). */
export const HIDDEN_DISCONNECT_MS = 120_000;

/** A tab hidden at least this long says `resync$` 'visible' when shown (signals were skipped). */
export const VISIBLE_RESYNC_MS = 5_000;

/** Delays of the next attempt after a failure (the last one repeats). */
export const RETRY_DELAYS_MS = [30_000, 60_000, 120_000, 300_000];

/**
 * Why the owners should load again: 'reconnect' = subscribed again after an interruption or a
 * pause (signals may have been lost); 'visible' = a hidden tab shown again (its owners skipped
 * signals while hidden).
 */
export type RealtimeResync = 'reconnect' | 'visible';

/** Form of a signal type (Signal::TYPE_PATTERN of the API). */
const TYPE_PATTERN = /^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){1,4}$/;

/**
 * @description The default factory: pusher-js, loaded on the first connection (its own chunk).
 * @param key Public key of the realtime app.
 * @param options Options of the connection.
 * @returns {Promise<RealtimeClient>} A connecting client.
 */
export async function loadPusherClient(key: string, options: RealtimeClientOptions): Promise<RealtimeClient> {
  const { default: Pusher } = await import('pusher-js');
  return new Pusher(key, options as never) as unknown as RealtimeClient;
}

/** Factory of the clients (replaced in the tests). */
export const REALTIME_CLIENT_FACTORY = new InjectionToken<RealtimeClientFactory>('realtime client factory', {
  providedIn: 'root',
  factory: () => loadPusherClient,
});

/** What the owners of a connection use (RealtimeConnection; a stub in the tests). */
export interface RealtimeHandle {
  readonly state: Signal<RealtimeState>;
  readonly state$: Observable<RealtimeState>;
  readonly resync$: Observable<RealtimeResync>;
  start(): void;
  stop(): void;
  on(type: string): Observable<RealtimeSignal>;
  isConnected(): boolean;
}

/** Creates a connection for the endpoints of an owner (e.g. the client portal). */
export type RealtimeConnectionFactory = (endpoints: RealtimeEndpoints) => RealtimeHandle;

/** Factory of the connections (replaced in the tests of the owners). */
export const REALTIME_CONNECTION_FACTORY = new InjectionToken<RealtimeConnectionFactory>('realtime connection factory', {
  providedIn: 'root',
  factory: () => {
    const client = inject(REALTIME_CLIENT_FACTORY);
    const doc = inject(DOCUMENT);
    return (endpoints: RealtimeEndpoints) => new RealtimeConnection(endpoints, client, doc);
  },
});

export class RealtimeConnection implements RealtimeHandle {
  /** State of the connection (owners choose their polling interval by it). */
  readonly state = signal<RealtimeState>('off');
  private readonly stateSubject = new BehaviorSubject<RealtimeState>('off');
  /** The same state as an observable (for rxjs pipelines of the owners). */
  readonly state$ = this.stateSubject.pipe(distinctUntilChanged());

  private readonly signalsSubject = new Subject<RealtimeSignal>();
  private readonly resyncSubject = new Subject<RealtimeResync>();
  /** Every signal of the channel. */
  readonly signals$ = this.signalsSubject.asObservable();
  /** Load what may have been missed: connected again ('reconnect') or a hidden tab shown ('visible'). */
  readonly resync$ = this.resyncSubject.asObservable();

  private client: RealtimeClient | null = null;
  /** start() was called (and not stop()). */
  private started = false;
  /** A newer start / stop / pause makes the answers of an older attempt stale. */
  private attempt = 0;
  /** The channel was subscribed once (a later subscription is a re-connection). */
  private subscribedOnce = false;
  private hiddenTimer: ReturnType<typeof setTimeout> | null = null;
  /** When the tab was hidden (null = visible). */
  private hiddenAt: number | null = null;
  private retryTimer: ReturnType<typeof setTimeout> | null = null;
  /** Failed attempts in a row (index into RETRY_DELAYS_MS). */
  private failures = 0;
  private readonly onVisibility = () => this.visibilityChanged();

  /**
   * @param endpoints Configuration and authorization of the owner (admin / portal).
   * @param factory Creates the client.
   * @param doc Document (visibility, location).
   */
  constructor(
    private readonly endpoints: RealtimeEndpoints,
    private readonly factory: RealtimeClientFactory,
    private readonly doc: Document,
  ) {}

  /** @description Starts (once; calling it again while started does nothing). */
  start(): void {
    if (this.started) return;
    this.started = true;
    this.doc.addEventListener('visibilitychange', this.onVisibility);
    this.connect();
  }

  /** @description Stops and forgets everything (sign-out, leaving the page). */
  stop(): void {
    this.started = false;
    this.doc.removeEventListener('visibilitychange', this.onVisibility);
    this.clearHiddenTimer();
    this.close();
    this.subscribedOnce = false;
    this.failures = 0;
    this.hiddenAt = null;
    this.setState('off');
  }

  /**
   * @description Opens the connection again with a fresh configuration - the session of the tab
   *   changed (another channel); nothing when not started.
   */
  restart(): void {
    if (!this.started) return;
    this.stop();
    this.start();
  }

  /**
   * @description Signals of one type, or of a family of types (`'portal.thread.*'`).
   * @param type Type, or a prefix ending with `.*`.
   * @returns {Observable<RealtimeSignal>} The matching signals.
   */
  on(type: string): Observable<RealtimeSignal> {
    const prefix = type.endsWith('.*') ? type.slice(0, -1) : null;
    return this.signals$.pipe(filter(s => (prefix ? s.type.startsWith(prefix) : s.type === type)));
  }

  /** @description Whether signals arrive now. */
  isConnected(): boolean {
    return this.state() === 'connected';
  }

  /** Asks for the configuration and opens the client. */
  private connect(): void {
    const attempt = ++this.attempt;
    this.setState('connecting');
    this.endpoints.config().subscribe({
      next: config => {
        if (attempt !== this.attempt) return;
        if (!config?.enabled || !config.key || !config.path || !config.channel) {
          // switched off by the API (or a session without a channel) - not tried again
          this.setState('unavailable');
          return;
        }
        this.open(config.key, config.path, config.channel, attempt);
      },
      error: () => {
        if (attempt === this.attempt) this.failed();
      },
    });
  }

  /**
   * @param key Public key.
   * @param path Path of the server ("/realtime").
   * @param channel Channel of this session.
   * @param attempt Attempt that opens it.
   */
  private open(key: string, path: string, channel: string, attempt: number): void {
    this.factory(key, this.options(path)).then(
      client => {
        if (attempt !== this.attempt) {
          client.disconnect();
          return;
        }
        this.client = client;
        // events of a client closed by us (a newer attempt) are ignored
        client.connection.bind('state_change', change => {
          if (attempt === this.attempt) this.connectionChanged(change?.current);
        });
        const subscription = client.subscribe(channel);
        subscription.bind('pusher:subscription_succeeded', () => {
          if (attempt === this.attempt) this.subscribed();
        });
        subscription.bind('pusher:subscription_error', () => {
          if (attempt === this.attempt) this.failed();
        });
        subscription.bind(REALTIME_EVENT, data => this.received(data));
      },
      () => {
        if (attempt === this.attempt) this.failed();
      },
    );
  }

  /** Options of the client: the origin of the page, the path of the server, our authorization. */
  private options(path: string): RealtimeClientOptions {
    const location = this.doc.location;
    const secure = location.protocol === 'https:';
    const port = Number(location.port) || (secure ? 443 : 80);
    return {
      cluster: '',
      wsHost: location.hostname,
      wsPort: port,
      wssPort: port,
      forceTLS: secure,
      wsPath: path,
      enabledTransports: ['ws', 'wss'],
      disableStats: true,
      channelAuthorization: {
        transport: 'ajax',
        endpoint: '',
        customHandler: (params, callback) =>
          this.endpoints.authorize(params.socketId, params.channelName).subscribe({
            next: auth => callback(null, auth),
            error: () => callback(new Error('The realtime channel was not authorized.'), null),
          }),
      },
    };
  }

  /**
   * The library's connection changed. While 'unavailable' it reconnects by itself; 'failed' /
   * 'disconnected' (e.g. refused by the server - over capacity) it does not, so we try later.
   */
  private connectionChanged(current: string | undefined): void {
    if (current === 'connected') return; // connected = the subscription confirms it
    if (current === 'failed' || current === 'disconnected') {
      this.failed();
      return;
    }
    this.setState(current === 'connecting' || current === 'initialized' ? 'connecting' : 'unavailable');
  }

  /** The channel is subscribed (first time, or again after a re-connection). */
  private subscribed(): void {
    const again = this.subscribedOnce;
    this.subscribedOnce = true;
    this.failures = 0;
    this.setState('connected');
    if (again) this.resyncSubject.next('reconnect');
  }

  /** An attempt failed: close what is open, try again after the next delay of RETRY_DELAYS_MS. */
  private failed(): void {
    this.close();
    this.setState('unavailable');
    const delay = RETRY_DELAYS_MS[Math.min(this.failures, RETRY_DELAYS_MS.length - 1)];
    this.failures++;
    this.retryTimer = setTimeout(() => {
      this.retryTimer = null;
      // (stop() clears this timer - it fires only while started)
      if (this.doc.hidden) {
        // a hidden tab waits - it connects when shown (visibilityChanged)
        this.setState('off');
        return;
      }
      this.connect();
    }, delay);
  }

  /** A message of the channel: passed on only in the shape of a signal. */
  private received(data: unknown): void {
    const signal = data as RealtimeSignal | null;
    if (!signal || typeof signal !== 'object' || signal.v !== 1 || typeof signal.type !== 'string'
      || !TYPE_PATTERN.test(signal.type) || typeof signal.ids !== 'object' || signal.ids === null) {
      return;
    }
    this.signalsSubject.next({ v: 1, type: signal.type, ids: signal.ids });
  }

  /**
   * Hidden: close after a while; shown again: open again (resync 'reconnect' when subscribed) or,
   * when the connection was kept, resync 'visible' after a longer absence.
   */
  private visibilityChanged(): void {
    if (this.doc.hidden) {
      this.hiddenAt = Date.now();
      this.clearHiddenTimer();
      this.hiddenTimer = setTimeout(() => {
        this.hiddenTimer = null;
        this.close();
        this.setState('off');
      }, HIDDEN_DISCONNECT_MS);
      return;
    }
    const hiddenFor = this.hiddenAt === null ? 0 : Date.now() - this.hiddenAt;
    this.hiddenAt = null;
    this.clearHiddenTimer();
    // (stop() removes this listener - it is called only while started)
    if (this.client === null && this.state() === 'off') {
      this.connect();
    } else if (this.state() === 'connected' && hiddenFor >= VISIBLE_RESYNC_MS) {
      this.resyncSubject.next('visible');
    }
  }

  /** Sets the state (signal and observable). */
  private setState(state: RealtimeState): void {
    this.state.set(state);
    this.stateSubject.next(state);
  }

  private clearHiddenTimer(): void {
    if (this.hiddenTimer !== null) {
      clearTimeout(this.hiddenTimer);
      this.hiddenTimer = null;
    }
  }

  /** Closes the client; a pending attempt (and a planned retry) becomes stale. */
  private close(): void {
    this.attempt++;
    if (this.retryTimer !== null) {
      clearTimeout(this.retryTimer);
      this.retryTimer = null;
    }
    this.client?.disconnect();
    this.client = null;
  }
}
