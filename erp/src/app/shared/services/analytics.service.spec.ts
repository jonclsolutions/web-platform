/**
 * @file analytics.service.spec.ts
 * @path src/app/shared/services/analytics.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AnalyticsService (Google Consent Mode v2): everything denied by
 *   default, consent updates mirrored to the dataLayer as `arguments` objects (what gtag.js
 *   reads, VP-04), gtag loaded only once and only when a measurement id exists AND a VALID
 *   analytics consent was given (GDPR - no tracking script before consent, VP-02), Google
 *   Analytics cookies removed on a refused consent (VP-23).
 * @dependencies
 * - PublicDataService / CookieConsentService stubs with Subjects (validConsent$ / validConsent());
 *   document.head.appendChild spied (no real script request); window.dataLayer reset per test.
 */

import { TestBed } from '@angular/core/testing';
import { BehaviorSubject } from 'rxjs';

import { PublicTextEditorService } from '../../public/text-editor/public-text-editor.service';
import { AnalyticsService } from './analytics.service';
import { PublicDataService } from './public-data.service';
import { CookieConsentService, CookieConsentState } from './cookie-consent.service';

describe('AnalyticsService', () => {
  let service: AnalyticsService;
  let settings$: BehaviorSubject<any>;
  let consent$: BehaviorSubject<CookieConsentState | null>;
  let scripts: HTMLScriptElement[];
  /** dataLayer entries as plain arrays (the service pushes `arguments` objects, like gtag()). */
  const layer = () => ((window as any).dataLayer as ArrayLike<unknown>[]).map(e => Array.from(e));
  const consent = (analytics: boolean): CookieConsentState =>
    ({ necessary: true, functional: false, analytics, marketing: false, timestamp: '', version: 1 });

  beforeEach(() => {
    delete (window as any).dataLayer;
    settings$ = new BehaviorSubject<any>(null);
    consent$ = new BehaviorSubject<CookieConsentState | null>(null);
    scripts = [];
    spyOn(document.head, 'appendChild').and.callFake(<T extends Node>(n: T) => { scripts.push(n as any); return n; });
    const cookieStub = { validConsent$: consent$, validConsent: () => consent$.value };
    TestBed.configureTestingModule({
      providers: [
        { provide: PublicDataService, useValue: { siteSettingsValue$: settings$ } },
        { provide: CookieConsentService, useValue: cookieStub }
      ]
    });
    service = TestBed.inject(AnalyticsService);
  });
  afterEach(() => delete (window as any).dataLayer);

  /**
   * @description Default state denies all storage; without consent no script is loaded even with
   *   a measurement id; init() twice subscribes once.
   * @input init() ×2; settings with google_analytics_id; no consent.
   * @output One 'consent default' entry (an Arguments object, not an array) with all denied +
   *   wait 500; no script.
   */
  it('denies everything by default and loads nothing without consent', () => {
    service.init();
    service.init();
    settings$.next({ settings: { google_analytics_id: 'G-1' } });

    expect(layer().length).toBe(1);
    const raw = (window as any).dataLayer[0];
    expect(Array.isArray(raw)).toBeFalse();
    expect(Object.prototype.toString.call(raw)).toBe('[object Arguments]');
    expect(layer()[0]).toEqual(['consent', 'default', {
      analytics_storage: 'denied', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', wait_for_update: 500
    }]);
    expect(scripts.length).toBe(0);
  });

  /**
   * @description Analytics consent + id → gtag script once with js / config entries; the ad_*
   *   signals stay denied; a later id change does not load a second script.
   * @input consent analytics; id G-1; id G-2.
   * @output 1 script ?id=G-1; consent update granted/denied; config G-1; still 1 script.
   */
  it('loads gtag once after analytics consent', () => {
    service.init();
    consent$.next(consent(true));
    expect(scripts.length).toBe(0);
    settings$.next({ settings: { google_analytics_id: 'G-1' } });

    expect(scripts.length).toBe(1);
    expect(scripts[0].src).toBe('https://www.googletagmanager.com/gtag/js?id=G-1');
    expect(scripts[0].async).toBeTrue();
    expect(layer()).toContain(['consent', 'update', { analytics_storage: 'granted', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied' }]);
    expect(layer()).toContain(['config', 'G-1']);
    expect(layer().some(e => e[0] === 'js' && e[1] instanceof Date)).toBeTrue();

    settings$.next({ settings: { google_analytics_id: 'G-2' } });
    settings$.next({ settings: {} });
    expect(scripts.length).toBe(1);
  });

  /**
   * @description A consent withdrawn while the script is loaded switches it off at once (no signals without
   *   cookies until the page is left); a new consent switches it on again.
   * @input consent, id G-9; consent refused; no valid consent; consent again.
   * @output ga-disable-G-9: false / unset before; true; true; false; one script.
   */
  it('stops a loaded script when the consent is withdrawn', () => {
    const off = () => !!(window as any)['ga-disable-G-9'];
    try {
      service.init();
      settings$.next({ settings: { google_analytics_id: 'G-9' } });
      consent$.next(consent(true));
      expect(off()).toBeFalse();
      consent$.next(consent(false));
      expect(off()).toBeTrue();
      consent$.next(null);
      expect(off()).toBeTrue();
      consent$.next(consent(true));
      expect(off()).toBeFalse();
      expect(scripts.length).toBe(1);
    } finally {
      delete (window as any)['ga-disable-G-9'];
    }
  });

  /**
   * @description Consent without analytics keeps the script away; revoking is pushed as denied.
   * @input id G-1; consent analytics false.
   * @output No script; consent update with analytics_storage 'denied'.
   */
  it('respects refused analytics consent', () => {
    service.init();
    settings$.next({ settings: { google_analytics_id: 'G-1' } });
    consent$.next(consent(false));
    expect(scripts.length).toBe(0);
    expect(layer()[layer().length - 1]).toEqual(['consent', 'update', { analytics_storage: 'denied', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied' }]);
  });

  /**
   * @description A refused (or withdrawn) analytics consent removes the Google Analytics cookies
   *   of the site; other cookies stay.
   * @input Cookies _ga, _ga_ABC, _gid, keep; consent analytics false.
   * @output _ga / _ga_ABC / _gid gone; keep still set.
   */
  it('removes the analytics cookies when the consent is refused', () => {
    const names = ['_ga', '_ga_ABC', '_gid', 'keep_me'];
    names.forEach(n => (document.cookie = `${n}=1; path=/`));
    try {
      service.init();
      consent$.next(consent(false));
      const left = document.cookie.split(';').map(p => p.split('=')[0].trim());
      expect(left).not.toContain('_ga');
      expect(left).not.toContain('_ga_ABC');
      expect(left).not.toContain('_gid');
      expect(left).toContain('keep_me');
    } finally {
      names.forEach(n => (document.cookie = `${n}=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/`));
    }
  });

  /**
   * @description In the visual text editor of the admin nothing runs: no consent state, no script.
   * @input PublicTextEditorService active; init(); id G-1; analytics consent
   * @output no dataLayer, no script
   */
  it('does nothing in the visual text editor', () => {
    Object.defineProperty(TestBed.inject(PublicTextEditorService), 'active', { value: true });
    service.init();
    settings$.next({ settings: { google_analytics_id: 'G-1' } });
    consent$.next(consent(true));
    expect((window as any).dataLayer).toBeUndefined();
    expect(scripts.length).toBe(0);
  });
});
