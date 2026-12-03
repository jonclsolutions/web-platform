/**
 * @file timezone.interceptor.ts
 * @path src/app/core/interceptors/timezone.interceptor.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Sends the time zone of the browser (IANA name, e.g. "Europe/Prague") to the API in
 *   the header X-Timezone (issue #86): the database keeps UTC and the server takes a day of a
 *   filter ("Vytvořeno = 3. 12.") or a date of a form ("Platí od 1. 12.") in the zone of the
 *   person - the same zone the administration shows the times in. Without the header (an old
 *   browser) the server uses the zone of the installation.
 * @note Only to the API of the application (environment.base_api_url) - never to another origin,
 *   where a custom header would need a CORS preflight.
 * @note With the name goes the offset (X-Timezone-Offset, minutes east of UTC): an old name the
 *   server does not know (e.g. "Asia/Calcutta" of some Chrome builds) still gets the right day
 *   (audit 2026-12-03 U3).
 * @dependencies environment.base_api_url, Intl.DateTimeFormat.
 */
import { Injectable } from '@angular/core';
import { HttpEvent, HttpHandler, HttpInterceptor, HttpRequest } from '@angular/common/http';
import { Observable } from 'rxjs';
import { environment } from '../../../environments/environment';

/** @description Name of the header (App\Support\Time\AppTime::ZONE_HEADER). */
export const TIMEZONE_HEADER = 'X-Timezone';

/** @description Header with the offset in minutes east of UTC (AppTime::OFFSET_HEADER). */
export const TIMEZONE_OFFSET_HEADER = 'X-Timezone-Offset';

/**
 * @description IANA zone of the browser, or null when the browser does not tell it.
 * @returns string | null
 */
export function browserTimeZone(): string | null {
  try {
    const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
    return typeof zone === 'string' && zone !== '' ? zone : null;
  } catch {
    return null;
  }
}

/**
 * @description Adds X-Timezone to the requests of the API.
 * @usage Registered in app.config.ts (HTTP_INTERCEPTORS, multi).
 */
@Injectable()
export class TimezoneInterceptor implements HttpInterceptor {
  /**
   * @description Adds the header to a request of the API that does not have it yet.
   * @param request The outgoing request.
   * @param next The next handler.
   * @returns The request stream.
   */
  intercept(request: HttpRequest<unknown>, next: HttpHandler): Observable<HttpEvent<unknown>> {
    const zone = browserTimeZone();
    if (!zone || request.headers.has(TIMEZONE_HEADER) || !request.url.startsWith(environment.base_api_url)) {
      return next.handle(request);
    }
    // getTimezoneOffset() is minutes WEST of UTC (Prague -60) - the server takes east (60)
    const offset = String(-new Date().getTimezoneOffset());
    return next.handle(request.clone({ setHeaders: { [TIMEZONE_HEADER]: zone, [TIMEZONE_OFFSET_HEADER]: offset } }));
  }
}
