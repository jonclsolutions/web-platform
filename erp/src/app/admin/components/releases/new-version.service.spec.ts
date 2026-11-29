/**
 * @file new-version.service.spec.ts
 * @path src/app/admin/components/releases/new-version.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of NewVersionService: a failed navigation to a missing part of the
 *   application marks the tab outdated (another error does not); the version check compares the
 *   bundle with /api/version every interval, skips a hidden tab, ignores errors and "dev", and
 *   stops once outdated; an unknown bundle version checks nothing.
 * @dependencies HttpTestingController, Router events (Subject).
 */

import { TestBed, discardPeriodicTasks, fakeAsync, tick } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { NavigationError, Router } from '@angular/router';
import { Subject } from 'rxjs';

import { NewVersionService } from './new-version.service';

/** Service with a chosen bundle version. */
class TestNewVersionService extends NewVersionService {
  static version = 'v2026.11.6';
  protected override readonly bundleVersion = TestNewVersionService.version;
}

describe('NewVersionService', () => {
  let events: Subject<unknown>;
  let http: HttpTestingController;
  let service: TestNewVersionService;

  const create = (version: string) => {
    TestNewVersionService.version = version;
    events = new Subject();
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: Router, useValue: { events } }, TestNewVersionService],
    });
    http = TestBed.inject(HttpTestingController);
    service = TestBed.inject(TestNewVersionService);
  };

  afterEach(() => http.verify());

  /**
   * @description A navigation that cannot load a part of the application marks the tab outdated;
   *   another navigation error does not.
   * @input NavigationError 'Not found'; then 'Failed to fetch dynamically imported module: …/chunk-AB.js'.
   * @output outdated false, then true.
   */
  it('detects a missing part of the application', () => {
    create('');
    service.start();
    events.next(new NavigationError(1, '/admin/x', new Error('Not found')));
    expect(service.outdated()).toBeFalse();
    events.next(new NavigationError(2, '/admin/y', new TypeError('Failed to fetch dynamically imported module: https://x/chunk-AB12CD34.js')));
    expect(service.outdated()).toBeTrue();
    expect(NewVersionService.isChunkError(new Error('ChunkLoadError: Loading chunk 7 failed'))).toBeTrue();
  });

  /**
   * @description The version check: every CHECK_INTERVAL_MS while visible; the same version and
   *   "dev" change nothing, an error is ignored, another version marks the tab outdated and the
   *   checks stop.
   * @input bundle v2026.11.6; answers v2026.11.6, dev, an error, v2026.11.7; one more interval.
   * @output GET /api/version four times; outdated only after v2026.11.7; no fifth request.
   */
  it('compares the bundle with the server', fakeAsync(() => {
    create('v2026.11.6');
    service.start();
    const answer = (body: object | null) => {
      tick(NewVersionService.CHECK_INTERVAL_MS);
      const req = http.expectOne('/api/version');
      if (body) req.flush(body); else req.flush('down', { status: 503, statusText: 'Down' });
    };
    answer({ version: 'v2026.11.6' });
    answer({ version: 'dev' });
    answer(null);
    expect(service.outdated()).toBeFalse();
    answer({ version: 'v2026.11.7' });
    expect(service.outdated()).toBeTrue();
    tick(NewVersionService.CHECK_INTERVAL_MS);
    http.expectNone('/api/version');
    discardPeriodicTasks();
  }));

  /**
   * @description A hidden tab is not checked; without a known bundle version nothing is checked.
   * @input document hidden + interval; a service with bundle ''.
   * @output no request either time.
   */
  it('skips a hidden tab and an unknown version', fakeAsync(() => {
    create('v2026.11.6');
    const hidden = spyOnProperty(document, 'visibilityState', 'get').and.returnValue('hidden');
    service.start();
    tick(NewVersionService.CHECK_INTERVAL_MS);
    http.expectNone('/api/version');
    hidden.and.returnValue('visible');
    discardPeriodicTasks();

    TestBed.resetTestingModule();
    create('');
    service.start();
    service.check();
    tick(NewVersionService.CHECK_INTERVAL_MS);
    http.expectNone('/api/version');
    discardPeriodicTasks();
  }));
});
