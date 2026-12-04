/**
 * @file realtime-stub.ts
 * @path src/testing/realtime-stub.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Test double of the instant updates (AdminRealtimeService and the portal
 *   connection): the state is set by the test, signals and re-connections are emitted by hand -
 *   no WebSocket, no API.
 * @usage const realtime = createRealtimeStub(); realtime.emit('core.apps.changed'); realtime.setState('connected');
 * @dependencies rxjs, Angular signals, RealtimeConnection types
 */

import { signal } from '@angular/core';
import { BehaviorSubject, Observable, Subject, filter } from 'rxjs';
import { RealtimeResync, RealtimeSignal, RealtimeState } from '../app/core/realtime/realtime-connection';

/** The stub - the public shape of AdminRealtimeService plus the helpers of the tests. */
export interface RealtimeStub {
  state: ReturnType<typeof signal<RealtimeState>>;
  state$: Observable<RealtimeState>;
  connected: () => boolean;
  resync$: Observable<RealtimeResync>;
  start: jasmine.Spy;
  stop: jasmine.Spy;
  on(type: string): Observable<RealtimeSignal>;
  isConnected(): boolean;
  /** Test helper: a signal arrives. */
  emit(type: string, ids?: Record<string, number>): void;
  /** Test helper: the connection is (re)established after an interruption. */
  resync(reason?: RealtimeResync): void;
  /** Test helper: the state of the connection changes. */
  setState(state: RealtimeState): void;
}

/**
 * @description Creates the stub (state 'off').
 * @returns {RealtimeStub}
 */
export function createRealtimeStub(): RealtimeStub {
  const state = signal<RealtimeState>('off');
  const state$ = new BehaviorSubject<RealtimeState>('off');
  const signals$ = new Subject<RealtimeSignal>();
  const resync$ = new Subject<RealtimeResync>();
  return {
    state,
    state$: state$.asObservable(),
    connected: () => state() === 'connected',
    resync$: resync$.asObservable(),
    start: jasmine.createSpy('start'),
    stop: jasmine.createSpy('stop'),
    on: (type: string) => {
      const prefix = type.endsWith('.*') ? type.slice(0, -1) : null;
      return signals$.pipe(filter(s => (prefix ? s.type.startsWith(prefix) : s.type === type)));
    },
    isConnected: () => state() === 'connected',
    emit: (type: string, ids: Record<string, number> = {}) => signals$.next({ v: 1, type, ids }),
    resync: (reason: RealtimeResync = 'reconnect') => resync$.next(reason),
    setState: (next: RealtimeState) => {
      state.set(next);
      state$.next(next);
    },
  };
}
