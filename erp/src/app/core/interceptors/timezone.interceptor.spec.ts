/**
 * @file timezone.interceptor.spec.ts
 * @path src/app/core/interceptors/timezone.interceptor.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of TimezoneInterceptor and browserTimeZone() (issue #86): the zone of
 *   the browser goes to the API only, a header already set stays, no zone - no header.
 */

import { TestBed } from '@angular/core/testing';
import { HttpClientTestingModule, HttpTestingController } from '@angular/common/http/testing';
import { HTTP_INTERCEPTORS, HttpClient, HttpHeaders } from '@angular/common/http';

import { TIMEZONE_HEADER, TIMEZONE_OFFSET_HEADER, TimezoneInterceptor, browserTimeZone } from './timezone.interceptor';
import { environment } from '../../../environments/environment';

describe('TimezoneInterceptor', () => {
  let http: HttpClient;
  let httpMock: HttpTestingController;
  const api = `${environment.base_api_url}/core/logs`;

  beforeEach(() => {
    TestBed.configureTestingModule({
      imports: [HttpClientTestingModule],
      providers: [{ provide: HTTP_INTERCEPTORS, useClass: TimezoneInterceptor, multi: true }],
    });
    http = TestBed.inject(HttpClient);
    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => httpMock.verify());

  /**
   * @description A request of the API carries the zone of the browser.
   * @input  GET /api/core/logs; the browser in Europe/Prague.
   * @output Header X-Timezone: Europe/Prague; X-Timezone-Offset: the minutes east of UTC.
   */
  it('sends the zone of the browser to the API', () => {
    spyOn(Intl, 'DateTimeFormat').and.returnValue({ resolvedOptions: () => ({ timeZone: 'Europe/Prague' }) } as any);
    http.get(api).subscribe();
    const headers = httpMock.expectOne(api).request.headers;
    expect(headers.get(TIMEZONE_HEADER)).toBe('Europe/Prague');
    // and the offset east of UTC (the fallback of an unknown name, U3)
    expect(headers.get(TIMEZONE_OFFSET_HEADER)).toBe(String(-new Date().getTimezoneOffset()));
  });

  /**
   * @description Another origin, a header set by the caller, or a browser without a zone: no change.
   * @input  GET https://cdn.example.com/x; GET /api with X-Timezone UTC; GET /api with the zone ''; with Intl failing.
   * @output No header; 'UTC' kept; no header; browserTimeZone() null.
   */
  it('leaves other requests alone', () => {
    const zone = spyOn(Intl, 'DateTimeFormat').and.returnValue({ resolvedOptions: () => ({ timeZone: 'Europe/Prague' }) } as any);
    http.get('https://cdn.example.com/x').subscribe();
    expect(httpMock.expectOne('https://cdn.example.com/x').request.headers.has(TIMEZONE_HEADER)).toBeFalse();

    http.get(api, { headers: new HttpHeaders({ [TIMEZONE_HEADER]: 'UTC' }) }).subscribe();
    expect(httpMock.expectOne(api).request.headers.get(TIMEZONE_HEADER)).toBe('UTC');

    zone.and.returnValue({ resolvedOptions: () => ({ timeZone: '' }) } as any);
    http.get(api).subscribe();
    expect(httpMock.expectOne(api).request.headers.has(TIMEZONE_HEADER)).toBeFalse();

    zone.and.throwError('no Intl');
    expect(browserTimeZone()).toBeNull();
  });
});
