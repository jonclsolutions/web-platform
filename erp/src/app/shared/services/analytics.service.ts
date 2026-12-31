/**
 * @file analytics.service.ts
 * @path src/app/shared/services/analytics.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Injects Google Analytics 4 (gtag.js) dynamically and drives Google Consent Mode v2.
 * @note No GA script hard-coded in index.html - respects the user's consent (see
 * CookieConsentService) and whether a Measurement ID is set at all (see
 * SiteSetting.google_analytics_id - one ID for the whole domain, company profile in the admin,
 * tab "Sociální sítě a měření"). Started by the public layouts of the website and the e-shop.
 *
 * @dependencies
 * - PublicDataService: Source of `google_analytics_id` (from the cache filled at bootstrap).
 * - CookieConsentService: Source of the current cookie consent state.
 *
 * @note Procedure recommended by Google (Consent Mode v2):
 * 1) The default state (denied) is set AT ONCE on start - before anything else can happen,
 *    regardless of whether the Measurement ID is known yet.
 * 2) The gtag.js script is injected only when BOTH conditions are met: the Measurement ID is
 *    known AND the user accepted the "Analytics" category.
 * 3) On any further consent change a `consent update` signal is sent - the script is not removed;
 *    a withdrawn consent switches it off (`ga-disable-<ID>`), a new one on again.
 * @note Off in the visual text editor of the admin (PublicTextEditorService.active): a look of
 *   the administrator into the editor is not a visit - no script, no consent state.
 * @note Audit of the public part (2026-11):
 *   - only a VALID consent counts (CookieConsentService.validConsent$ - fresh and given to the
 *     cookie policy in effect); an expired / outdated one is "no consent" until the visitor
 *     decides again (VP-02);
 *   - every command goes to the dataLayer as an `arguments` object, exactly like Google's
 *     `gtag()` - an array is ignored by gtag.js, so consent mode and `config` never applied (VP-04);
 *   - a withdrawn analytics consent also removes the Google Analytics cookies (`_ga`, `_ga_*`,
 *     `_gid`) of this site (VP-23).
 */

import { Injectable, inject } from '@angular/core';
import { PublicDataService } from './public-data.service';
import { CookieConsentService, CookieConsentState } from './cookie-consent.service';
import { PublicTextEditorService } from '../../public/text-editor/public-text-editor.service';

@Injectable({ providedIn: 'root' })
export class AnalyticsService {

  private publicDataService = inject(PublicDataService);
  /** Visual text editor of the admin - no analytics at all there. */
  private textEditor = inject(PublicTextEditorService);
  private cookieConsentService = inject(CookieConsentService);

  private measurementId: string | null = null;
  private gaLoaded = false;

  /**
   * @description Whether gtag.js is in this document - then every change of the address (also of
   *   a single-page navigation) goes to Google Analytics with the whole URL (enhanced measurement
   *   "page changes based on browser history events"). A page whose address carries a secret
   *   (a secret link) opens as a new document instead, without the script.
   */
  get isLoaded(): boolean {
    return this.gaLoaded;
  }
  private initialized = false;

  /**
   * @description Starts tracking the default consent state and reacts to the Measurement ID
   *              arriving / consent changes. Call once on application start (see
   *              WebLayoutComponent, ShopLayoutComponent) - calling it again is safe, the
   *              second call is ignored.
   */
  init(): void {
    if (this.initialized || this.textEditor.active) return;
    this.initialized = true;

    // 1) Default state AT ONCE, without waiting for anything else.
    this.setDefaultConsentState();

    // 2) Once the site settings arrive (from the cache filled at bootstrap, see
    //    AppBootstrapService), read the Measurement ID and try loading.
    this.publicDataService.siteSettingsValue$.subscribe(data => {
      const id = data?.settings?.google_analytics_id || null;
      if (id && id !== this.measurementId) {
        this.measurementId = id;
        this.maybeLoadGtag();
      }
    });

    // 3) React to (any) change of the VALID consent - also repeated.
    this.cookieConsentService.validConsent$.subscribe(consent => {
      this.updateConsentState(consent);
      this.switchCollecting(!!consent?.analytics);
      if (consent && !consent.analytics) this.clearAnalyticsCookies();
      this.maybeLoadGtag();
    });
  }

  /**
   * @description Sets the default (denied) state of all 4 Consent Mode v2 signals.
   *              `wait_for_update` gives gtag.js 500 ms to wait for a consent update before
   *              sending the first data - a small safeguard against a race condition.
   */
  private setDefaultConsentState(): void {
    this.gtag('consent', 'default', {
      analytics_storage: 'denied',
      ad_storage: 'denied',
      ad_user_data: 'denied',
      ad_personalization: 'denied',
      wait_for_update: 500,
    });
  }

  /**
   * @description Updates the Consent Mode signals by the current consent state.
   *              Only analytics_storage follows the visitor; advertising is never allowed (the site has none).
   */
  private updateConsentState(consent: CookieConsentState | null): void {
    if (!consent) return;

    this.gtag('consent', 'update', {
      analytics_storage: consent.analytics ? 'granted' : 'denied',
      ad_storage: 'denied',
      ad_user_data: 'denied',
      ad_personalization: 'denied',
    });
  }

  /**
   * @description Stops gtag.js already loaded in this document at once when the consent is withdrawn or runs
   *   out - without it the script would go on sending signals without cookies until the page is left.
   * @param allowed The visitor agrees with analytics.
   */
  private switchCollecting(allowed: boolean): void {
    if (this.gaLoaded && this.measurementId) (window as any)[`ga-disable-${this.measurementId}`] = !allowed;
  }

  /**
   * @description Injects the gtag.js script if (and only if) the Measurement ID is known and the
   *              user accepted analytics cookies. Injected at most once (see `gaLoaded`).
   */
  private maybeLoadGtag(): void {
    if (this.gaLoaded) return;
    if (!this.measurementId) return;
    if (!this.cookieConsentService.validConsent()?.analytics) return;

    this.gaLoaded = true;
    this.injectScript(this.measurementId);
  }

  private injectScript(measurementId: string): void {
    const script = document.createElement('script');
    script.async = true;
    script.src = `https://www.googletagmanager.com/gtag/js?id=${measurementId}`;
    document.head.appendChild(script);

    this.gtag('js', new Date());
    this.gtag('config', measurementId);
  }

  /**
   * @description Deletes the Google Analytics cookies of this site (`_ga`, `_ga_<id>`, `_gid`) -
   *   for the host and its parent domains, where gtag.js puts them.
   */
  private clearAnalyticsCookies(): void {
    const names = document.cookie.split(';').map(part => part.split('=')[0].trim())
      .filter(name => name === '_gid' || name === '_ga' || name.startsWith('_ga_'));
    if (names.length === 0) return;
    const parts = location.hostname.split('.');
    const domains = [''];
    for (let i = 0; i < parts.length - 1; i++) domains.push('; domain=.' + parts.slice(i).join('.'));
    for (const name of names) {
      for (const domain of domains) {
        document.cookie = `${name}=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/${domain}`;
      }
    }
  }

  /**
   * @description The `gtag()` of Google: pushes its `arguments` object - gtag.js processes only
   *   those, an array is ignored (VP-04).
   * @param _args Command and its parameters.
   */
  private gtag(..._args: unknown[]): void {
    const win = window as any;
    win.dataLayer = win.dataLayer || [];
    // eslint-disable-next-line prefer-rest-params
    win.dataLayer.push(arguments);
  }
}
