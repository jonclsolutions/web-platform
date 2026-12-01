/**
 * @file public-media.service.ts
 * @path src/app/public/media/public-media.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Media of the public pages changed in the admin, per application: the stored files
 *   (API `public/media/{module}`, asked once per application and page load) as signals; a page
 *   without a stored medium keeps its default file. In the visual editor the admin sends a new
 *   file at once (`override`) so the frame shows it without a reload.
 * @usage `inject(PublicMediaService).slot('web', 'home.demo_video')()` → MediaPayload | null; the
 *   images use MediaSlotDirective (`<img appMediaSlot="home.hero" mediaModule="web" …>`).
 * @dependencies HttpClient, environment (base_api_url)
 * @note A failed request is quiet - the page shows its default files.
 * @note Before the first page of an application renders, publicMediaGuard waits for the answer
 *   (`whenReady`, at most READY_TIMEOUT_MS): the page then starts with the right file and the
 *   browser never downloads (and shows) the default first.
 */

import { HttpClient } from '@angular/common/http';
import { Injectable, Signal, WritableSignal, computed, inject, signal } from '@angular/core';
import { environment } from '../../../environments/environment';
import { ApiEnvelope } from '../../shared/interfaces/api-envelope';
import { MediaMap, MediaPayload } from './media.models';

@Injectable({ providedIn: 'root' })
export class PublicMediaService {
  private readonly http = inject(HttpClient);

  /** Stored media of each application asked for (loaded once). */
  private readonly maps = new Map<string, WritableSignal<MediaMap>>();
  /** The answer of each application arrived (or failed) - the pages know their files. */
  private readonly readyFlags = new Map<string, WritableSignal<boolean>>();
  /** Guards waiting for the answer of an application (called once it is known). */
  private readonly waiting = new Map<string, Array<() => void>>();

  /**
   * @description Stored media of an application (asks the API on the first call).
   * @param module Application id (`web`).
   * @returns Signal of key → medium.
   */
  media(module: string): Signal<MediaMap> {
    return this.mapOf(module).asReadonly();
  }

  /**
   * @description Stored medium of one slot.
   * @param module Application id.
   * @param key Key of the slot.
   * @returns Signal of the medium, null = the default file of the page.
   */
  slot(module: string, key: string): Signal<MediaPayload | null> {
    const map = this.mapOf(module);
    return computed(() => map()[key] ?? null);
  }

  /**
   * @description Whether the answer of an application arrived (or failed).
   * @param module Application id.
   * @returns Signal, true once the stored media are known.
   */
  ready(module: string): Signal<boolean> {
    this.mapOf(module);
    return this.readyFlags.get(module)!.asReadonly();
  }

  /**
   * @description Waits until the stored media of an application are known, at most `timeoutMs`
   *   (a slow API never holds the page back - it then starts with its defaults).
   * @param module Application id.
   * @param timeoutMs Longest wait (ms).
   * @returns Promise of true.
   */
  whenReady(module: string, timeoutMs: number = PublicMediaService.READY_TIMEOUT_MS): Promise<true> {
    if (this.ready(module)()) return Promise.resolve(true);
    return new Promise(resolve => {
      const timer = setTimeout(() => resolve(true), timeoutMs);
      const list = this.waiting.get(module) ?? [];
      list.push(() => {
        clearTimeout(timer);
        resolve(true);
      });
      this.waiting.set(module, list);
    });
  }

  /** Longest wait of a page for its media (ms) - publicMediaGuard. */
  static readonly READY_TIMEOUT_MS = 800;

  /**
   * @description A medium changed in the visual editor - shown at once (null = back to the default).
   * @param module Application id.
   * @param key Key of the slot.
   * @param media New medium.
   */
  override(module: string, key: string, media: MediaPayload | null): void {
    this.mapOf(module).update(map => {
      const next = { ...map };
      if (media) next[key] = media; else delete next[key];
      return next;
    });
  }

  /** @returns The signal of an application, created (and loaded) on the first use. */
  private mapOf(module: string): WritableSignal<MediaMap> {
    let map = this.maps.get(module);
    if (!map) {
      map = signal<MediaMap>({});
      this.maps.set(module, map);
      this.readyFlags.set(module, signal(false));
      this.load(module, map);
    }
    return map;
  }

  /** @description Asks the API for the stored media (quietly - defaults on a failure). */
  private load(module: string, map: WritableSignal<MediaMap>): void {
    if (!/^[a-z][a-z0-9-]{0,39}$/.test(module)) {
      this.markReady(module);
      return;
    }
    this.http.get<ApiEnvelope<MediaMap>>(`${environment.base_api_url}/public/media/${module}`).subscribe({
      // what the editor already changed meanwhile stays
      next: response => {
        map.update(current => ({ ...(response?.data ?? {}), ...current }));
        this.markReady(module);
      },
      error: () => this.markReady(module),
    });
  }

  /** @description The media of an application are known: the waiting guards go on. */
  private markReady(module: string): void {
    this.readyFlags.get(module)!.set(true);
    const list = this.waiting.get(module) ?? [];
    this.waiting.delete(module);
    for (const resume of list) resume();
  }
}
