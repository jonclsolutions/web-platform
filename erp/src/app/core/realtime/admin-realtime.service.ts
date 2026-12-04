/**
 * @file admin-realtime.service.ts
 * @path src/app/core/realtime/admin-realtime.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Instant updates of the administration (backlog B-02): the one connection of the
 *   signed-in admin's session (GET / POST `realtime`, `realtime/auth` of the API) and the reactions
 *   that concern the whole administration:
 *   - `auth.session.ended` - this session was ended elsewhere (password, e-mail, block, sign-in on
 *     another device): the session is checked at once (a refresh) and the tab opens the login
 *     page, so no data stay on the screen (zadání 4.6);
 *   - `auth.permissions.changed` - the permissions are reloaded (menu, buttons) and a page the
 *     admin may no longer open is left for the 403 page (zadání 4.7);
 *   - a re-connection - the server may have been redeployed: the version is checked (zadání 4.9).
 *   Pages subscribe to their own signals with on() and resync$.
 * @note The API keeps refusing ended sessions and missing permissions by itself - the signals only
 *   make the screen follow at once instead of at the next request.
 * @usage AdminLayoutComponent calls start() while a user is signed in and stop() otherwise.
 * @dependencies RealtimeConnection, DataHandler, AuthService, AuthGuard, Router, NewVersionService
 */

import { DOCUMENT } from '@angular/common';
import { Injectable, computed, inject } from '@angular/core';
import { RedirectCommand, Router } from '@angular/router';
import { Observable, Subscription } from 'rxjs';
import { AuthService } from '../auth/auth.service';
import { AuthGuard } from '../auth/guards/auth.guard';
import { DataHandler } from '../services/data-handler.service';
import { NewVersionService } from '../../admin/components/releases/new-version.service';
import {
  REALTIME_CLIENT_FACTORY, RealtimeConfig, RealtimeConnection, RealtimeSignal,
} from './realtime-connection';

@Injectable({ providedIn: 'root' })
export class AdminRealtimeService {
  private readonly dataHandler = inject(DataHandler);
  private readonly auth = inject(AuthService);
  private readonly guard = inject(AuthGuard);
  private readonly router = inject(Router);
  private readonly newVersion = inject(NewVersionService);

  private readonly connection = new RealtimeConnection(
    {
      config: () => this.dataHandler.getQuietly<RealtimeConfig>('realtime'),
      authorize: (socketId, channel) =>
        this.dataHandler.postQuietly<{ auth: string }>('realtime/auth', { socket_id: socketId, channel_name: channel }),
    },
    inject(REALTIME_CLIENT_FACTORY),
    inject(DOCUMENT),
  );

  /** State of the connection. */
  readonly state = this.connection.state;
  /** The same state as an observable. */
  readonly state$ = this.connection.state$;
  /** Signals arrive now - polling of the pages may be rare. */
  readonly connected = computed(() => this.state() === 'connected');
  /** Connected again - load what may have been missed. */
  readonly resync$ = this.connection.resync$;

  private reactions: Subscription | null = null;

  /** @description Connects the session and starts the reactions of the administration (once). */
  start(): void {
    if (this.reactions) return;
    this.reactions = this.connection.on('auth.session.ended').subscribe(() => this.sessionEnded());
    this.reactions.add(this.connection.on('auth.permissions.changed').subscribe(() => this.permissionsChanged()));
    this.reactions.add(this.connection.resync$.subscribe(() => this.newVersion.check()));
    this.connection.start();
  }

  /** @description Disconnects (sign-out, leaving the administration). */
  stop(): void {
    this.reactions?.unsubscribe();
    this.reactions = null;
    this.connection.stop();
  }

  /**
   * @description Signals of one type or family (`'portal.thread.*'`).
   * @param type Type, or a prefix ending with `.*`.
   * @returns {Observable<RealtimeSignal>} The signals.
   */
  on(type: string): Observable<RealtimeSignal> {
    return this.connection.on(type);
  }

  /** The session may have ended: a refresh decides; a refused one opens the login page. */
  private sessionEnded(): void {
    this.auth.refreshAccessToken().subscribe({
      error: () => {
        this.stop();
        this.auth.openLoginPage();
      },
    });
  }

  /** New permissions: reloaded with the session; the open page is checked again. */
  private permissionsChanged(): void {
    this.auth.refreshAccessToken().subscribe({
      next: () => {
        const target = this.guard.recheckCurrent();
        if (target instanceof RedirectCommand) {
          this.router.navigateByUrl(target.redirectTo, target.navigationBehaviorOptions);
        } else if (target) {
          this.router.navigateByUrl(target);
        }
      },
      error: () => {
        this.stop();
        this.auth.openLoginPage();
      },
    });
  }
}
