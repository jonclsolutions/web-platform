/**
 * @file booking-public.service.spec.ts
 * @path src/app/apps/booking/public/booking-public.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of BookingPublicService and bookingMaintenanceGuard: every request in the
 *   language of the page and without the admin session, the encoded references, an answer 503
 *   leading to the maintenance page with the address to come back to, the guard of the layout and
 *   the addresses the maintenance page may return to.
 * @dependencies createPublicPageContext (PublicDataService / LocalizationService stubs); Router spied.
 */

import { TestBed } from '@angular/core/testing';
import { ActivatedRouteSnapshot, Router, RouterStateSnapshot, UrlTree } from '@angular/router';
import { Observable, firstValueFrom, of, throwError } from 'rxjs';
import { BOOKING_MAINTENANCE_URL, BookingPublicService, bookingMaintenanceGuard, isBookingEmbedPath, isBookingReturnPath } from './booking-public.service';
import { PublicPageContext, createPublicPageContext } from '../../../../testing/public-test-helpers';
import { SKIP_ADMIN_AUTH } from '../../../core/interceptors/skip-admin-auth';

describe('BookingPublicService', () => {
  let ctx: PublicPageContext;
  let service: BookingPublicService;
  let router: Router;

  beforeEach(() => {
    ctx = createPublicPageContext({ lang: 'en' });
    TestBed.configureTestingModule({ providers: ctx.providers });
    service = TestBed.inject(BookingPublicService);
    router = TestBed.inject(Router);
    spyOn(router, 'navigate').and.resolveTo(true);
  });

  /**
   * @description The GET requests carry the language and skip the admin session; references are
   *   encoded; a length is sent only when chosen.
   * @input events(); event('a b'); availability with / without duration; cancelInfo('t').
   * @output get('booking/public/events', {lang:'en'}, undefined, context SKIP_ADMIN_AUTH) …
   */
  it('asks the API in the language of the page', async () => {
    ctx.publicData.get.and.returnValue(of([]));
    await firstValueFrom(service.events());
    let [endpoint, params, headers, context] = ctx.publicData.get.calls.mostRecent().args;
    expect(endpoint).toBe('booking/public/events');
    expect(params).toEqual({ lang: 'en' });
    expect(headers).toBeUndefined();
    expect(context.get(SKIP_ADMIN_AUTH)).toBeTrue();

    await firstValueFrom(service.event('a b'));
    expect(ctx.publicData.get.calls.mostRecent().args[0]).toBe('booking/public/events/a%20b');

    await firstValueFrom(service.availability('kurz', '2026-12-01', '2026-12-31', 60, 2));
    [endpoint, params] = ctx.publicData.get.calls.mostRecent().args;
    expect(endpoint).toBe('booking/public/events/kurz/availability');
    expect(params).toEqual({ from: '2026-12-01', to: '2026-12-31', persons: '2', duration: '60' });
    await firstValueFrom(service.availability('kurz', '2026-12-01', '2026-12-31', null, 1));
    expect(ctx.publicData.get.calls.mostRecent().args[1]).toEqual({ from: '2026-12-01', to: '2026-12-31', persons: '1' });

    await firstValueFrom(service.cancelInfo('t'));
    expect(ctx.publicData.get.calls.mostRecent().args.slice(0, 2)).toEqual(['booking/public/cancel/t', { lang: 'en' }]);
  });

  /**
   * @description The list and the events are remembered per language (shown at once on the way
   *   back); an event answered 404 is forgotten.
   * @input Nothing asked; events() and event('kurz') answered in en; the language cz; event('kurz') 404.
   * @output null before; the answers after; null in cz; after the 404 null again in en.
   */
  it('remembers the list and the events per language', async () => {
    expect(service.cachedEvents()).toBeNull();
    expect(service.cachedEvent('kurz')).toBeNull();
    const list = [{ ref: 'kurz' }];
    const event = { ref: 'kurz', name: 'Course' };
    ctx.publicData.get.and.returnValue(of(list));
    await firstValueFrom(service.events());
    ctx.publicData.get.and.returnValue(of(event));
    await firstValueFrom(service.event('kurz'));
    expect(service.cachedEvents() as unknown).toEqual(list);
    expect(service.cachedEvent('kurz') as unknown).toEqual(event);

    ctx.localization.setLanguage('cz');
    expect(service.cachedEvents()).toBeNull();
    expect(service.cachedEvent('kurz')).toBeNull();

    ctx.localization.setLanguage('en');
    ctx.publicData.get.and.returnValue(throwError(() => ({ status: 500 })));
    await expectAsync(firstValueFrom(service.event('kurz'))).toBeRejected();
    expect(service.cachedEvent('kurz') as unknown).toEqual(event);
    ctx.publicData.get.and.returnValue(throwError(() => ({ status: 404 })));
    await expectAsync(firstValueFrom(service.event('kurz'))).toBeRejected();
    expect(service.cachedEvent('kurz')).toBeNull();
  });

  /**
   * @description Free times are remembered per event, range, length and persons (any language);
   *   sending a reservation forgets the times of that event only.
   * @input availability(kurz, Dec, 60, 2) and (jiny, Dec, null, 1) answered; book('kurz').
   * @output cached for the same arguments (also in cz), null for other persons; after book kurz
   *   null, jiny kept.
   */
  it('remembers the free times until a reservation is sent', async () => {
    const answer = { accepting: true, days: [] };
    ctx.publicData.get.and.returnValue(of(answer));
    await firstValueFrom(service.availability('kurz', '2026-12-01', '2026-12-31', 60, 2));
    await firstValueFrom(service.availability('jiny', '2026-12-01', '2026-12-31', null, 1));
    ctx.localization.setLanguage('cz');
    expect(service.cachedAvailability('kurz', '2026-12-01', '2026-12-31', 60, 2) as unknown).toEqual(answer);
    expect(service.cachedAvailability('kurz', '2026-12-01', '2026-12-31', 60, 3)).toBeNull();

    await firstValueFrom(service.book('kurz', {}));
    expect(service.cachedAvailability('kurz', '2026-12-01', '2026-12-31', 60, 2)).toBeNull();
    expect(service.cachedAvailability('jiny', '2026-12-01', '2026-12-31', null, 1) as unknown).toEqual(answer);
  });

  /**
   * @description POST requests: the reservation and cancelling carry the language, without the
   *   admin session.
   * @input book('kurz', {name}); cancel('t').
   * @output post(…/reservations, {name, lang:'en'}); post(cancel/t, {lang:'en'}); context SKIP_ADMIN_AUTH.
   */
  it('sends a reservation and a cancellation in the language of the page', async () => {
    await firstValueFrom(service.book('kurz', { name: 'Jana' }));
    let [endpoint, body, headers, context] = ctx.publicData.post.calls.mostRecent().args;
    expect(endpoint).toBe('booking/public/events/kurz/reservations');
    expect(body).toEqual({ name: 'Jana', lang: 'en' });
    expect(headers).toBeUndefined();
    expect(context.get(SKIP_ADMIN_AUTH)).toBeTrue();

    await firstValueFrom(service.cancel('t'));
    [endpoint, body] = ctx.publicData.post.calls.mostRecent().args;
    expect(endpoint).toBe('booking/public/cancel/t');
    expect(body).toEqual({ lang: 'en' });
  });

  /**
   * @description An answer 503 leads to the maintenance page with the current address (only an
   *   address of the reservations); other errors and the maintenance page itself stay.
   * @input 503 on /booking/link/abc; 503 on /other; 503 on the maintenance page; 500; an empty error.
   * @output navigate(maintenance, {return: '/booking/link/abc'}); navigate(maintenance, {}); nothing;
   *   nothing; on /booking/embed/kurz no navigation, the signal maintenance true
   *   (isBookingEmbedPath: /booking/embed yes, /booking/embedx and /booking no).
   */
  it('leaves for the maintenance page on 503', async () => {
    const url = spyOnProperty(router, 'url', 'get');
    ctx.publicData.get.and.returnValue(throwError(() => ({ status: 503 })));

    url.and.returnValue('/cs/booking/link/abc?x=1');
    await expectAsync(firstValueFrom(service.event('abc'))).toBeRejected();
    expect(router.navigate).toHaveBeenCalledWith([BOOKING_MAINTENANCE_URL], { queryParams: { return: '/booking/link/abc' } });

    url.and.returnValue('/cs/other');
    await expectAsync(firstValueFrom(service.events())).toBeRejected();
    expect(router.navigate).toHaveBeenCalledWith([BOOKING_MAINTENANCE_URL], {});

    (router.navigate as jasmine.Spy).calls.reset();
    url.and.returnValue('/cs/booking/maintenance');
    await expectAsync(firstValueFrom(service.events())).toBeRejected();
    ctx.publicData.post.and.returnValue(throwError(() => ({ status: 500 })));
    url.and.returnValue('/cs/booking');
    await expectAsync(firstValueFrom(service.cancel('t'))).toBeRejected();
    ctx.publicData.post.and.returnValue(throwError(() => null));
    await expectAsync(firstValueFrom(service.book('kurz', {}))).toBeRejected();
    expect(router.navigate).not.toHaveBeenCalled();

    // an embedded page never leaves its frame: its layout shows the notice
    expect(service.maintenance()).toBeFalse();
    url.and.returnValue('/cs/booking/embed/kurz');
    await expectAsync(firstValueFrom(service.events())).toBeRejected();
    expect(router.navigate).not.toHaveBeenCalled();
    expect(service.maintenance()).toBeTrue();
    expect([isBookingEmbedPath('/booking/embed'), isBookingEmbedPath('/booking/embedx'), isBookingEmbedPath('/booking')]).toEqual([true, false, false]);
  });

  /**
   * @description Addresses the maintenance page may return to.
   * @input /booking, /booking/link/abc, /booking/maintenance, //evil.com, /booking/../x, /shop, 5.
   * @output true, true, false, false, false, false, false.
   */
  it('accepts only addresses of the reservations to return to', () => {
    expect(isBookingReturnPath('/booking')).toBeTrue();
    expect(isBookingReturnPath('/booking/link/abc')).toBeTrue();
    expect(isBookingReturnPath('/booking/maintenance')).toBeFalse();
    expect(isBookingReturnPath('//evil.com')).toBeFalse();
    expect(isBookingReturnPath('/booking/../x')).toBeFalse();
    expect(isBookingReturnPath('/shop')).toBeFalse();
    expect(isBookingReturnPath(5)).toBeFalse();
  });
});

describe('bookingMaintenanceGuard', () => {
  let ctx: PublicPageContext;

  beforeEach(() => {
    ctx = createPublicPageContext();
    TestBed.configureTestingModule({ providers: ctx.providers });
  });

  /**
   * @description Runs the guard for an address.
   * @param url Address being opened.
   */
  const run = (url: string) => TestBed.runInInjectionContext(() =>
    bookingMaintenanceGuard({} as ActivatedRouteSnapshot, { url } as RouterStateSnapshot)) as Observable<boolean | UrlTree>;

  /**
   * @description On → the page opens; off → the maintenance page with the address to return to
   *   (none for an address outside the reservations); an error of the status → the page opens.
   * @input is_booking_active true; false on /cs/booking/cancel/x; false on /cs/x; no status; error.
   * @output true; UrlTree /booking/maintenance?return=%2Fbooking%2Fcancel%2Fx; …/maintenance; true; true.
   */
  it('sends the visitors to the maintenance page while the reservations are off', async () => {
    const router = TestBed.inject(Router);
    ctx.publicData.getFresh.and.returnValue(of({ is_booking_active: true }));
    expect(await firstValueFrom(run('/cs/booking'))).toBeTrue();
    expect(ctx.publicData.getFresh).toHaveBeenCalledWith('booking/public/status');

    ctx.publicData.getFresh.and.returnValue(of({ is_booking_active: false }));
    const tree = await firstValueFrom(run('/cs/booking/cancel/x'));
    expect(router.serializeUrl(tree as UrlTree)).toContain('/booking/maintenance?return=%2Fbooking%2Fcancel%2Fx');
    const plain = await firstValueFrom(run('/cs/x'));
    expect(router.serializeUrl(plain as UrlTree)).not.toContain('return');

    ctx.publicData.getFresh.and.returnValue(of(null));
    expect(await firstValueFrom(run('/cs/booking'))).toBeTrue();

    ctx.publicData.getFresh.and.returnValue(throwError(() => new Error('down')));
    expect(await firstValueFrom(run('/cs/booking'))).toBeTrue();
  });
});
