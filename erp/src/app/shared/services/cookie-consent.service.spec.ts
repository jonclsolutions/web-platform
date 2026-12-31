/**
 * @file cookie-consent.service.spec.ts
 * @path src/app/shared/services/cookie-consent.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of CookieConsentService (GDPR / ePrivacy consent): stored consent is
 *   restored, consent validity (version, 180 day expiry and the cookie policy in effect - VP-02 /
 *   VP-13), save / accept all / reject non-essential, storage failures, the "open settings"
 *   request stream and the server record of every decision (VT-12: beacon / fetch fallback, one
 *   consent id per visitor, the policy version, never breaking).
 * @dependencies
 * - Real localStorage ('jsw_cookie_consent' cleared around tests); jasmine.clock() mockDate;
 *   navigator.sendBeacon / window.fetch spied (no request leaves the test); PublicDataService
 *   stub whose siteSettingsValue$ carries `cookie_policy_version`.
 */

import { TestBed } from '@angular/core/testing';
import { BehaviorSubject } from 'rxjs';
import { CookieConsentService, CookieConsentState } from './cookie-consent.service';
import { PublicDataService } from './public-data.service';

const KEY = 'jsw_cookie_consent';

describe('CookieConsentService', () => {
  /** Public configuration seen by the service (null = not loaded yet). */
  let settings$: BehaviorSubject<any>;

  /** Creates a fresh service (reads the storage in its field initializer). */
  const create = () => {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({ providers: [{ provide: PublicDataService, useValue: { siteSettingsValue$: settings$ } }] });
    return TestBed.inject(CookieConsentService);
  };

  let beacon: jasmine.Spy;

  beforeEach(() => {
    localStorage.removeItem(KEY);
    settings$ = new BehaviorSubject<any>(null);
    beacon = spyOn(navigator, 'sendBeacon').and.returnValue(true);
  });

  /** JSON body of a beacon call. */
  const beaconBody = (call: number) => (beacon.calls.argsFor(call)[1] as Blob).text().then(t => JSON.parse(t));
  afterEach(() => {
    localStorage.removeItem(KEY);
    jasmine.clock().uninstall();
  });

  /**
   * @description No consent → invalid; broken stored JSON → no consent; other version → invalid.
   * @input Empty storage; '{broken'; stored version 0.
   * @output current null + invalid; null; invalid.
   */
  it('treats missing, broken and outdated consent as not given', () => {
    expect(create().current).toBeNull();
    expect(create().hasValidConsent()).toBeFalse();

    localStorage.setItem(KEY, '{broken');
    expect(create().current).toBeNull();

    localStorage.setItem(KEY, JSON.stringify({ necessary: true as const, functional: false as const, analytics: true, marketing: false as const, timestamp: new Date().toISOString(), version: 0 }));
    expect(create().hasValidConsent()).toBeFalse();
  });

  /**
   * @description A consent stored under the former key 'rpsw_cookie_consent' is moved to the
   *   current key, so the visitor is not asked again.
   * @input rpsw_cookie_consent = a valid stored consent; new service.
   * @output current restored (analytics true); stored under KEY; former key removed.
   */
  it('keeps a consent stored under the former key', () => {
    const stored = { necessary: true as const, functional: false, analytics: true, marketing: false, timestamp: new Date().toISOString(), version: 0 };
    localStorage.setItem('rpsw_cookie_consent', JSON.stringify(stored));
    expect(create().current?.analytics).toBeTrue();
    expect(localStorage.getItem(KEY)).not.toBeNull();
    expect(localStorage.getItem('rpsw_cookie_consent')).toBeNull();
  });

  /**
   * @description save() stores the choice with timestamp + version and emits it; it is valid for
   *   180 days; acceptAll / rejectNonEssential set the analytics, functional and marketing stay false.
   * @input save({analytics false}) on 2026-01-01; +179 d; +181 d.
   * @output Stored + emitted state, necessary always true; valid, valid, invalid; restored by a
   *   new instance; acceptAll → analytics true only; reject → all false.
   */
  it('saves consent and expires it after 180 days', () => {
    jasmine.clock().install();
    jasmine.clock().mockDate(new Date('2026-01-01T00:00:00Z'));
    const service = create();
    const emitted: any[] = [];
    service.consent$.subscribe(c => emitted.push(c));

    service.save({ analytics: false });
    const state: CookieConsentState = { necessary: true, functional: false, analytics: false, marketing: false, timestamp: '2026-01-01T00:00:00.000Z', version: 1, consentId: service.current!.consentId, policyVersion: null };
    expect(state.consentId).toMatch(/^[0-9a-f-]{36}$/);
    expect(service.current).toEqual(state);
    expect(emitted).toEqual([null, state]);
    expect(JSON.parse(localStorage.getItem(KEY)!)).toEqual(state);
    expect(create().current).toEqual(state);

    jasmine.clock().tick(179 * 86400000);
    expect(service.hasValidConsent()).toBeTrue();
    jasmine.clock().tick(2 * 86400000);
    expect(service.hasValidConsent()).toBeFalse();

    service.acceptAll();
    expect([service.current!.functional, service.current!.analytics, service.current!.marketing]).toEqual([false, true, false]);
    service.rejectNonEssential();
    expect([service.current!.functional, service.current!.analytics, service.current!.marketing]).toEqual([false, false, false]);
  });

  /**
   * @description A consent is valid only for the cookie policy in effect: given to version 3, it
   *   stays valid while the configuration is not known or says 3 (or none is published); a newer
   *   policy (4) makes it invalid - validConsent() / validConsent$ give null and decisionNeeded$
   *   asks again; a new decision is stored with policy 4 and is valid. The plain consent$ keeps
   *   the stored decision (the bar pre-fills it).
   * @input Stored consent policyVersion 3; configuration unknown → 3 → 4; save() after that.
   * @output valid, valid, invalid (validConsent$ [state, null], decisionNeeded$ [false, true]);
   *   new decision policyVersion 4 valid (decisionNeeded$ false).
   */
  it('asks again when a new cookie policy takes effect', () => {
    const stored: CookieConsentState = { necessary: true, functional: false, analytics: true, marketing: false, timestamp: new Date().toISOString(), version: 1, consentId: 'c1', policyVersion: 3 };
    localStorage.setItem(KEY, JSON.stringify(stored));
    const service = create();
    expect(service.hasValidConsent()).toBeTrue();
    const valid: (CookieConsentState | null)[] = [];
    const needed: boolean[] = [];
    service.validConsent$.subscribe(c => valid.push(c));
    service.decisionNeeded$.subscribe(n => needed.push(n));

    settings$.next({ settings: { google_analytics_id: 'G-1' }, cookie_policy_version: 3 });
    expect(service.validConsent()).toEqual(stored);
    settings$.next({ settings: { google_analytics_id: 'G-1' }, cookie_policy_version: null });
    expect(service.hasValidConsent()).toBeTrue();

    settings$.next({ settings: { google_analytics_id: 'G-1' }, cookie_policy_version: 4 });
    expect(service.hasValidConsent()).toBeFalse();
    expect(service.validConsent()).toBeNull();
    expect(service.current).toEqual(stored);
    expect(valid).toEqual([stored, null]);
    expect(needed).toEqual([false, true]);

    service.save({ analytics: true });
    expect(service.current!.policyVersion).toBe(4);
    expect(service.current!.consentId).toBe('c1');
    expect(service.hasValidConsent()).toBeTrue();
    expect(needed).toEqual([false, true, false]);
  });

  /**
   * @description Without Google Analytics only necessary things are stored - no consent is asked; the question
   *   comes with the ID and goes away when it is switched off again.
   * @input No consent; configuration unknown, without the ID, with it, without it.
   * @output decisionNeeded$ [false, true, false]; optionalInUse$ the same.
   */
  it('asks only while Google Analytics is switched on', () => {
    const service = create();
    const needed: boolean[] = [];
    const inUse: boolean[] = [];
    service.decisionNeeded$.subscribe(n => needed.push(n));
    service.optionalInUse$.subscribe(n => inUse.push(n));
    settings$.next({ settings: { google_analytics_id: null }, cookie_policy_version: 1 });
    settings$.next({ settings: { google_analytics_id: 'G-1' }, cookie_policy_version: 1 });
    settings$.next({ settings: {}, cookie_policy_version: 1 });
    expect(needed).toEqual([false, true, false]);
    expect(inUse).toEqual([false, true, false]);
  });

  /**
   * @description A storage that refuses writes (private mode / quota) does not break the
   *   in-memory consent; openSettings notifies subscribers.
   * @input setItem throws; acceptAll(); openSettings().
   * @output current.analytics true; settings request received.
   */
  it('works without writable storage and forwards settings requests', () => {
    const service = create();
    spyOn(localStorage, 'setItem').and.throwError('QuotaExceeded');
    service.acceptAll();
    expect(service.current!.analytics).toBeTrue();

    let requested = 0;
    service.openSettingsRequested$.subscribe(() => requested++);
    service.openSettings();
    expect(requested).toBe(1);
  });

  /**
   * @description Every decision is recorded on the server: beacon to /api/cookie-consents with a
   *   UUID consent id (the same for all decisions of the visitor, kept in the stored state), the
   *   version, the cookie policy (marker of the configuration) and the categories - nothing else.
   * @input Configuration with cookie_policy_version 7; acceptAll(); rejectNonEssential(); a new
   *   service instance (reload) + acceptAll().
   * @output 3 beacons to '/api/cookie-consents' (application/json); bodies with one UUID consent_id,
   *   version 1, policy_version_id 7 and the categories; stored consentId = that id.
   */
  it('records every decision anonymously on the server', async () => {
    settings$.next({ settings: {}, cookie_policy_version: 7 });
    const service = create();
    service.acceptAll();
    service.rejectNonEssential();
    create().acceptAll();

    expect(beacon).toHaveBeenCalledTimes(3);
    expect(beacon.calls.argsFor(0)[0]).toBe('/api/cookie-consents');
    expect((beacon.calls.argsFor(0)[1] as Blob).type).toBe('application/json');
    const [first, second, third] = await Promise.all([beaconBody(0), beaconBody(1), beaconBody(2)]);
    expect(first).toEqual({ consent_id: jasmine.stringMatching(/^[0-9a-f-]{36}$/), version: 1, policy_version_id: 7, functional: false, analytics: true, marketing: false });
    expect(second).toEqual({ ...first, analytics: false });
    expect(third.consent_id).toBe(first.consent_id);
    expect(JSON.parse(localStorage.getItem(KEY)!).consentId).toBe(first.consent_id);
  });

  /**
   * @description A refused beacon falls back to fetch keepalive; a failing fetch, a throwing
   *   beacon and a browser without randomUUID never break the decision.
   * @input sendBeacon → false (fetch rejects); sendBeacon throws; randomUUID missing.
   * @output fetch POST keepalive JSON; consent stored each time; a v4 UUID generated.
   */
  it('falls back to fetch and never breaks the cookie bar', async () => {
    const fetchSpy = spyOn(window, 'fetch').and.returnValue(Promise.reject(new Error('offline')));
    beacon.and.returnValue(false);
    const service = create();
    service.acceptAll();
    const [url, init] = fetchSpy.calls.mostRecent().args as [string, RequestInit];
    expect(url).toBe('/api/cookie-consents');
    expect(init).toEqual(jasmine.objectContaining({ method: 'POST', keepalive: true }));
    expect(JSON.parse(init.body as string).analytics).toBeTrue();
    await Promise.resolve();

    beacon.and.throwError('blocked');
    service.rejectNonEssential();
    expect(service.current!.analytics).toBeFalse();

    localStorage.removeItem(KEY);
    beacon.and.returnValue(true);
    const randomUUID = crypto.randomUUID;
    (crypto as any).randomUUID = undefined;
    try {
      create().acceptAll();
    } finally {
      (crypto as any).randomUUID = randomUUID;
    }
    expect(JSON.parse(localStorage.getItem(KEY)!).consentId).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
  });
});
