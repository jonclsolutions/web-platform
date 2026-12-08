/**
 * @file app-status.service.ts
 * @path src/app/admin/components/app-status/app-status.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description State of the applications for the admin (switched on / maintenance / admin only,
 *   errors and a light diagnosis from the audit log) - one request `core/apps/status` for every application the user may open, shared
 *   by the status in the dashboard headers and the page Applications, so a switch made in one
 *   place shows everywhere. Switching goes to the endpoint of the application from its manifest
 *   (`AppManifest.maintenance`) with the password of the signed-in user. Every load runs in the
 *   background of the page (DataHandler.getInBackground: no global loading overlay, no error
 *   dialog - `failed` is shown by the page); poll() also keeps no loading state; an answer
 *   older than the newest request or switch is ignored. toneOf() / labelKeyOf() turn a state
 *   into the colour and the text shown everywhere (the state reports the switch and the log, it
 *   does not test the public pages - so the texts say "on", not "online").
 * @note Instant updates (backlog B-02, audit R-13): a switch made by a colleague
 *   (`core.apps.changed`) or a re-connection refreshes the loaded states quietly - on every page
 *   that shows them (Applications, the dashboards), not only on the page Applications. Asked
 *   while a request runs, it asks once more when that one ends (R-06).
 * @dependencies DataHandler, apps.registry (manifests), PermissionService, AdminRealtimeService.
 */

import { Injectable, inject, signal } from '@angular/core';
import { Observable, filter, finalize, merge, tap } from 'rxjs';
import { DataHandler } from '../../../core/services/data-handler.service';
import { PermissionService } from '../../../core/auth/services/permission.service';
import { AppManifest, appById } from '../../../apps/apps.registry';
import { AdminRealtimeService } from '../../../core/realtime/admin-realtime.service';

/** Maximum length of the text of a maintenance page (the API validation of every application). */
export const MAINTENANCE_MESSAGE_MAX = 500;

/** Health of an application: fine, errors in the last hour, in maintenance, unreadable. */
export type AppHealth = 'ok' | 'warning' | 'offline' | 'error';

/**
 * Colour of a state: ok (green), warning (amber), offline / error (red), neutral (grey: an
 * application without a public part and without errors), unknown (grey: loading).
 */
export type AppTone = AppHealth | 'neutral' | 'unknown';

/** Light diagnosis of an application (from its audit log). */
export interface AppDiagnostics {
  /** Entries of its audit log in the last 24 hours (also the work of the administrators). */
  activity_24h: number;
  /** Errors in the last hour (they make the state amber). */
  errors_1h: number;
  errors_24h: number;
  last_activity_at: string | null;
  last_error_at: string | null;
}

/** State of one application (`core/apps/status`). */
export interface AppStatus {
  id: string;
  health: AppHealth;
  /** Public part online (null = the application has no switch). */
  active: boolean | null;
  maintenance_message: string | null;
  diagnostics: AppDiagnostics | null;
  checked_at: string;
}

@Injectable({ providedIn: 'root' })
export class AppStatusService {
  private readonly dataHandler = inject(DataHandler);
  private readonly permissions = inject(PermissionService);
  private readonly realtime = inject(AdminRealtimeService);

  /** States of the applications (null until the first answer). */
  readonly statuses = signal<AppStatus[] | null>(null);
  /** A request is running. */
  readonly loading = signal(false);
  /** The last request failed. */
  readonly failed = signal(false);

  /** A quiet poll (poll()) is running. */
  private polling = false;
  /** A signal came while a request ran - polled once more when it ends. */
  private again = false;
  /** Number of the newest request / local change - an older answer arriving later is ignored. */
  private sequence = 0;

  /** Time of the last answer (ms) - a load within MAX_AGE_MS reuses it. */
  private loadedAt = 0;
  private static readonly MAX_AGE_MS = 30 * 1000;

  constructor() {
    // a colleague switched an application / connected again: the loaded states follow at once
    merge(this.realtime.on('core.apps.changed'), this.realtime.resync$.pipe(filter(reason => reason === 'reconnect')))
      .subscribe(() => this.refreshOnSignal());
  }

  /** @description Quiet refresh after a signal - only states already loaded; after a running request. */
  private refreshOnSignal(): void {
    if (this.statuses() === null) return;
    if (this.loading() || this.polling) {
      this.again = true;
      return;
    }
    this.poll();
  }

  /** A request ended: poll once more when a signal came meanwhile. */
  private settled(): void {
    if (!this.again) return;
    this.again = false;
    this.poll();
  }

  /**
   * @description Loads the states (reuses an answer younger than 30 s unless forced) in the
   *   background of the shown page (getInBackground): no global loading overlay and no error
   *   dialog - the page and the headers show `loading` and `failed` themselves (audit F1 of the
   *   dashboards: "Aktualizovat" of a dashboard no longer covers the page).
   * @param force Ask the API even with a fresh answer (manual refresh, after a switch).
   */
  load(force = false): void {
    if (this.loading() || (!force && this.statuses() !== null && Date.now() - this.loadedAt < AppStatusService.MAX_AGE_MS)) {
      return;
    }
    const sequence = ++this.sequence;
    this.loading.set(true);
    this.dataHandler.getInBackground<AppStatus[]>('core/apps/status')
      .pipe(finalize(() => {
        this.loading.set(false);
        this.settled();
      }))
      .subscribe({
        next: list => {
          if (sequence !== this.sequence) return;
          this.statuses.set(Array.isArray(list) ? list : []);
          this.failed.set(false);
          this.loadedAt = Date.now();
        },
        error: () => this.failed.set(true),
      });
  }

  /**
   * @description Quiet reload for the periodic refresh of a page: no loading state (the refresh
   *   button does not blink) and no error dialog - a failure only sets `failed` (the page shows
   *   its note) and the next successful poll clears it. Skipped while another request runs.
   */
  poll(): void {
    if (this.loading() || this.polling) return;
    const sequence = ++this.sequence;
    this.polling = true;
    this.dataHandler.getInBackground<AppStatus[]>('core/apps/status')
      .pipe(finalize(() => {
        this.polling = false;
        this.settled();
      }))
      .subscribe({
        next: list => {
          if (sequence !== this.sequence) return;
          this.statuses.set(Array.isArray(list) ? list : []);
          this.failed.set(false);
          this.loadedAt = Date.now();
        },
        error: () => {
          if (sequence === this.sequence) this.failed.set(true);
        },
      });
  }

  /**
   * @description State of one application (undefined while unknown or not visible to the user).
   * @param id Application id.
   */
  statusOf(id: string): AppStatus | undefined {
    return this.statuses()?.find(s => s.id === id);
  }

  /**
   * @description The user may switch the application (it has a switch and he has its permission).
   * @param id Application id.
   */
  /**
   * @description Colour of a state (unknown while loading).
   * @param status State of the application.
   */
  toneOf(status: AppStatus | undefined): AppTone {
    if (!status) return 'unknown';
    if (status.active === null && status.health === 'ok') return 'neutral';
    return status.health;
  }

  /**
   * @description Key of the state text in the section `app-status`: state_on / state_on_errors
   *   (public part switched on), state_admin / state_admin_errors (no public part),
   *   state_maintenance, state_error, state_unknown.
   * @param status State of the application.
   */
  labelKeyOf(status: AppStatus | undefined): string {
    if (!status) return 'state_unknown';
    if (status.health === 'error') return 'state_error';
    if (status.health === 'offline') return 'state_maintenance';
    const base = status.active === null ? 'state_admin' : 'state_on';
    return status.health === 'warning' ? `${base}_errors` : base;
  }

  canSwitch(id: string): boolean {
    const maintenance = appById(id)?.maintenance;
    return !!maintenance && this.permissions.hasPermission(maintenance.permission);
  }

  /**
   * @description Switches the public part of an application on / off; on success the states are
   *   reloaded. Maintenance text: given (`message` - written in the dialog of an application whose
   *   page shows it) = that text, a blank one = none (the page then shows its own translated
   *   default); not given = the saved text, else `defaultMessage` (the page does not show it -
   *   it is only the message of the API answer 503).
   * @param app Manifest of the application (with `maintenance`).
   * @param active Target state.
   * @param password Password of the signed-in user (checked by the API).
   * @param defaultMessage Maintenance text when the application has none saved.
   * @param message Maintenance text written by the user (undefined = not offered).
   * @returns The answer of the application endpoint (errors keep the API message).
   */
  setActive(app: AppManifest, active: boolean, password: string, defaultMessage: string, message?: string): Observable<unknown> {
    const maintenance = app.maintenance!;
    const saved = this.statusOf(app.id)?.maintenance_message;
    const text = message !== undefined ? (message.trim() || null) : (saved || defaultMessage);
    return this.dataHandler.put<unknown>(maintenance.endpoint, {
      [maintenance.activeField]: active,
      [maintenance.messageField]: text,
      confirm_password: password,
    }).pipe(tap(() => {
      // Shown at once; the reload brings the fresh diagnosis (a poll still running is outdated).
      this.sequence++;
      this.statuses.update(list => (list ?? []).map(s => s.id !== app.id ? s : {
        ...s, active, maintenance_message: text, health: !active ? 'offline' : s.health === 'offline' ? 'ok' : s.health,
      }));
      this.loadedAt = 0;
      this.load(true);
    }));
  }
}
