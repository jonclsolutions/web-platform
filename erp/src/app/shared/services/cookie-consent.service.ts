/**
 * @file cookie-consent.service.ts
 * @path src/app/shared/services/cookie-consent.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages the cookie consent state (localStorage) and provides it to the rest of the
 * application - mainly to the Google Analytics loader (AnalyticsService, driven by
 * `consent$.analytics`) and to `openSettings()`, which reopens the bar in the expanded state.
 *
 *
 * @note Every decision is also recorded on the server (GDPR Art. 7(1) - the consent must be
 * demonstrable, VT-12): `POST /api/cookie-consents` with a random `consentId` (kept with the
 * decision in the browser, so one visitor's decisions can be matched), the version and the
 * categories. Anonymous - no IP address or user agent is stored. Sent with `navigator.sendBeacon`
 * (delivered even when the visitor leaves the page at once; fetch keepalive as the fallback);
 * a failure never blocks the cookie bar - the decision stays valid in the browser.
 * @note Audit of the public part (2026-11, VP-02 / VP-13): a consent is valid only while it is
 * younger than MAX_AGE_DAYS AND was given to the cookie policy in effect - the public
 * configuration sends its marker (`cookie_policy_version`, the newest published version that
 * applies today); a consent of another version asks again. `validConsent$` / `validConsent()`
 * give only a VALID consent - Google Analytics must never start on an expired or outdated one.
 * @dependencies PublicDataService (siteSettingsValue$ - `cookie_policy_version`), environment
 */

import { newUuid } from '../utils/uuid';
import { Injectable, inject } from '@angular/core';
import { BehaviorSubject, Observable, Subject, combineLatest, distinctUntilChanged, map } from 'rxjs';
import { environment } from '../../../environments/environment';
import { migrateLegacyKey } from '../utils/legacy-storage';
import { PublicDataService } from './public-data.service';

/** Optional categories the site really uses. */
export interface CookieConsentCategories {
  analytics: boolean;
}

export interface CookieConsentState extends CookieConsentCategories {
  necessary: true;
  /** Always false - the site has no functional or marketing cookies (the record of the consent keeps the fields). */
  functional: false;
  marketing: false;
  timestamp: string;
  version: number;
  /** Random id of the visitor's consent record on the server (UUID); missing in decisions stored by older versions. */
  consentId?: string;
  /** Cookie policy the consent was given to (marker of the public configuration); null = none was published; missing in older decisions. */
  policyVersion?: number | null;
}

@Injectable({ providedIn: 'root' })
export class CookieConsentService {

  private readonly STORAGE_KEY = 'jsw_cookie_consent';
  /** Former key of the consent - moved to STORAGE_KEY on the first read, so nobody is asked again. */
  private readonly LEGACY_STORAGE_KEY = 'rpsw_cookie_consent';
  /** Raise on any change of what / how data is collected - forces the bar to show again to
   *  everyone, also to those who accepted an older version. */
  private readonly CONSENT_VERSION = 1;
  /** After this many days the consent is invalid and the bar shows again. */
  private readonly MAX_AGE_DAYS = 180;

  private readonly consentSubject = new BehaviorSubject<CookieConsentState | null>(this.readStored());

  /** Marker of the cookie policy in effect: undefined until the public configuration is known, null = none published. */
  private readonly policyVersionSubject = new BehaviorSubject<number | null | undefined>(undefined);

  private readonly publicData = inject(PublicDataService);

  /** Only a VALID consent (fresh, of the current format and cookie policy) - else null (VP-02). */
  readonly validConsent$: Observable<CookieConsentState | null> = combineLatest([this.consentSubject, this.policyVersionSubject]).pipe(
    map(([consent]) => (this.isValid(consent) ? consent : null)),
    distinctUntilChanged()
  );

  private readonly optionalInUseSubject = new BehaviorSubject<boolean>(false);

  /**
   * Whether the site uses anything that needs a consent - Google Analytics is switched on in the company
   * profile. Without it only necessary things are stored: no consent is asked and there is nothing to set
   * (Section 89(3) of Act No. 127/2005 Coll.; Czech data protection authority, FAQ on the cookie bar).
   */
  readonly optionalInUse$: Observable<boolean> = this.optionalInUseSubject.pipe(distinctUntilChanged());

  /** Whether the bar has to ask - optional cookies are in use and no valid consent exists (also after a new cookie policy took effect). */
  readonly decisionNeeded$: Observable<boolean> = combineLatest([this.validConsent$, this.optionalInUse$]).pipe(
    map(([consent, inUse]) => inUse && consent === null),
    distinctUntilChanged()
  );

  /** Current consent state (also an expired / outdated one, which the bar pre-fills) - null until the user decided. */
  readonly consent$ = this.consentSubject.asObservable();

  constructor() {
    // The configuration (cached at bootstrap) carries the marker of the cookie policy in effect.
    this.publicData.siteSettingsValue$.subscribe(data => {
      if (data === null || data === undefined) return;
      const marker = data?.cookie_policy_version;
      this.policyVersionSubject.next(typeof marker === 'number' ? marker : null);
      this.optionalInUseSubject.next(!!data?.settings?.google_analytics_id);
    });
  }

  private readonly openSettingsSubject = new Subject<void>();
  /** Signal for CookieConsentComponent to reopen in the expanded state
   *  (used by the "Cookie settings" button). */
  readonly openSettingsRequested$ = this.openSettingsSubject.asObservable();

  get current(): CookieConsentState | null {
    return this.consentSubject.value;
  }

  /**
   * @description Checks whether the user has a valid stored consent: of the current format, fresh
   *   enough and given to the cookie policy in effect (while the marker is not known yet, the
   *   policy is not compared).
   */
  hasValidConsent(): boolean {
    return this.isValid(this.current);
  }

  /**
   * @description The stored consent when it is valid, else null - what Google Analytics may use.
   * @returns CookieConsentState | null
   */
  validConsent(): CookieConsentState | null {
    return this.isValid(this.current) ? this.current : null;
  }

  /**
   * @description Validity of a consent (format version, age, cookie policy).
   * @param c Stored consent.
   * @returns boolean
   */
  private isValid(c: CookieConsentState | null): boolean {
    if (!c || c.version !== this.CONSENT_VERSION) return false;

    const ageMs = Date.now() - new Date(c.timestamp).getTime();
    const maxAgeMs = this.MAX_AGE_DAYS * 24 * 60 * 60 * 1000;
    if (!(ageMs < maxAgeMs)) return false;

    const policy = this.policyVersionSubject.value;
    return policy === undefined || policy === null || c.policyVersion === policy;
  }

  /**
   * @description Stores the consent with the given categories (necessary ones are always included).
   * @param categories State of the optional categories.
   */
  save(categories: CookieConsentCategories): void {
    const state: CookieConsentState = {
      necessary: true,
      functional: false,
      analytics: categories.analytics,
      marketing: false,
      timestamp: new Date().toISOString(),
      version: this.CONSENT_VERSION,
      consentId: this.current?.consentId ?? newUuid(),
      policyVersion: this.policyVersionSubject.value ?? null,
    };

    try {
      localStorage.setItem(this.STORAGE_KEY, JSON.stringify(state));
    } catch {
      // localStorage unavailable (e.g. strict private mode) - the consent then
      // does not persist between visits, the bar shows again.
    }

    this.consentSubject.next(state);
    this.record(state);
  }

  /** Shortcut for the "Accept all" button. */
  acceptAll(): void {
    this.save({ analytics: true });
  }

  /** Shortcut for the "Necessary only" button. */
  rejectNonEssential(): void {
    this.save({ analytics: false });
  }

  /**
   * @description Requests reopening the bar in the expanded (settings) state.
   *              Called from the "Cookie settings" button.
   */
  openSettings(): void {
    this.openSettingsSubject.next();
  }

  /**
   * @description Sends the decision to the server as the proof of consent - fire and forget.
   * @param state Stored decision.
   */
  private record(state: CookieConsentState): void {
    const url = `${environment.base_api_url}/cookie-consents`;
    const body = JSON.stringify({
      consent_id: state.consentId,
      version: state.version,
      policy_version_id: state.policyVersion ?? null,
      functional: state.functional,
      analytics: state.analytics,
      marketing: state.marketing,
    });
    try {
      const queued = typeof navigator.sendBeacon === 'function'
        && navigator.sendBeacon(url, new Blob([body], { type: 'application/json' }));
      if (!queued) {
        fetch(url, { method: 'POST', body, keepalive: true, headers: { 'Content-Type': 'application/json', Accept: 'application/json' } })
          .catch(() => { /* offline / blocked - the decision stays valid in the browser */ });
      }
    } catch {
      // Beacon / fetch unavailable - recording the proof must never break the cookie bar.
    }
  }

  private readStored(): CookieConsentState | null {
    try {
      migrateLegacyKey(localStorage, this.STORAGE_KEY, this.LEGACY_STORAGE_KEY);
      const raw = localStorage.getItem(this.STORAGE_KEY);
      return raw ? JSON.parse(raw) as CookieConsentState : null;
    } catch {
      return null;
    }
  }
}
