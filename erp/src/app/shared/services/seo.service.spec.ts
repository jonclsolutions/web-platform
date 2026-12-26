/**
 * @file seo.service.spec.ts
 * @path src/app/shared/services/seo.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of SeoService: the head tags (description, author, og:*, canonical) and
 *   the Organization JSON-LD follow the site settings, the public language and the navigation;
 *   empty values remove their tag; a second init() is ignored; the language versions (hreflang +
 *   x-default) follow the active languages and the page; noindex pages get `robots` and no hreflang.
 * @dependencies
 * - PublicDataService / LocalizationService stubs (BehaviorSubjects), Router stub (events Subject,
 *   url, routerState snapshot), real Meta and document head (tags cleaned after each test).
 */

import { TestBed } from '@angular/core/testing';
import { Meta } from '@angular/platform-browser';
import { NavigationEnd, Router } from '@angular/router';
import { BehaviorSubject, Subject } from 'rxjs';

import { SeoService } from './seo.service';
import { SEO_NOINDEX_DATA } from '../utils/seo-route-data';
import { PublicDataService } from './public-data.service';
import { LocalizationService } from './localization.service';

describe('SeoService', () => {
  let settings$: BehaviorSubject<any>;
  let lang$: BehaviorSubject<string>;
  let languages$: BehaviorSubject<any[]>;
  let texts$: BehaviorSubject<any>;
  let events$: Subject<any>;
  let router: any;
  let service: SeoService;
  let meta: Meta;

  const content = (selector: string) => meta.getTag(selector)?.content ?? null;
  const jsonLd = () => JSON.parse(document.getElementById('organization-jsonld')!.textContent!);
  const alternates = () => Array.from(document.head.querySelectorAll('link[rel="alternate"][hreflang]'))
    .map(l => [l.getAttribute('hreflang'), l.getAttribute('href')]);
  const lang = (code: string) => ({ code, label: code, flag: '', active: true });
  const cleanHead = () => {
    ['name="description"', 'name="author"', 'property="og:site_name"', 'property="og:title"', 'property="og:description"',
      'property="og:image"', 'property="og:url"', 'property="og:locale"', 'name="robots"'].forEach(s => meta.removeTag(s));
    document.head.querySelectorAll('link[rel="alternate"][hreflang]').forEach(l => l.remove());
    document.head.querySelector('link[rel="canonical"]')?.remove();
    document.getElementById('organization-jsonld')?.remove();
  };

  beforeEach(() => {
    settings$ = new BehaviorSubject<any>(null);
    lang$ = new BehaviorSubject<string>('cz');
    languages$ = new BehaviorSubject<any[]>([]);
    texts$ = new BehaviorSubject<any>(null);
    events$ = new Subject<any>();
    router = { url: '/home?x=1', events: events$, routerState: { snapshot: { root: { data: {}, firstChild: null } } } };
    TestBed.configureTestingModule({
      providers: [
        { provide: PublicDataService, useValue: { siteSettingsValue$: settings$, getStorageUrl: (p: string) => `/storage/${p}` } },
        { provide: LocalizationService, useValue: { currentLanguage$: lang$, languages$, currentTranslations$: texts$ } },
        { provide: Router, useValue: router },
      ]
    });
    service = TestBed.inject(SeoService);
    meta = TestBed.inject(Meta);
    cleanHead();
  });

  afterEach(cleanHead);

  /**
   * @description Before the settings arrive only the URL tags exist; the settings fill the brand
   *   tags and the JSON-LD; a language switch takes the translated tagline and og:locale; a
   *   navigation moves the canonical URL (query dropped).
   * @input init(); settings Acme (tagline cz/en, logo, contacts); lang 'en'; lang 'de' (no tagline);
   *   NavigationEnd '/about#team'.
   * @output canonical + og:url origin/home, og:locale cs_CZ, no description; description 'Software',
   *   author / og:title 'Acme', og:image origin/storage/logo.png, JSON-LD Organization with
   *   email / telephone / address (no legalName while both names are the same); with a company
   *   name 'Acme' beside 'Acme s.r.o.': name 'Acme', legalName 'Acme s.r.o.'; 'Software EN' + en_US; de: no description (never the Czech
   *   tagline); canonical origin/about.
   */
  it('builds the head tags from the site settings, language and page', () => {
    service.init();
    const origin = document.location.origin;
    expect(document.head.querySelector('link[rel="canonical"]')!.getAttribute('href')).toBe(`${origin}/home`);
    expect(content('property="og:url"')).toBe(`${origin}/home`);
    expect(content('property="og:locale"')).toBe('cs_CZ');
    expect(content('name="description"')).toBeNull();

    settings$.next({ settings: {
      company_name: 'Acme', brand_tagline: 'Software', brand_tagline_i18n: { cz: 'Software', en: 'Software EN' }, logo_path: 'logo.png',
      contact_email: 'info@acme.cz', contact_phone: '+420 1', address: 'Praha',
    } });
    expect(content('name="description"')).toBe('Software');
    expect(content('name="author"')).toBe('Acme');
    expect(content('property="og:title"')).toBe('Acme');
    expect(content('property="og:site_name"')).toBe('Acme');
    expect(content('property="og:image"')).toBe(`${origin}/storage/logo.png`);
    expect(jsonLd()).toEqual({
      '@context': 'https://schema.org', '@type': 'Organization', name: 'Acme', url: `${origin}/`,
      logo: `${origin}/storage/logo.png`, description: 'Software', email: 'info@acme.cz', telephone: '+420 1', address: 'Praha',
    });

    // the company name customers know: og / author / JSON-LD name, the registered one as legalName
    settings$.next({ settings: {
      company_name: 'Acme s.r.o.', brand_name: 'Acme', brand_tagline: 'Software', brand_tagline_i18n: { cz: 'Software', en: 'Software EN' },
      logo_path: 'logo.png', contact_email: 'info@acme.cz', contact_phone: '+420 1', address: 'Praha',
    } });
    expect(content('property="og:site_name"')).toBe('Acme');
    expect(content('name="author"')).toBe('Acme');
    expect(jsonLd().name).toBe('Acme');
    expect(jsonLd().legalName).toBe('Acme s.r.o.');

    lang$.next('en');
    expect(content('name="description"')).toBe('Software EN');
    expect(content('property="og:locale"')).toBe('en_US');
    lang$.next('de');
    expect(content('name="description"')).toBeNull();
    lang$.next('en');

    events$.next(new NavigationEnd(1, '/about#team', '/about#team'));
    expect(document.head.querySelector('link[rel="canonical"]')!.getAttribute('href')).toBe(`${origin}/about`);
    expect(document.head.querySelectorAll('link[rel="canonical"]').length).toBe(1);
  });

  /**
   * @description The description of the site comes from the texts of the module; without the text
   *   (or with an empty one) the tagline is used.
   * @input Settings with the tagline 'Slogan'; texts seo.description ' Weby na míru ', then '',
   *   then no seo section.
   * @output description, og:description and JSON-LD 'Weby na míru'; 'Slogan'; 'Slogan'.
   */
  it('takes the description from the texts, else the tagline', () => {
    service.init();
    settings$.next({ settings: { company_name: 'Acme', brand_tagline_i18n: { cz: 'Slogan' } } });
    texts$.next({ seo: { description: ' Weby na míru ' } });
    expect(content('name="description"')).toBe('Weby na míru');
    expect(content('property="og:description"')).toBe('Weby na míru');
    expect(jsonLd().description).toBe('Weby na míru');

    texts$.next({ seo: { description: '' } });
    expect(content('name="description"')).toBe('Slogan');
    texts$.next({ home: {} });
    expect(content('name="description"')).toBe('Slogan');
  });

  /**
   * @description Empty values remove their tags and stay out of the JSON-LD; an unknown language
   *   is used as the locale as is; a second init() adds no second subscription.
   * @input init() twice; lang 'pl'; settings without name, tagline and logo; empty router URL.
   * @output no description / author / og:image; JSON-LD only @context, @type, name, url;
   *   og:locale 'pl'.
   */
  it('removes empty tags and ignores a second init', () => {
    (TestBed.inject(Router) as any).url = '';
    lang$.next('pl');
    service.init();
    service.init();
    settings$.next({ settings: { brand_tagline: '', logo_path: null } });
    expect(content('name="description"')).toBeNull();
    expect(content('name="author"')).toBeNull();
    expect(content('property="og:image"')).toBeNull();
    expect(content('property="og:locale"')).toBe('pl');
    expect(Object.keys(jsonLd())).toEqual(['@context', '@type', 'name', 'url']);
    expect(document.querySelectorAll('#organization-jsonld').length).toBe(1);
  });

  /**
   * @description Language versions: one alternate per active language (URL codes, cz → cs) and the
   *   x-default (English); replaced on navigation (no duplicates); none for one language or an
   *   admin / sign-in page; without English the first language is the x-default.
   * @input languages cz, en, de; NavigationEnd '/cs/services?x=1'; '/en/faq'; languages [cz];
   *   languages cz, en + '/admin/x'; languages cz, de + '/de/faq'.
   * @output cs / en / de / x-default → origin/{cs,en,de,en}/services; …/faq ×4; none; none;
   *   x-default origin/cs/faq.
   */
  it('lists the language versions of a public page', () => {
    const origin = document.location.origin;
    service.init();
    languages$.next([lang('cz'), lang('en'), lang('de')]);
    events$.next(new NavigationEnd(1, '/cs/services?x=1', '/cs/services?x=1'));
    expect(alternates()).toEqual([
      ['cs', `${origin}/cs/services`], ['en', `${origin}/en/services`], ['de', `${origin}/de/services`],
      ['x-default', `${origin}/en/services`],
    ]);
    expect(content('name="robots"')).toBe('index, follow');

    events$.next(new NavigationEnd(2, '/en/faq', '/en/faq'));
    expect(alternates().length).toBe(4);
    expect(alternates()[1]).toEqual(['en', `${origin}/en/faq`]);

    languages$.next([lang('cz')]);
    expect(alternates()).toEqual([]);

    languages$.next([lang('cz'), lang('en')]);
    events$.next(new NavigationEnd(3, '/admin/x', '/admin/x'));
    expect(alternates()).toEqual([]);

    languages$.next([lang('cz'), lang('de')]);
    events$.next(new NavigationEnd(4, '/de/faq', '/de/faq'));
    expect(alternates()[2]).toEqual(['x-default', `${origin}/cs/faq`]);
  });

  /**
   * @description A route with SEO_NOINDEX_DATA (here a child route, like the 404 in its layout)
   *   gets robots noindex and no language versions; leaving it restores 'index, follow' (the
   *   default of index.html).
   * @input languages cz, en; child route data seoNoindex; NavigationEnd '/cs/xyz'; then data {} +
   *   NavigationEnd '/cs/faq'.
   * @output robots 'noindex', no alternates; then robots 'index, follow', 3 alternates.
   */
  it('marks noindex pages and leaves out their language versions', () => {
    service.init();
    languages$.next([lang('cz'), lang('en')]);
    router.routerState.snapshot.root.firstChild = { data: { [SEO_NOINDEX_DATA]: true }, firstChild: null };
    events$.next(new NavigationEnd(1, '/cs/xyz', '/cs/xyz'));
    expect(content('name="robots"')).toBe('noindex');
    expect(alternates()).toEqual([]);

    router.routerState.snapshot.root.firstChild = { data: {}, firstChild: null };
    events$.next(new NavigationEnd(2, '/cs/faq', '/cs/faq'));
    expect(content('name="robots"')).toBe('index, follow');
    expect(alternates().length).toBe(3);
  });

  /**
   * @description A page from the database (a product) has its own title, description, picture and schema.org data - only on its own
   *   address; one without content is not listed.
   * @input  settings Acme; describePage of /home; navigation away and back; noindex; null
   * @output data of the page; those of the site; robots noindex; no block of the page
   */
  it('describes one page', () => {
    settings$.next({ settings: { company_name: 'Acme', brand_tagline_i18n: { cz: 'Software' } } });
    router.url = '/cs/home';
    service.init();
    const product = () => document.getElementById('page-jsonld')?.textContent ?? null;
    service.describePage({ path: '/home', title: 'Mug', description: 'A mug', image: 'https://x.cz/m.jpg', jsonLd: { '@type': 'Product', name: 'Mug' } });
    expect(['property="og:title"', 'name="description"', 'property="og:image"'].map(content)).toEqual(['Mug', 'A mug', 'https://x.cz/m.jpg']);
    expect(JSON.parse(product()!)).toEqual({ '@context': 'https://schema.org', '@type': 'Product', name: 'Mug' });
    events$.next(new NavigationEnd(1, '/cs/other', '/cs/other'));
    expect([content('property="og:title"'), content('name="description"'), product()]).toEqual(['Acme', 'Software', null]);
    events$.next(new NavigationEnd(2, '/cs/home', '/cs/home'));
    // A part of the query that is a page of its own.
    service.describePage({ path: '/home', query: 'category=mugs', title: 'Mugs' });
    expect(document.head.querySelector('link[rel="canonical"]')!.getAttribute('href')).toBe(`${location.origin}/cs/home?category=mugs`);
    service.describePage({ path: '/home', title: '', noindex: true });
    expect(content('name="robots"')).toBe('noindex');
    service.describePage(null);
    expect([content('name="robots"'), product()]).toEqual(['index, follow', null]);
  });
});
