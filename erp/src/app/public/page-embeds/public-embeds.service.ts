/**
 * @file public-embeds.service.ts
 * @path src/app/public/page-embeds/public-embeds.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The embedded parts placed at the end of the public pages of a host application
 *   (API public/embeds/{module} - EmbedRegistry): loaded once per application and kept for the
 *   visit; a failed answer = nothing embedded (the page itself always shows).
 * @dependencies HttpClient, environment (base_api_url)
 */

import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, catchError, map, of, shareReplay } from 'rxjs';
import { environment } from '../../../environments/environment';

/** A part placed on a page (paths of the site, no language). */
export interface PageEmbed {
  page: string;
  key: string;
  path: string;
  label_i18n: Record<string, string>;
}

@Injectable({ providedIn: 'root' })
export class PublicEmbedsService {
  private readonly http = inject(HttpClient);
  private readonly cache = new Map<string, Observable<PageEmbed[]>>();

  /**
   * @description The parts placed on the pages of a host application (asked once).
   * @param module Host application id (`web`).
   * @returns The parts, [] after an error.
   */
  embeds(module: string): Observable<PageEmbed[]> {
    let request = this.cache.get(module);
    if (!request) {
      request = this.http.get<{ data?: PageEmbed[] }>(`${environment.base_api_url}/public/embeds/${encodeURIComponent(module)}`).pipe(
        map(answer => (Array.isArray(answer?.data) ? answer.data : [])),
        catchError(() => of([] as PageEmbed[])),
        shareReplay({ bufferSize: 1, refCount: false }),
      );
      this.cache.set(module, request);
    }
    return request;
  }
}
