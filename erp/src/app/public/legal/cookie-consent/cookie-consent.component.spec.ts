/**
 * @file cookie-consent.component.spec.ts
 * @path src/app/public/legal/cookie-consent/cookie-consent.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the cookie consent banner (GDPR / ePrivacy): shown until a valid consent
 *   exists (also again when a new cookie policy takes effect, VP-13), accept all / necessary only /
 *   custom settings saved through CookieConsentService, the settings panel pre-filled with the
 *   current choice and re-opened on request.
 * @dependencies
 * - createPublicPageContext; real CookieConsentService (localStorage key cleared around tests).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';

import { PublicTextEditorService } from '../../text-editor/public-text-editor.service';
import { CookieConsentComponent } from './cookie-consent.component';
import { CookieConsentService } from '../../../shared/services/cookie-consent.service';
import { createPublicPageContext } from '../../../../testing/public-test-helpers';

describe('CookieConsentComponent', () => {
  let fixture: ComponentFixture<CookieConsentComponent>;
  let consent: CookieConsentService;
  let ctx: ReturnType<typeof createPublicPageContext>;
  const t = { title: 'Cookies', btn_accept_all: 'Accept all', btn_necessary_only: 'Necessary', btn_settings: 'Settings', btn_save_settings: 'Save', btn_back: 'Back' };
  const visible = () => !!fixture.nativeElement.textContent.includes('Cookies');

  /** Creates the banner after the storage was prepared. */
  function create(): void {
    ctx = createPublicPageContext({ translations: { cookie_consent: t }, settings: { settings: { google_analytics_id: 'G-1' } } });
    TestBed.configureTestingModule({ imports: [CookieConsentComponent], providers: ctx.providers });
    consent = TestBed.inject(CookieConsentService);
    fixture = TestBed.createComponent(CookieConsentComponent);
    fixture.detectChanges();
  }

  beforeEach(() => localStorage.removeItem('jsw_cookie_consent'));
  afterEach(() => localStorage.removeItem('jsw_cookie_consent'));

  /**
   * @description No consent → banner shown; accept all stores everything and hides it.
   * @input Empty storage; acceptAll().
   * @output visible; consent analytics true, marketing false; hidden.
   */
  it('asks for consent and accepts all', () => {
    create();
    expect(fixture.componentInstance.visible).toBeTrue();
    expect(visible()).toBeTrue();
    fixture.componentInstance.acceptAll();
    fixture.detectChanges();
    expect(consent.current!.analytics).toBeTrue();
    expect(consent.current!.marketing).toBeFalse();
    expect(visible()).toBeFalse();
  });

  /**
   * @description Without Google Analytics nothing needs a consent - no bar; it appears when the ID comes and goes
   *   away with it. Refusing and accepting look the same (no pushed choice) and are one click each.
   * @input Configuration without the ID; with it; without it.
   * @output hidden; visible, both buttons cc-btn--choice with one background; hidden.
   */
  it('is shown only while Google Analytics is switched on', () => {
    ctx = createPublicPageContext({ translations: { cookie_consent: t }, settings: { settings: { google_analytics_id: null } } });
    TestBed.configureTestingModule({ imports: [CookieConsentComponent], providers: ctx.providers });
    consent = TestBed.inject(CookieConsentService);
    fixture = TestBed.createComponent(CookieConsentComponent);
    fixture.detectChanges();
    expect(visible()).toBeFalse();
    ctx.publicData.siteSettingsValue$.next({ settings: { google_analytics_id: 'G-1' } });
    fixture.detectChanges();
    expect(visible()).toBeTrue();
    const buttons = [...fixture.nativeElement.querySelectorAll('.cc-btn--choice')] as HTMLElement[];
    expect(buttons.map(b => b.textContent?.trim())).toEqual(['Necessary', 'Accept all']);
    expect(getComputedStyle(buttons[0]).backgroundColor).toBe(getComputedStyle(buttons[1]).backgroundColor);
    ctx.publicData.siteSettingsValue$.next({ settings: { google_analytics_id: null } });
    fixture.detectChanges();
    expect(visible()).toBeFalse();
  });

  /**
   * @description "Necessary only" refuses every optional category.
   * @input rejectNonEssential().
   * @output functional / analytics / marketing false; hidden.
   */
  it('stores necessary cookies only', () => {
    create();
    fixture.componentInstance.rejectNonEssential();
    expect([consent.current!.functional, consent.current!.analytics, consent.current!.marketing]).toEqual([false, false, false]);
    expect(fixture.componentInstance.visible).toBeFalse();
  });

  /**
   * @description Existing valid consent → hidden; an "open settings" request shows the settings
   *   pre-filled with the stored choice; a custom selection is saved; toggling back closes the panel.
   * @input Stored {analytics true}; openSettings(); draft.analytics = false; saveSettings(); toggleSettings ×2.
   * @output Hidden; visible + showSettings + draft {analytics true}; stored analytics false; panel toggled.
   */
  it('re-opens the settings with the current choice', () => {
    localStorage.setItem('jsw_cookie_consent', JSON.stringify({ necessary: true, functional: false, analytics: true, marketing: false, timestamp: new Date().toISOString(), version: 1 }));
    create();
    const banner = fixture.componentInstance;
    expect(banner.visible).toBeFalse();

    consent.openSettings();
    expect(banner.visible).toBeTrue();
    expect(banner.showSettings).toBeTrue();
    expect(banner.draft).toEqual({ analytics: true });

    banner.toggleSettings();
    expect(banner.showSettings).toBeFalse();
    banner.toggleSettings();
    banner.draft.analytics = false;
    banner.saveSettings();
    expect(consent.current!.analytics).toBeFalse();
    expect(banner.visible).toBeFalse();
    expect(banner.showSettings).toBeFalse();
  });

  /**
   * @description A consent given to an older cookie policy: hidden while the configuration says
   *   that policy; a newer policy published (configuration marker 2) shows the bar again,
   *   pre-filled with the former choice; the new decision is stored with policy 2 and hides it.
   * @input Stored {analytics true, policyVersion 1}; configuration cookie_policy_version 1 → 2;
   *   acceptAll().
   * @output hidden; visible + draft {analytics true}; stored policyVersion 2; hidden.
   */
  it('asks again after a new cookie policy took effect', () => {
    localStorage.setItem('jsw_cookie_consent', JSON.stringify({ necessary: true, functional: false, analytics: true, marketing: false, timestamp: new Date().toISOString(), version: 1, policyVersion: 1 }));
    create();
    const banner = fixture.componentInstance;
    ctx.publicData.siteSettingsValue$.next({ settings: { google_analytics_id: 'G-1' }, cookie_policy_version: 1 });
    expect(banner.visible).toBeFalse();

    ctx.publicData.siteSettingsValue$.next({ settings: { google_analytics_id: 'G-1' }, cookie_policy_version: 2 });
    fixture.detectChanges();
    expect(banner.visible).toBeTrue();
    expect(visible()).toBeTrue();
    expect(banner.draft).toEqual({ analytics: true });

    banner.acceptAll();
    expect(consent.current!.policyVersion).toBe(2);
    expect(banner.visible).toBeFalse();
  });

  /**
   * @description In the visual text editor of the admin the bar is never shown (no consent asked
   *   from the administrator), not even after a request to open the settings.
   * @input PublicTextEditorService active; empty storage; openSettings requested
   * @output visible false, no text of the bar
   */
  it('stays hidden in the visual text editor', () => {
    const ctx = createPublicPageContext({ translations: { cookie_consent: t } });
    TestBed.configureTestingModule({ imports: [CookieConsentComponent], providers: [...ctx.providers, { provide: PublicTextEditorService, useValue: { active: true } }] });
    consent = TestBed.inject(CookieConsentService);
    fixture = TestBed.createComponent(CookieConsentComponent);
    fixture.detectChanges();
    expect(fixture.componentInstance.visible).toBeFalse();
    expect(visible()).toBeFalse();
  });

  /**
   * @description The page "Lišta cookies a nabídka jazyka" of the editor shows the bar for its
   *   texts: Settings / Back switch the panel, the other buttons store nothing and keep it open.
   * @input PublicTextEditorService active + banners; empty storage; acceptAll, rejectNonEssential,
   *   toggleSettings, saveSettings
   * @output visible with the texts; no consent stored; showSettings toggled; still visible
   */
  it('shows the bar for its texts on the banners page of the editor', () => {
    const ctx = createPublicPageContext({ translations: { cookie_consent: t } });
    TestBed.configureTestingModule({ imports: [CookieConsentComponent], providers: [...ctx.providers, { provide: PublicTextEditorService, useValue: { active: true, banners: true } }] });
    consent = TestBed.inject(CookieConsentService);
    fixture = TestBed.createComponent(CookieConsentComponent);
    fixture.detectChanges();
    const banner = fixture.componentInstance;
    expect(visible()).toBeTrue();
    banner.acceptAll();
    banner.rejectNonEssential();
    banner.toggleSettings();
    expect(banner.showSettings).toBeTrue();
    banner.saveSettings();
    expect(consent.current).toBeNull();
    expect(localStorage.getItem('jsw_cookie_consent')).toBeNull();
    expect(banner.visible).toBeTrue();
  });

  /**
   * @description The description ends with a link to the cookies policy of the application
   *   (policyRoute of its layout); no link without it; in the visual text editor the link does
   *   not navigate.
   * @input policyRoute '/shop/cookies-policy'; then null; onPolicyLink in / outside the editor
   * @output a.cc-link with href ending /shop/cookies-policy and the text policy_link; no link;
   *   preventDefault only in the editor
   */
  it('links the cookies policy of the application', () => {
    const ctx = createPublicPageContext({ translations: { cookie_consent: { ...t, policy_link: 'Policy' } }, settings: { settings: { google_analytics_id: 'G-1' } } });
    TestBed.configureTestingModule({ imports: [CookieConsentComponent], providers: ctx.providers });
    fixture = TestBed.createComponent(CookieConsentComponent);
    fixture.componentRef.setInput('policyRoute', '/shop/cookies-policy');
    fixture.detectChanges();
    const link = fixture.nativeElement.querySelector('a.cc-link') as HTMLAnchorElement;
    expect(link.getAttribute('href')).toMatch(/\/shop\/cookies-policy$/);
    expect(link.textContent?.trim()).toBe('Policy');
    const outside = { preventDefault: jasmine.createSpy('preventDefault') } as any;
    fixture.componentInstance.onPolicyLink(outside);
    expect(outside.preventDefault).not.toHaveBeenCalled();

    fixture.componentRef.setInput('policyRoute', null);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('a.cc-link')).toBeNull();
    (fixture.componentInstance as any).textEditor = { active: true };
    const inEditor = { preventDefault: jasmine.createSpy('preventDefault') } as any;
    fixture.componentInstance.onPolicyLink(inEditor);
    expect(inEditor.preventDefault).toHaveBeenCalled();
  });
});
