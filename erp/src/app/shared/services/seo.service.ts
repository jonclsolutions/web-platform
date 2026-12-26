/**
 * @file seo.service.ts
 * @path src/app/shared/services/seo.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Search engine and link preview data of the public pages built from the site
 * settings of THIS installation (company name, tagline, logo, contacts) instead of values
 * hard-coded in index.html: meta description / author, the canonical URL and og:* of the current
 * page, the schema.org Organization JSON-LD block, the language versions of the page (hreflang +
 * x-default, 2026-11) and `robots: noindex` for pages search engines should not list (route data
 * SEO_NOINDEX_DATA: 404, maintenance). A page whose content comes from the database (a product) adds its
 * own title, description, picture and schema.org data (describePage()). The description is the text `seo.description` of the public
 * module (what the company does), without it the tagline. Updated on every navigation, language
 * change, language list, texts and settings load.
 * @dependencies
 * - PublicDataService: site settings cached at bootstrap (`siteSettingsValue$`).
 * - LocalizationService: current public language (tagline translation, og:locale), the texts of the
 *   module (`seo.description`) and the active languages of the area (hreflang).
 * - language-url / language-preference helpers: URL codes (`cz` → `cs`) and the x-default language.
 * - seo-route-data: SEO_NOINDEX_DATA route data key.
 * - Meta / DOCUMENT / Router: head tags, canonical link, current path.
 * @note The data are set in the browser - search engines that render JavaScript read them;
 * link preview bots that do not run JavaScript see only the neutral defaults of index.html. The
 * same language versions are listed server-side in /sitemap.xml (PublicSeoController).
 */

import { Injectable, inject } from '@angular/core';
import { DOCUMENT } from '@angular/common';
import { Meta } from '@angular/platform-browser';
import { ActivatedRouteSnapshot, NavigationEnd, Router } from '@angular/router';
import { combineLatest, filter, map, of, startWith } from 'rxjs';
import { companyText } from '../utils/company-text';
import { companyDisplayName } from '../utils/company-name';

import { PublicDataService } from './public-data.service';
import { LangMeta, LocalizationService } from './localization.service';
import { isLocalizedPath, stripLanguagePrefix, urlCodeOfLanguage, withLanguagePrefix } from '../utils/language-url';
import { pickInitialLanguage } from '../utils/language-preference';
import { SEO_NOINDEX_DATA } from '../utils/seo-route-data';

/** @description id of the JSON-LD script element in <head>. */
const JSON_LD_ID = 'organization-jsonld';

/** @description id of the JSON-LD script element of the shown page (its product). */
const PAGE_JSON_LD_ID = 'page-jsonld';

/** @description Data of one page for search engines and link previews (describePage()). */
export interface PageSeo {
  /** Path of the page without the language ("/shop/products/mug"). */
  path: string;
  /** Part of the address that decides what the page shows ("category=mugs"); the rest of the query is not a page of its own. */
  query?: string;
  title: string;
  description?: string;
  /** Address of the picture of a link preview. */
  image?: string;
  /** schema.org object of the page (without @context). */
  jsonLd?: Record<string, unknown>;
  /** Not to be listed (the content of the address does not exist). */
  noindex?: boolean;
}

/** @description Public language code -> og:locale. */
const OG_LOCALES: Record<string, string> = { cz: 'cs_CZ', en: 'en_US', sk: 'sk_SK', de: 'de_DE' };

@Injectable({ providedIn: 'root' })
export class SeoService {

  private readonly meta = inject(Meta);
  private readonly document = inject(DOCUMENT);
  private readonly router = inject(Router);
  private readonly publicDataService = inject(PublicDataService);
  private readonly localizationService = inject(LocalizationService);

  private initialized = false;
  /** Own data of a page (a product), used only on its path. */
  private page: PageSeo | null = null;
  /** Writes the head tags again with the last known values. */
  private refresh: () => void = () => undefined;

  /**
   * @description Starts keeping the head tags in sync. Call once from the public layouts -
   * a second call is ignored.
   */
  init(): void {
    if (this.initialized) return;
    this.initialized = true;

    const navigation$ = this.router.events.pipe(
      filter((e): e is NavigationEnd => e instanceof NavigationEnd),
      map(e => e.urlAfterRedirects),
      startWith(this.router.url),
    );

    combineLatest([
      this.publicDataService.siteSettingsValue$,
      this.localizationService.currentLanguage$,
      navigation$,
      this.localizationService.languages$ ?? of([] as LangMeta[]),
      this.localizationService.currentTranslations$ ?? of(null),
    ]).subscribe(([data, lang, url, languages, texts]) => {
      this.refresh = () => this.apply(data?.settings ?? null, lang, url, languages, texts);
      this.refresh();
    });
  }

  /**
   * @description Own title, description, picture and schema.org data of a page whose content comes from the database.
   * @param page Data of the page; null = none (left, not found).
   */
  describePage(page: PageSeo | null): void {
    this.page = page;
    this.refresh();
  }

  /**
   * @description Writes the head tags for one page.
   * @param settings Site settings (null until loaded - only the URL tags are set).
   * @param lang Current public language code.
   * @param url Router URL of the page (query and fragment are dropped from the canonical URL).
   * @param languages Active languages of the area (hreflang alternates).
   * @param texts Texts of the public module in the current language (null until loaded).
   */
  private apply(settings: any, lang: string, url: string, languages: LangMeta[], texts: any): void {
    const origin = this.document.location.origin;
    const path = (url || '/').split(/[?#]/)[0];
    const page = this.page && this.page.path === stripLanguagePrefix(path) ? this.page : null;
    const query = page?.query ? `?${page.query}` : '';
    const pageUrl = origin + path + query;
    const noindex = this.currentRouteNoindex() || !!page?.noindex;
    this.setJsonLd(page?.jsonLd ? { '@context': 'https://schema.org', ...page.jsonLd } : null, PAGE_JSON_LD_ID);

    this.setCanonical(pageUrl);
    // Same default as index.html; the 404 page also sets noindex itself (NotFoundComponent).
    this.meta.updateTag({ name: 'robots', content: noindex ? 'noindex' : 'index, follow' });
    this.setAlternates(noindex ? [] : this.alternates(origin, stripLanguagePrefix(path), languages).map(([code, href]): [string, string] => [code, href + query]));
    this.meta.updateTag({ property: 'og:url', content: pageUrl });
    this.meta.updateTag({ property: 'og:locale', content: OG_LOCALES[lang] ?? lang });

    if (!settings) return;

    // the name customers know (else the registered name); the registered one is legalName below
    const name: string = companyDisplayName(settings);
    const legalName: string = typeof settings.company_name === 'string' ? settings.company_name.trim() : '';
    const description = this.description(texts) || this.tagline(settings, lang);
    const logo = settings.logo_path ? origin + this.publicDataService.getStorageUrl(settings.logo_path) : '';

    this.setOrRemove({ name: 'description' }, page?.description || description);
    this.setOrRemove({ name: 'author' }, name);
    this.setOrRemove({ property: 'og:site_name' }, name);
    this.setOrRemove({ property: 'og:title' }, page?.title || name);
    this.setOrRemove({ property: 'og:description' }, page?.description || description);
    this.setOrRemove({ property: 'og:image' }, page?.image || logo);

    this.setJsonLd({
      '@context': 'https://schema.org',
      '@type': 'Organization',
      name,
      ...(legalName && legalName !== name && { legalName }),
      url: origin + '/',
      ...(logo && { logo }),
      ...(description && { description }),
      ...(settings.contact_email && { email: settings.contact_email }),
      ...(settings.contact_phone && { telephone: settings.contact_phone }),
      ...(settings.address && { address: settings.address }),
    });
  }

  /**
   * @description Description of the site for search engines and link previews: the text
   *   `seo.description` of the module - the tagline may be a slogan that does not say what the
   *   company does.
   * @param texts Texts of the public module in the current language.
   * @returns The text, '' when the module has none (the tagline is used then).
   */
  private description(texts: any): string {
    const text = texts?.seo?.description;
    return typeof text === 'string' ? text.trim() : '';
  }

  /**
   * @description Tagline in the current language only (companyText) - a missing or switched-off
   *   one gives no description tag (no text of another language, no placeholder in the head).
   * @returns The tagline, '' when there is none.
   */
  private tagline(settings: any, lang: string): string {
    return companyText(settings.brand_tagline_i18n, lang, '');
  }

  /**
   * @description Sets a meta tag, or removes it when the value is empty (no empty tags).
   * @param key `{ name }` or `{ property }` of the tag.
   * @param content Value of the tag.
   */
  private setOrRemove(key: { name: string } | { property: string }, content: string): void {
    const selector = 'name' in key ? `name="${key.name}"` : `property="${key.property}"`;
    if (content) {
      this.meta.updateTag({ ...key, content });
    } else {
      this.meta.removeTag(selector);
    }
  }

  /**
   * @description Language versions of a public page: one per active language and the x-default
   *   (English, else the first language) - none for admin / sign-in pages or a single language.
   * @param origin Origin of the site.
   * @param path Path of the page without the language (`/services`).
   * @param languages Active languages of the area.
   * @returns `[hreflang, href]` pairs, e.g. `['cs', 'https://…/cs/services']`.
   */
  private alternates(origin: string, path: string, languages: LangMeta[]): [string, string][] {
    if (languages.length < 2 || !isLocalizedPath(path)) {
      return [];
    }
    const codes = languages.map(l => l.code);
    const pairs: [string, string][] = codes.map(code => [urlCodeOfLanguage(code), origin + withLanguagePrefix(path, code)]);
    pairs.push(['x-default', origin + withLanguagePrefix(path, pickInitialLanguage(codes, []))]);
    return pairs;
  }

  /**
   * @description Replaces the `<link rel="alternate" hreflang>` elements of the head.
   * @param pairs `[hreflang, href]` pairs (empty = remove them all).
   */
  private setAlternates(pairs: [string, string][]): void {
    this.document.head.querySelectorAll('link[rel="alternate"][hreflang]').forEach(link => link.remove());
    for (const [hreflang, href] of pairs) {
      const link = this.document.createElement('link');
      link.setAttribute('rel', 'alternate');
      link.setAttribute('hreflang', hreflang);
      link.setAttribute('href', href);
      this.document.head.appendChild(link);
    }
  }

  /**
   * @description Whether the current route (or one of its parents) asks not to be listed.
   * @returns true with route data SEO_NOINDEX_DATA.
   */
  private currentRouteNoindex(): boolean {
    let snapshot: ActivatedRouteSnapshot | null | undefined = this.router.routerState?.snapshot?.root;
    while (snapshot) {
      if (snapshot.data?.[SEO_NOINDEX_DATA]) {
        return true;
      }
      snapshot = snapshot.firstChild;
    }
    return false;
  }

  /** @description Creates or updates <link rel="canonical">. */
  private setCanonical(href: string): void {
    let link = this.document.head.querySelector<HTMLLinkElement>('link[rel="canonical"]');
    if (!link) {
      link = this.document.createElement('link');
      link.setAttribute('rel', 'canonical');
      this.document.head.appendChild(link);
    }
    link.setAttribute('href', href);
  }

  /**
   * @description Creates or updates the JSON-LD block. `textContent` + JSON.stringify - the
   * values are never parsed as HTML.
   * @param data The object, null = remove the block.
   * @param id id of the script element.
   */
  private setJsonLd(data: Record<string, unknown> | null, id = JSON_LD_ID): void {
    let script = this.document.getElementById(id) as HTMLScriptElement | null;
    if (!data) {
      script?.remove();
      return;
    }
    if (!script) {
      script = this.document.createElement('script');
      script.id = id;
      script.type = 'application/ld+json';
      this.document.head.appendChild(script);
    }
    script.textContent = JSON.stringify(data);
  }
}
