/**
 * @file support-link.service.spec.ts
 * @path src/app/admin/core-pages/support/support-link.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of SupportLinkService ("Nahlásit chybu"): when the item is shown, the new tab
 *   and its address, a blocked tab, a failure.
 * @dependencies src/testing/admin-test-helpers.ts.
 */

import { DOCUMENT } from '@angular/common';
import { TestBed } from '@angular/core/testing';
import { NEVER, of, throwError } from 'rxjs';

import { SupportLinkService } from './support-link.service';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('SupportLinkService', () => {
  let ctx: AdminTestContext;
  let service: SupportLinkService;
  let tab: { opener: unknown; location: { assign: jasmine.Spy }; close: jasmine.Spy } | null;
  let here: { open: jasmine.Spy; location: { assign: jasmine.Spy } };

  /** Creates the service for an account with the permissions. */
  const create = (granted: string[] | 'all' = 'all') => {
    ctx = createAdminTestContext({ granted });
    tab = { opener: {}, location: { assign: jasmine.createSpy() }, close: jasmine.createSpy() };
    here = { open: jasmine.createSpy().and.callFake(() => tab), location: { assign: jasmine.createSpy() } };
    // a document of the test: only its window is used
    TestBed.configureTestingModule({ providers: [...ctx.providers, SupportLinkService] });
    service = TestBed.inject(SupportLinkService);
    (service as any).document = { defaultView: here } as unknown as Document;
    expect(TestBed.inject(DOCUMENT)).toBeTruthy();
  };

  /**
   * @description Shown only with the permission and a stored key.
   * @input No permission; available true, false; a failure.
   * @output false without a request; true; false; false.
   */
  it('shows the item only when it is connected', () => {
    create(['view-core']);
    service.load();
    expect((ctx.dataHandler as any).getQuietly).not.toHaveBeenCalled();
    expect(service.available()).toBeFalse();
    TestBed.resetTestingModule();
    create(['core-support-use']);
    for (const [answer, shown] of [[of({ available: true }), true], [of({ available: false }), false], [throwError(() => ({ status: 500 })), false]] as const) {
      (ctx.dataHandler as any).getQuietly.and.returnValue(answer);
      service.load();
      expect(service.available()).toBe(shown);
    }
  });

  /**
   * @description The tab opens in the click without access back, gets its address with the answer; the
   *   page goes without its query; a second click waits.
   * @input open('/admin/shop/orders?search=Jana#x') twice while the first runs; then it answers.
   * @output One empty tab, opener null; one POST with the clean path; the address assigned to the tab.
   */
  it('opens the support in a new tab', () => {
    create();
    ctx.dataHandler.post.and.returnValue(NEVER as any);
    service.open('/admin/shop/orders?search=Jana#x');
    service.open('/admin');
    expect(here.open).toHaveBeenCalledOnceWith('', '_blank');
    expect(tab!.opener).toBeNull();
    expect(ctx.dataHandler.post).toHaveBeenCalledTimes(1);
    expect(ctx.dataHandler.post.calls.mostRecent().args).toEqual(['core/support/link', { page: '/admin/shop/orders', lang: jasmine.any(String) as any }]);
    service.opening.set(false);
    ctx.dataHandler.post.and.returnValue(of({ url: 'https://s/help#t', is_direct: true }) as any);
    service.open('/admin');
    expect(tab!.location.assign).toHaveBeenCalledOnceWith('https://s/help#t');
    expect([here.location.assign.calls.count(), service.opening()]).toEqual([0, false]);
  });

  /**
   * @description A blocked tab: the page opens here; a failure closes the empty tab.
   * @input window.open → null; a failing request.
   * @output The address assigned to this window; close().
   */
  it('copes with a blocked tab and a failure', () => {
    create();
    ctx.dataHandler.post.and.returnValue(throwError(() => ({ status: 500 })));
    service.open('/admin');
    expect(tab!.close).toHaveBeenCalledTimes(1);
    tab = null;
    ctx.dataHandler.post.and.returnValue(of({ url: 'https://s/help', is_direct: false }) as any);
    service.open('/admin');
    expect(here.location.assign).toHaveBeenCalledOnceWith('https://s/help');
  });
});
