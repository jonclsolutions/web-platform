/**
 * @file admin-localization.service.ts
 * @path src/app/core/services/admin-localization.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Static (bundled, non-editable-in-admin-UI) multi-language support for the
 * ADMIN interface itself - distinct from `LocalizationService`, which handles the PUBLIC
 * website's content translations (fetched from the backend, editable via
 * EditWebsiteComponent/EditEshopComponent). Admin UI strings live as plain JSON files
 * shipped with the frontend build (`assets/i18n/admin/{code}/{code}.json`), one file per
 * language, each with a matching flag icon in the same folder
 * (`assets/i18n/admin/{code}/{code}.png`) - json and icon deliberately live together
 * since they're the same "add a language" unit of work for a developer, not because
 * they're loaded together at runtime.
 *
 * Every installed application with its own admin (apps.registry.ts, `adminI18n`) adds its texts in
 * `apps/<id>/admin/i18n/{code}.json` (copied by angular.json to `assets/i18n/apps/<id>/admin/i18n/`):
 * its own sections (`sales-orders`, `projects` …) and its keys of shared sections (the names of its
 * menu items in `admin-layout`, its calendar entries, its permission descriptions …). They are
 * loaded together with the core file and merged into it section by section - a removed application
 * takes its texts with it.
 *
 * Each JSON file is a flat map of SECTION -> { key: string, ... }. `shared` is a
 * special section every component's `strings` getter automatically merges in (see
 * BaseDataComponent.strings) - keys common across the whole admin (confirm/cancel/save/
 * error/etc). Every other top-level key is a per-page/per-component section
 * (`user-request`, `administrators`, ...), populated gradually as pages migrate away
 * from hardcoded Czech text.
 *
 * @note Missing key / not-yet-loaded language intentionally returns the literal string
 * `'Cannot load text'` (English, always the same regardless of selected language) - NOT
 * a Czech fallback. This keeps the lookup logic simple (one failure mode, not "try
 * language X, then fall back to Czech, then fall back to key itself") and makes a
 * missing translation immediately obvious/greppable in the UI during development,
 * rather than silently masquerading as legitimate Czech copy.
 */

import { Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { BehaviorSubject, forkJoin, Observable, of } from 'rxjs';
import { catchError } from 'rxjs/operators';
import { migrateLegacyKey } from '../../shared/utils/legacy-storage';
import { APPS } from '../../apps/apps.registry';
import { hasCorePage } from '../config/core-pages';

const STORAGE_KEY = 'jsw_admin_language';
/** Former key of the language choice - moved to STORAGE_KEY on the first read. */
const LEGACY_STORAGE_KEY = 'rpsw_admin_language';
const DEFAULT_LANGUAGE = 'cz';
const FALLBACK_TEXT = 'Cannot load text';
export interface AdminLanguageMeta {
  code: string;
  name: string;
  icon: string;
}

/**
 * @description Every admin-UI language currently shipped with the frontend. Adding a
 * language means: add its JSON+PNG under `assets/i18n/admin/{code}/`, then add one
 * entry here. Deliberately a hardcoded list, not a directory scan - Angular's asset
 * pipeline has no runtime directory listing, and a static list is easier to review in
 * one place than inferring "what languages exist" from the filesystem.
 */
export const ADMIN_AVAILABLE_LANGUAGES: AdminLanguageMeta[] = [
  { code: 'cz', name: 'Čeština', icon: 'assets/i18n/admin/cz/cz.png' },
  { code: 'en', name: 'English', icon: 'assets/i18n/admin/en/en.png' },
];

/**
 * @description Loads and serves the currently selected admin-UI language. Selection is
 * persisted in `localStorage` (per-browser, not per-account - see project decision:
 * switching back is "2 clicks", not worth a backend round-trip/column).
 * @usage Injected directly by `BaseDataComponent` (covers ~99% of admin components via
 * inheritance) and manually by the handful of admin components that don't extend it
 * (e.g. `PersonalInfoComponent`, `EditWebsiteComponent`/`EditEshopComponent` - the
 * latter two already have their OWN unrelated i18n concern, the PUBLIC site's editable
 * content, so this is just one more injected service there, no conflict).
 */
@Injectable({
  providedIn: 'root'
})
export class AdminLocalizationService {
  /** Raw parsed JSON of the currently active language, or `null` before the first load
   * completes / after a failed load. `null` is a valid, expected transient state -
   * every lookup method treats it as "nothing loaded yet" and returns the fallback
   * text, never throws. */
  private translationsSource = new BehaviorSubject<Record<string, any> | null>(null);
  public translations$ = this.translationsSource.asObservable();

  private currentLanguageSource = new BehaviorSubject<string>(this.getStoredLanguage());
  public currentLanguage$ = this.currentLanguageSource.asObservable();

  /** Languages of the administration to choose from; only Czech when the core has no page Jazyky (core-pages.ts). */
  public readonly availableLanguages = hasCorePage('languages')
    ? ADMIN_AVAILABLE_LANGUAGES
    : ADMIN_AVAILABLE_LANGUAGES.filter(lang => lang.code === DEFAULT_LANGUAGE);
/**
 * @description Maps the internal admin language code (`cz` / `en` / ...) to the BCP-47 locale
 * string expected by Angular `DatePipe` / `registerLocaleData` (`cs-CZ` / `en-US` / ...). A new
 * language needs: 1) a mapping here, 2) its locale data registered in main.ts
 * (`registerLocaleData(localeXx)`), 3) JSON + PNG like the other languages.
 */
private readonly DATE_LOCALE_MAP: Record<string, string> = {
  cz: 'cs-CZ',
  en: 'en-US',
};

public getDateLocale(): string {
  return this.DATE_LOCALE_MAP[this.getCurrentLanguage()] ?? 'en-US';
}
  constructor(private http: HttpClient) {
    this.loadLanguage(this.currentLanguageSource.getValue());
  }

  private getStoredLanguage(): string {
    if (typeof localStorage === 'undefined') return DEFAULT_LANGUAGE;
    // a choice kept from the time the installation had more languages
    if (!hasCorePage('languages')) return DEFAULT_LANGUAGE;
    migrateLegacyKey(localStorage, STORAGE_KEY, LEGACY_STORAGE_KEY);
    return localStorage.getItem(STORAGE_KEY) || DEFAULT_LANGUAGE;
  }

  /**
   * @description Fetches the JSON for the given language code and publishes it. On
   * failure (missing file, network error, malformed JSON), publishes an empty object
   * rather than leaving the previous language's data in place - a failed switch should
   * visibly surface as `'Cannot load text'` everywhere, not silently keep showing the
   * old language (which would look like the switch silently did nothing, or worse,
   * like a successful switch to a language that happens to look identical).
   */
  private loadLanguage(code: string): void {
    const core$ = this.http.get<Record<string, any>>(`assets/i18n/admin/${code}/${code}.json`).pipe(
      catchError((err) => {
        console.error(`[AdminLocalizationService] Failed to load admin language "${code}":`, err);
        return of(null);
      })
    );
    const apps$: Observable<Record<string, any>>[] = APPS.filter(app => app.adminI18n).map(app =>
      this.http.get<Record<string, any>>(`assets/i18n/apps/${app.id}/admin/i18n/${code}.json`).pipe(
        catchError((err) => {
          console.error(`[AdminLocalizationService] Failed to load the admin texts of "${app.id}" (${code}):`, err);
          return of({});
        })
      )
    );
    forkJoin([core$, ...apps$]).subscribe(([core, ...apps]) => {
      this.translationsSource.next(core === null ? {} : AdminLocalizationService.mergeSections(core, apps));
    });
  }

  /**
   * @description Merges the texts of the applications into the core texts: a section only one
   *   file has is taken as it is, a section of both is merged key by key (application keys win) -
   *   also inside nested groups of keys, so an application adds e.g. its own error texts to
   *   `data-handler.codes` without dropping the ones of the core.
   * @param core Core texts of the language.
   * @param apps Texts of the applications.
   * @returns The merged texts.
   */
  static mergeSections(core: Record<string, any>, apps: Record<string, any>[]): Record<string, any> {
    let merged: Record<string, any> = { ...core };
    for (const texts of apps) {
      merged = AdminLocalizationService.mergeTexts(merged, texts ?? {});
    }
    return merged;
  }

  /**
   * @description Merges two groups of texts: keys of both groups that are groups themselves are
   *   merged the same way, any other value of `extra` wins.
   * @param base Texts kept unless `extra` has the key.
   * @param extra Texts added (and winning).
   * @returns A new merged group (the inputs are not changed).
   */
  private static mergeTexts(base: Record<string, any>, extra: Record<string, any>): Record<string, any> {
    const merged: Record<string, any> = { ...base };
    for (const [key, value] of Object.entries(extra)) {
      const current = merged[key];
      merged[key] = AdminLocalizationService.isGroup(current) && AdminLocalizationService.isGroup(value)
        ? AdminLocalizationService.mergeTexts(current, value)
        : value;
    }
    return merged;
  }

  /**
   * @description Whether a value is a group of texts (a plain object, not a list).
   * @param value Any value of a texts file.
   */
  private static isGroup(value: unknown): value is Record<string, any> {
    return !!value && typeof value === 'object' && !Array.isArray(value);
  }

  /**
   * @description Switches the active admin-UI language, persists the choice, and
   * (re)loads its JSON. Safe to call with a code not present in `availableLanguages`
   * (e.g. stale localStorage value from a language that was later removed) - the fetch
   * will simply fail and fall back to the empty-object/`'Cannot load text'` state above,
   * rather than the app crashing or silently doing nothing.
   */
  public setLanguage(code: string): void {
    if (typeof localStorage !== 'undefined') {
      localStorage.setItem(STORAGE_KEY, code);
    }
    this.currentLanguageSource.next(code);
    this.loadLanguage(code);
  }

  public getCurrentLanguage(): string {
    return this.currentLanguageSource.getValue();
  }

  /**
   * @description Synchronous single-string lookup by full dot path (e.g.
   * `'shared.confirm'`, `'user-request.save_failed'`) - for use in imperative code
   * (alert/confirm dialog text, thrown messages, anywhere a template binding isn't
   * available). Always resolves immediately from whatever is currently loaded; never
   * subscribes/waits, since callers need a plain `string` synchronously at the call site.
   * @param path Dot-separated path, first segment is the top-level JSON section.
   * @returns The resolved string, or `'Cannot load text'` if the language hasn't
   * loaded yet or the path doesn't resolve to a string.
   */
  public getValue(path: string): string {
    return this.findValue(path) ?? FALLBACK_TEXT;
  }

  /**
   * @description The text of a path when the loaded translations have it - for an optional text
   *   with a fallback (an own text of a page over a shared one, a plural form), where getValue
   *   would answer 'Cannot load text'.
   * @param path Dot-separated path, first segment is the top-level JSON section.
   * @returns The text, or null when it is missing (or the language has not loaded yet).
   */
  public findValue(path: string): string | null {
    const data = this.translationsSource.getValue();
    if (!data) return null;

    const resolved = path.split('.').reduce<any>(
      (acc, part) => (acc && typeof acc === 'object' ? acc[part] : undefined),
      data
    );
    return typeof resolved === 'string' ? resolved : null;
  }

  /**
   * @description Synchronous lookup of an entire section, shallow-merged with `shared`
   * (`shared` keys first, section-specific keys override same-named `shared` keys) -
   * for template binding via `BaseDataComponent.strings` (`{{ strings.confirm }}`,
   * `{{ strings.save_failed }}`, no need to prefix every binding with the section name).
   * @param section Top-level JSON section name (e.g. `'user-request'`). Empty string
   * or an unknown section resolves to just `shared` (or `{}` if not loaded yet).
   * @note Return type is deliberately `any` (not `Record<string, string>`) - JSON keys
   * are dynamic per-language content, not a fixed shape known at compile time, and
   * TypeScript's `noPropertyAccessFromIndexSignature` (enabled in this project's
   * strict config) would otherwise force every template binding to use bracket
   * notation (`strings['language_hint']`) instead of dot notation
   * (`strings.language_hint`), which defeats the whole point of a clean template API.
   */
  public getMergedSection(section: string): any {
    const data = this.translationsSource.getValue();
    if (!data) return {};

    const shared = (data['shared'] && typeof data['shared'] === 'object') ? data['shared'] : {};
    const own = (section && data[section] && typeof data[section] === 'object') ? data[section] : {};
    return { ...shared, ...own };
  }
}
