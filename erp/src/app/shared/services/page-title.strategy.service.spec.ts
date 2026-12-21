/**
 * @file page-title.strategy.service.spec.ts
 * @path src/app/shared/services/page-title.strategy.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of PageTitleStrategy: the route title key is resolved from the
 *   page-title map loaded once from the API in the current language - a title missing in it is
 *   'Cannot load text' (never another language); the title follows language changes; a failed or
 *   malformed map / an unknown page gives the document title; admin pages are not editable - their
 *   title is a text of the admin UI (its language) with the company name.
 * @dependencies
 * - PublicDataService spy (+ siteSettingsValue$ Subject), LocalizationService stub (language
 *   Subject), AdminLocalizationService stub (texts Subject), real Title service;
 *   buildTitle() spied to return the route's title key.
 */

import { TestBed } from '@angular/core/testing';
import { Title } from '@angular/platform-browser';
import { RouterStateSnapshot } from '@angular/router';
import { BehaviorSubject, Subject, of, throwError } from 'rxjs';

import { PageTitleStrategy } from './page-title.strategy.service';
import { PublicDataService } from './public-data.service';
import { LocalizationService } from './localization.service';
import { AdminLocalizationService } from '../../core/services/admin-localization.service';

describe('PageTitleStrategy', () => {
  let strategy: PageTitleStrategy;
  let publicData: jasmine.SpyObj<PublicDataService>;
  let language$: BehaviorSubject<string>;
  let adminTexts$: BehaviorSubject<Record<string, any> | null>;
  let siteSettings$: BehaviorSubject<any>;
  let title: Title;
  let originalTitle: string;

  /** Navigates the strategy to a route whose title key is `key`. */
  const go = (key: string | undefined) => {
    (strategy.buildTitle as jasmine.Spy).and.returnValue(key);
    strategy.updateTitle({} as RouterStateSnapshot);
  };

  beforeEach(() => {
    originalTitle = document.title;
    document.title = 'RPSW';
    siteSettings$ = new BehaviorSubject<any>(null);
    publicData = jasmine.createSpyObj('PublicDataService', ['get'], { siteSettingsValue$: siteSettings$ });
    language$ = new BehaviorSubject('en');
    adminTexts$ = new BehaviorSubject<Record<string, any> | null>(null);
    /** getValue of the admin texts: the string at the path, else 'Cannot load text'. */
    const adminValue = (path: string) => {
      const value = path.split('.').reduce((node: any, part) => node?.[part], adminTexts$.value);
      return typeof value === 'string' ? value : 'Cannot load text';
    };
    TestBed.configureTestingModule({
      providers: [
        { provide: PublicDataService, useValue: publicData },
        { provide: LocalizationService, useValue: { currentLanguage$: language$, getCurrentLanguage: () => language$.value } },
        { provide: AdminLocalizationService, useValue: { translations$: adminTexts$, getValue: adminValue } }
      ]
    });
    strategy = TestBed.inject(PageTitleStrategy);
    title = TestBed.inject(Title);
    spyOn(strategy, 'buildTitle');
  });
  afterEach(() => (document.title = originalTitle));

  /**
   * @description Title in the current language, 'Cannot load text' when the page has none in it
   *   (no other language); loaded once; follows language switches.
   * @input Map {home: {en: 'Home', cz: 'Domů'}, faq: {cz: 'Dotazy'}, about: {en: '', de: 'Über'}};
   *        routes home (en), faq (en), about (en), bad, empty, unknown, none; language → cz on home.
   * @output 'Home', 'Cannot load text' ×2, 'RPSW', 'Cannot load text', 'RPSW' ×2; 'Domů'; one API request.
   */
  it('resolves titles in the current language only', () => {
    publicData.get.and.returnValue(of({ home: { en: 'Home', cz: 'Domů' }, faq: { cz: 'Dotazy' }, about: { en: '', de: 'Über' }, bad: ['x'], empty: { en: '' } }) as any);
    go('home');
    expect(title.getTitle()).toBe('Home');
    go('faq');
    expect(title.getTitle()).toBe('Cannot load text');
    go('about');
    expect(title.getTitle()).toBe('Cannot load text');
    go('bad');
    expect(title.getTitle()).toBe('RPSW');
    go('empty');
    expect(title.getTitle()).toBe('Cannot load text');
    go('unknown');
    expect(title.getTitle()).toBe('RPSW');
    go(undefined);
    expect(title.getTitle()).toBe('RPSW');

    go('home');
    language$.next('cz');
    expect(title.getTitle()).toBe('Domů');
    expect(publicData.get).toHaveBeenCalledOnceWith('public/legal/page-titles');
  });

  /**
   * @description The subject of a detail page goes in front of its title, only while that page is
   *   shown (its path without the language); cleared by an empty subject; never on an admin page.
   * @input Map {booking.event: {en: 'Booking | Firm'}}; /en/booking/kurz; setSubject(' Course ',
   *   '/booking/kurz'); the language cz → en; another page /en/booking; back to /cs/booking/kurz?x=1;
   *   setSubject('', …); an admin page on the same path with a subject.
   * @output 'Course – Booking | Firm' (also after the language); 'Booking | Firm' elsewhere; the
   *   subject again on its page; the title alone after clearing; the admin title without it.
   */
  it('puts the subject of a detail page in front of its title', () => {
    publicData.get.and.returnValue(of({ 'booking.event': { en: 'Booking | Firm' } }) as any);
    const at = (key: string, url: string) => {
      (strategy.buildTitle as jasmine.Spy).and.returnValue(key);
      strategy.updateTitle({ url } as RouterStateSnapshot);
    };
    at('booking.event', '/en/booking/kurz');
    strategy.setSubject(' Course ', '/booking/kurz');
    expect(title.getTitle()).toBe('Course – Booking | Firm');
    language$.next('en');
    expect(title.getTitle()).toBe('Course – Booking | Firm');
    at('booking.event', '/en/booking');
    expect(title.getTitle()).toBe('Booking | Firm');
    at('booking.event', '/cs/booking/kurz?x=1');
    language$.next('en');
    expect(title.getTitle()).toBe('Course – Booking | Firm');
    strategy.setSubject('', '/booking/kurz');
    expect(title.getTitle()).toBe('Booking | Firm');
    strategy.setSubject(null, '/booking/kurz');
    strategy.setSubject('Course', '/booking/kurz');
    at('admin.panel', '/booking/kurz');
    expect(title.getTitle()).not.toContain('Course');
  });

  /**
   * @description The administration (admin.* keys) is not editable: the text of the admin UI
   *   (its language, never the public one) with the company name; the map is not used for it.
   * @input Map {admin.panel: {de: 'Editiert'}, web.home: {de: 'Start'}}; public language de; admin
   *   page before the admin texts; texts cz {page_title_panel: 'Administrace'}; company 'Firma ';
   *   texts en; texts without the key; public page.
   * @output 'RPSW'; 'Administrace'; 'Administrace | Firma'; 'Administration | Firma';
   *   'Cannot load text | Firma'; 'Start'.
   */
  it('takes the admin title from the admin texts', () => {
    publicData.get.and.returnValue(of({ 'admin.panel': { de: 'Editiert' }, 'web.home': { de: 'Start' } }) as any);
    language$.next('de');
    go('admin.panel');
    expect(title.getTitle()).toBe('RPSW');
    adminTexts$.next({ shared: { page_title_panel: 'Administrace' } });
    expect(title.getTitle()).toBe('Administrace');
    siteSettings$.next({ settings: { company_name: 'Firma ' } });
    expect(title.getTitle()).toBe('Administrace | Firma');
    adminTexts$.next({ shared: { page_title_panel: 'Administration' } });
    expect(title.getTitle()).toBe('Administration | Firma');
    adminTexts$.next({ shared: {} });
    expect(title.getTitle()).toBe('Cannot load text | Firma');
    // the company name customers know wins over the registered name
    siteSettings$.next({ settings: { company_name: 'Firma s.r.o.', brand_name: 'Firma' } });
    expect(title.getTitle()).toBe('Cannot load text | Firma');
    siteSettings$.next({ settings: { company_name: 'Firma s.r.o.', brand_name: '' } });
    expect(title.getTitle()).toBe('Cannot load text | Firma s.r.o.');
    siteSettings$.next({ settings: { company_name: 'Firma ' } });
    go('web.home');
    expect(title.getTitle()).toBe('Start');
  });

  /**
   * @description Until the map arrives / when it fails / when it is not an object, the document
   *   title is used; the title is re-applied when the map arrives.
   * @input Pending request then the payload {home: {en: 'Home'}} (finding #6, was {titles}); failing request; titles as array.
   * @output 'RPSW' then 'Home'; 'RPSW'; 'RPSW'.
   */
  it('falls back to the document title without a usable map', () => {
    const response = new Subject<any>();
    publicData.get.and.returnValue(response as any);
    go('home');
    expect(title.getTitle()).toBe('RPSW');
    response.next({ home: { en: 'Home' } });
    expect(title.getTitle()).toBe('Home');

    for (const reply of [throwError(() => new Error('x')), of(['home']), of(null)]) {
      TestBed.resetTestingModule();
      document.title = 'RPSW';
      TestBed.configureTestingModule({
        providers: [
          { provide: PublicDataService, useValue: { get: () => reply } },
          { provide: LocalizationService, useValue: { currentLanguage$: language$, getCurrentLanguage: () => 'en' } }
        ]
      });
      strategy = TestBed.inject(PageTitleStrategy);
      title = TestBed.inject(Title);
      spyOn(strategy, 'buildTitle');
      go('home');
      expect(title.getTitle()).toBe('RPSW');
    }
  });
});
