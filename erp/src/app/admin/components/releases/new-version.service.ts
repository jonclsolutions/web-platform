/**
 * @file new-version.service.ts
 * @path src/app/admin/components/releases/new-version.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Detects that a new release was deployed while the admin is open, so the tab runs an
 *   old bundle (its lazily loaded parts no longer exist on the server - a navigation would fail):
 *   - the release of the served bundle (environment.appVersion, from runtime-config.js) is compared
 *     with GET /api/version every CHECK_INTERVAL_MS while the tab is visible, and when the tab
 *     becomes visible again (at most once per MIN_GAP_MS);
 *   - a navigation that fails to load a part of the application (chunk) is the same sign (also
 *     in development, where the version is unknown).
 *   `outdated` then stays true until the page is reloaded (NewVersionBarComponent offers it).
 * @usage NewVersionBarComponent calls start() once (admin layout).
 * @dependencies HttpClient (/api/version - public, no-store), Router (NavigationError), environment.
 * @note A different version in either direction counts (a rollback too) - the tab must reload.
 */

import { DestroyRef, Injectable, inject, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { NavigationError, Router } from '@angular/router';
import { environment } from '../../../../environments/environment';

/** Messages of the browsers when a lazily loaded part of the application is missing. */
const CHUNK_ERROR = /Failed to fetch dynamically imported module|error loading dynamically imported module|Importing a module script failed|Loading chunk [\w-]+ failed|ChunkLoadError/i;

@Injectable({ providedIn: 'root' })
export class NewVersionService {
  /** Interval of the version check while the tab is visible (ms). */
  static readonly CHECK_INTERVAL_MS = 5 * 60_000;
  /** Shortest gap between two checks (the tab shown again) (ms). */
  static readonly MIN_GAP_MS = 60_000;

  private readonly http = inject(HttpClient);
  private readonly router = inject(Router);
  private readonly destroyRef = inject(DestroyRef);

  /** A newer (or another) release runs on the server - the page should be reloaded. */
  readonly outdated = signal(false);

  /** Release of the served bundle ('' = unknown: only the chunk errors are watched). */
  protected readonly bundleVersion: string = (environment as { appVersion?: string }).appVersion ?? '';

  private started = false;
  private lastCheck = 0;

  /**
   * @description Starts watching (once): navigation errors always, the version check when the
   *   release of the bundle is known.
   */
  start(): void {
    if (this.started) return;
    this.started = true;

    const routerEvents = this.router.events.subscribe(event => {
      if (event instanceof NavigationError && NewVersionService.isChunkError(event.error)) this.outdated.set(true);
    });
    this.destroyRef.onDestroy(() => routerEvents.unsubscribe());

    if (!this.bundleVersion || typeof document === 'undefined') return;
    const timer = setInterval(() => this.check(), NewVersionService.CHECK_INTERVAL_MS);
    const onVisible = () => {
      if (document.visibilityState === 'visible' && Date.now() - this.lastCheck >= NewVersionService.MIN_GAP_MS) this.check();
    };
    document.addEventListener('visibilitychange', onVisible);
    this.destroyRef.onDestroy(() => {
      clearInterval(timer);
      document.removeEventListener('visibilitychange', onVisible);
    });
  }

  /**
   * @description Compares the release of the server with the bundle (skipped while the tab is
   *   hidden or once outdated); an error is ignored (next interval).
   */
  check(): void {
    if (this.outdated() || !this.bundleVersion) return;
    if (typeof document !== 'undefined' && document.visibilityState === 'hidden') return;
    this.lastCheck = Date.now();
    this.http.get<{ version?: string }>(`${environment.base_api_url}/version`).subscribe({
      next: res => {
        const server = typeof res?.version === 'string' ? res.version : '';
        if (server && server !== 'dev' && server !== this.bundleVersion) this.outdated.set(true);
      },
      error: () => undefined,
    });
  }

  /** @description Reloads the page (the new bundle). */
  reload(): void {
    window.location.reload();
  }

  /**
   * @description The error of a navigation is a missing lazily loaded part of the application.
   * @param error Error of NavigationError.
   */
  static isChunkError(error: unknown): boolean {
    const text = error instanceof Error ? `${error.name} ${error.message}` : String(error ?? '');
    return CHUNK_ERROR.test(text);
  }
}
