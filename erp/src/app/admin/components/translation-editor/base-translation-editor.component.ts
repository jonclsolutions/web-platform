/**
 * @file base-translation-editor.component.ts
 * @path src/app/admin/components/translation-editor/base-translation-editor.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shared logic of the admin translation editors: language list (add / toggle /
 * delete, flag upload), loading and editing translation keys against the CZ reference,
 * JSON upload/download and saving, the page tabs (texts, page titles, extra tabs of the
 * application). One page per module extends it; TranslationEditorViewComponent renders it.
 * @note i18n: `t()` = the key of the `translationSection` of the page when it has one (page
 * title, extra tabs, page names `pt_page_*`), otherwise the shared text of the section
 * `translation-editor`; messages with a language code use `.replace('{lang}', ...)`. The OnPush component is re-evaluated after a
 * language switch by `translations$.subscribe(() => markForCheck())` in the constructor.
 * @note `isDirty` (unsaved changes) - set by `updateValue()`, reset after saving, after a
 * (re)load of the translations, after adding and after deleting the current language. Drives
 * the "Save changes" button of the template.
 * @note Saving sends only the changed texts (`changes`) - the API merges them into the stored
 * language, so texts saved meanwhile in another tab or by another admin stay. One save at a
 * time (`saving`); a text edited again while it runs stays a change. The same text saved
 * meanwhile elsewhere is not overwritten unasked (409 → "Přepsat?", resolveConflicts()).
 * @note A language other than Czech is switched on only complete (texts, page titles, content of
 * the applications - `completeness`, API languages/{module}/completeness); until then its
 * switch-on says what is missing. A new language is created switched off. A text missing later
 * (an update of the application) shows 'Cannot load text' on the website - never another language.
 * @note A language that cannot be loaded (any error but 404 - a language without a file yet)
 * cannot be edited or saved (`loadFailed`): its empty texts must never be taken for the stored
 * ones. A newer load of the texts wins over an older one still running (another language).
 * @note `canUpdate`: the GET routes (`languages/{module}`, `translations/{module}/{lang}`) are
 * public (read by the public web), so only the mutating actions are guarded.
 *
 * @dependencies
 * - BaseDataComponent: CRUD state, i18n, alert dialog, permission service.
 * - DataHandler: multipart/form-data and REST requests for language assets.
 * - ResourceCacheService: TTL cache for the languages / translations fetch.
 */

import { ChangeDetectorRef, Directive, inject, OnInit, OnDestroy } from '@angular/core';
import { Observable, Subject, Subscription } from 'rxjs';
import * as Core from '../../../shared/imports/core-providers';
import { BaseDataComponent } from '../base-data/base-data.component';
import { ResourceCacheService } from '../../../core/services/resource-cache.service';
import { migrateLegacyKey } from '../../../shared/utils/legacy-storage';
import { AdminIconName } from '../admin-icon/admin-icon.component';
import { RowButton, RowButtonItems } from '../builders/row-button-builder/row-button';
import { AdminNotificationsService } from '../../../core/services/admin-notifications.service';
import { AdminModulesService } from '../../admin-modules.service';
import { announceTexts } from '../../../shared/utils/texts-broadcast';
import { ConfirmDialogService } from '../../../core/services/confirm-dialog.service';
import { APPS } from '../../../apps/apps.registry';
import { hasCorePage } from '../../../core/config/core-pages';
import type { FocusLangRequest } from './focus-lang';

/** @description Translation section of the texts shared by every translation editor. */
export const TRANSLATION_EDITOR_SECTION = 'translation-editor';

/** @description One page tab of the editor. */
export interface TranslationEditorTab {
  /** Key of the tab ('translations', 'page_titles' or the key of an extra tab). */
  key: string;
  /** Key of its label (page section first, then `translation-editor`). */
  labelKey: string;
  icon: AdminIconName;
  /** Attention kind of the notifications whose orange number the tab shows (missing texts). */
  attentionKind?: string;
}

/** @description Tabs of every editor: the texts and the browser page titles of the module. */
const BUILT_IN_TABS: TranslationEditorTab[] = [
  { key: 'translations', labelKey: 'tab_translations', icon: 'languages' },
  { key: 'page_titles', labelKey: 'tab_page_titles', icon: 'window' },
];

/**
 * @description Language metadata as returned by `languages/{module}`.
 */
export interface LangMeta {
  code: string;
  name: string;
  iconUrl?: string;
  active: boolean;
  isBuiltIn?: boolean;
}

/**
 * @description One flattened translation key (dot path) shown in the editor.
 */
/** Code of a language: two lowercase letters (ISO 639-1), as accepted by the API. */
export const LANGUAGE_CODE = /^[a-z]{2}$/;

/** Cache key of the central languages (GET `languages`) - ends with `:languages`, so a change on
 *  the page of the central languages drops it (ResourceCacheService.invalidateEndingWith()). */
export const CENTRAL_LANGUAGES_CACHE_KEY = 'central:languages';

export interface FlatKey {
  path: string;
  value: string;
  missing: boolean;
}

/** localStorage fallback for the language list (same key for every module, as before). */
const LS_KEY = 'jsw_languages';
/** Former key of the cached language list - moved to LS_KEY before the first read. */
const LEGACY_LS_KEY = 'rpsw_languages';

/**
 * @description Abstract base of the translation editor pages (EditWebsiteComponent,
 * EditEshopComponent).
 * @usage `export class EditXComponent extends BaseTranslationEditorComponent` + set the
 * abstract members and `translationSection`; template `<app-translation-editor-view [e]="this">`
 * with the panels of `extraTabs` as its content.
 * @note Implements a recursive diffing mechanism against a 'CZ' reference language to identify
 * untranslated keys.
 */
/** Keys of a refused JSON upload (API 422): the first ones of each kind and the counts. */
export interface UploadMismatch {
  missing: string[];
  unexpected: string[];
  missingCount: number;
  unexpectedCount: number;
}


/**
 * Parts of what a language lacks kept by the core, with the page where they are filled in
 * (`{lang}` = the language code) - next to `missingPartLinks` of the applications.
 */
export const CORE_MISSING_PART_LINKS: Readonly<Record<string, string>> = {
  company_texts: '/admin/core/settings?tab=brand&lang={lang}',
  // documents without a published version in the language (Legal documents, its language tab)
  legal_documents: '/admin/core/edit-legal?lang={lang}',
};

/**
 * @description Page where a part of what a language lacks is filled in (core, then the applications).
 * @param part Part of completeness (`company_texts`, `inquiry_email` …).
 * @returns Link with `{lang}`, or undefined (a part of the text page itself).
 */
export function missingPartLink(part: string): string | undefined {
  return CORE_MISSING_PART_LINKS[part] ?? APPS.map(app => app.missingPartLinks?.[part]).find(Boolean);
}

@Directive()
export abstract class BaseTranslationEditorComponent
  extends BaseDataComponent<any>
  implements OnInit, OnDestroy {

  /** Backend module whose languages/translations are edited (the id of the application). */
  protected abstract readonly MODULE: string;
  /** ResourceCache key of the language list of this module. */
  protected abstract readonly LANGUAGES_CACHE_KEY: string;
  /** ResourceCache key prefix of the translations of this module (+ language code). */
  protected abstract readonly TRANSLATIONS_CACHE_PREFIX: string;
  /** Permission required for any mutating action on the page. */
  protected abstract readonly UPDATE_PERMISSION: string;
  /**
   * Address of the texts page of the module when this editor is not it (the visual text editor):
   * a part of what a language lacks that is a tab there opens it (`?tab=<part>&lang=<code>`);
   * null = this is the texts page (its tabs open in place).
   */
  protected readonly TEXTS_PAGE_URL: string | null = null;

  private resourceCache = inject(ResourceCacheService);
  /** Orange numbers of the tabs (texts missing in an active language) - AdminNotificationsService. */
  private readonly notifications = inject(AdminNotificationsService);
  /** Permissions of the admin pages (the link to the central languages). */
  private readonly adminModules = inject(AdminModulesService);
  /** "Přepsat?" when texts were saved meanwhile elsewhere. */
  private readonly confirmDialog = inject(ConfirmDialogService);
  private readonly navigator = inject(Core.Router);

  /** Language asked for in a tab (window Jazyky → a part of what it lacks) - FocusLangRequest. */
  focusLang: FocusLangRequest | null = null;
  override apiEndpoint = 'save_translations';

  /** Extra page tabs of the application (after the texts and the page titles). */
  readonly extraTabs: TranslationEditorTab[] = [];
  /** Active page tab. */
  activeTab = 'translations';
  /** Tabs opened at least once - their panel stays created (hidden) from then on. */
  private readonly openedTabs = new Set<string>(['translations']);
  /** Unsaved edits of the tabs other than the texts (dot on the tab). */
  private readonly dirtyTabs = new Set<string>();

  /**
   * @description Text of the page: its own key when the page section has one, otherwise the
   *   shared text of `translation-editor`.
   * @param key Key without the section prefix.
   */
  public override t(key: string): string {
    const own = this.i18n.getMergedSection(this.translationSection)?.[key];
    return typeof own === 'string' ? own : this.i18n.getValue(`${TRANSLATION_EDITOR_SECTION}.${key}`);
  }

  /**
   * @description Readable path of a translation key for people who do not read keys: every part
   *   named by the module (`editor_key_labels` of its section - groups such as "home" → "Hlavní
   *   stránka") or by the common words of the editor (`editor_key_words`: heading → Nadpis…);
   *   another part is put together from its words (`story_heading_2` → "Nadpis příběhu 2" when
   *   named, else word by word), an index of a list becomes "#1". The exact key stays shown
   *   beside it (debugging).
   * @param path Dot path of the key (`home.hero.heading`).
   * @returns E.g. "Hlavní stránka › Úvod › Nadpis".
   */
  keyLabel(path: string): string {
    // the list of the texts asks for every row on every check - the names are kept per admin language
    const lang = this.i18n.getCurrentLanguage?.() ?? '';
    if (lang !== this.keyLabelLang) {
      this.keyLabelCache.clear();
      this.keyLabelLang = lang;
    }
    const cached = this.keyLabelCache.get(path);
    if (cached !== undefined) return cached;
    const result = this.buildKeyLabel(path);
    this.keyLabelCache.set(path, result);
    return result;
  }

  /**
   * @returns Whether the module names its groups of keys (`editor_key_labels` of its section) -
   *   only then the readable paths are shown (a module without them would get word-by-word
   *   names of its groups).
   */
  get hasKeyLabels(): boolean {
    const groups = this.i18n.getMergedSection(this.translationSection)?.editor_key_labels;
    return !!groups && typeof groups === 'object' && Object.keys(groups).length > 0;
  }

  /** Readable paths already put together (keyLabel), for `keyLabelLang`. */
  private readonly keyLabelCache = new Map<string, string>();
  private keyLabelLang = '';

  /**
   * @param path Dot path of the key.
   * @returns Its readable path (see keyLabel).
   */
  private buildKeyLabel(path: string): string {
    const groups: Record<string, unknown> = this.i18n.getMergedSection(this.translationSection)?.editor_key_labels ?? {};
    const words: Record<string, unknown> = this.i18n.getMergedSection(TRANSLATION_EDITOR_SECTION)?.editor_key_words ?? {};
    const named = (dictionary: Record<string, unknown>, part: string): string | null => {
      const value = dictionary[part];
      return typeof value === 'string' && value ? value : null;
    };
    const label = (part: string): string => {
      const whole = named(groups, part) ?? named(words, part);
      if (whole) return whole.charAt(0).toUpperCase() + whole.slice(1);
      const tokens = part.split(/[_\-]+/)
        .flatMap(token => { const split = /^([a-z]+)(\d+)$/i.exec(token); return split ? [split[1], split[2]] : [token]; })
        .filter(Boolean)
        .map(token => (/^\d+$/.test(token) ? token : named(words, token.toLowerCase()) ?? token))
        // one phrase: the words after the first in small letters (abbreviations - SEO, DIČ - kept)
        .map((word, index) => (index > 0 && /^\p{Lu}\p{Ll}/u.test(word) ? word.charAt(0).toLowerCase() + word.slice(1) : word));
      const text = tokens.join(' ');
      return text.charAt(0).toUpperCase() + text.slice(1);
    };
    return path.split('.').map(part => (/^\d+$/.test(part) ? `#${Number(part) + 1}` : label(part))).join(' › ');
  }

  /** @description Module of the editor (application id) - area of its page titles. */
  get module(): string {
    return this.MODULE;
  }

  /** @description Permission of every change on the page. */
  get updatePermission(): string {
    return this.UPDATE_PERMISSION;
  }

  /** @description Translation section of the page (page names of the page titles editor). */
  get section(): string {
    return this.translationSection;
  }

  /** @description Every tab of the page in order. */
  get tabs(): TranslationEditorTab[] {
    return [...BUILT_IN_TABS, ...this.extraTabs];
  }

  /** Stable buttons of the page tabs (row button builder). */
  private readonly tabButtons = new RowButtonItems();

  /**
   * @description Page tabs as row buttons: icon, label, dot for unsaved edits and the orange
   *   number of what is missing in an active language (the attention kind of the tab - the
   *   texts: `<module>_texts_missing`, the page titles: `<module>_page_titles_missing`; the same
   *   numbers as behind the orange dot in the menu); without any, the grey number of what the
   *   switched off languages being prepared still lack (`preparing` - the grey dot of the menu).
   */
  get tabItems(): RowButton[] {
    const kinds: Record<string, string> = {
      translations: `${this.MODULE}_texts_missing`,
      page_titles: `${this.MODULE}_page_titles_missing`,
    };
    return this.tabButtons.update(this.tabs.map(tab => {
      const key = kinds[tab.key] ?? tab.attentionKind;
      const kind = key ? this.notifications.kinds().find(k => k.kind === key) : undefined;
      const missing = kind?.count ?? 0;
      const preparing = kind ? AdminNotificationsService.preparingCount(kind) : 0;
      const titleKey = tab.key === 'page_titles' ? 'tab_missing_titles_title' : 'tab_missing_texts_title';
      return {
        value: tab.key, label: this.t(tab.labelKey), icon: tab.icon, dot: this.isTabDirty(tab.key),
        count: missing > 0 ? missing : preparing > 0 ? preparing : null,
        countTone: missing > 0 ? 'attention' as const : 'neutral' as const,
        title: missing > 0 ? this.t(titleKey).replace('{count}', String(missing))
          : preparing > 0 ? this.t('tab_preparing_title').replace('{count}', String(preparing)) : undefined,
      };
    }));
  }

  /**
   * @description Switches the page tab; the panel of a tab is created on its first open and
   *   stays created, so unsaved edits survive a tab switch.
   * @param tab Key of the tab.
   */
  switchTab(tab: string): void {
    this.activeTab = tab;
    this.openedTabs.add(tab);
    this.cd.markForCheck();
  }

  /**
   * @description Whether the panel of a tab was opened (and is therefore created).
   * @param tab Key of the tab.
   */
  isTabOpened(tab: string): boolean {
    return this.openedTabs.has(tab);
  }

  /**
   * @description Whether a tab has unsaved edits (the texts: `isDirty`).
   * @param tab Key of the tab.
   */
  isTabDirty(tab: string): boolean {
    return tab === 'translations' ? this.isDirty : this.dirtyTabs.has(tab);
  }

  /** @returns Whether any tab of the page has unsaved edits (asked before leaving the page). */
  get hasUnsavedChanges(): boolean {
    return this.tabs.some(tab => this.isTabDirty(tab.key));
  }

  /**
   * @description Marks the unsaved edits of a tab (event `dirtyChange` of its editor).
   * @param tab Key of the tab.
   * @param dirty Whether it has unsaved edits.
   */
  setTabDirty(tab: string, dirty: boolean): void {
    if (dirty) this.dirtyTabs.add(tab); else this.dirtyTabs.delete(tab);
    this.cd.markForCheck();
  }

  private readonly LANGUAGES_TTL_MS = 10 * 60 * 1000;
  private readonly TRANSLATIONS_TTL_MS = 2 * 60 * 1000;

  languages: LangMeta[] = [];
  currentLang: string = 'cz';

  translations: any = {};
  czTranslations: any = {};
  flattenedKeys: FlatKey[] = [];
  /**
   * Keys switched off on the public pages of the application (e.g. the copyright line of the
   * footer - FooterCopyrightOptionComponent): an empty one is not "missing" (the API counts the
   * same - AppManifest::hiddenTextKeys()).
   */
  private hiddenTextKeys = new Set<string>();
  filteredKeys: FlatKey[] = [];
  searchQuery: string = '';

  /**
   * The texts of the current language were saved: the saved texts by key as the API stored them
   * (the visual text editor hands its drafts over).
   */
  readonly saved$ = new Subject<Record<string, string>>();
  /** A save of the texts is running (the save button and Ctrl+S wait for it). */
  saving = false;
  /**
   * The texts of the current language could not be loaded (not a missing file - the server or
   * the network failed): nothing can be edited or saved until a load succeeds.
   */
  loadFailed = false;
  /** Running load of the texts of a language (a newer one cancels it). */
  private loadSubscription: Subscription | null = null;
  /** Count of the loads of the texts (a save answered after a new load leaves its state alone). */
  private loadCount = 0;
  /** The success window after saving the texts (the visual editor shows its own quiet "Uloženo"). */
  saveAlert = true;

  /** Unsaved changes of the currently edited language (drives the state of the "Save changes" button). */
  isDirty: boolean = false;
  /**
   * Paths of the texts changed since the last load / save - their count is shown on the save
   * button ("Uložit změny (3)"); cleared together with `isDirty`.
   */
  changedPaths = new Set<string>();
  /**
   * Saved values of the texts of the language (as loaded / saved - built with the flat list) - a
   * text written back to it is no longer a change; "Vrátit uloženou verzi" / ↺ restores it.
   * @note Taken at the load, not at the first edit: the field of the list writes the new value
   *   into the flat list (ngModel) before `updateValue()` runs.
   */
  private savedValues = new Map<string, string>();

  /** The address asked for the window "Jazyky" (`?languages=open`) - opened once by the view. */
  languagesWindowRequested = false;

  showAddForm: boolean = false;
  /** Central language chosen in the window of adding a language. */
  newLangCode: string = '';
  /** Central languages (Core → Jazyky) - the window of adding offers the ones not offered yet. */
  catalog: LangMeta[] = [];
  /** The central languages could not be loaded. */
  catalogFailed = false;
  /**
   * What every language other than Czech still lacks: code → part (`texts`, `page_titles`, `faq`…)
   * → count; {} = complete. Unknown (not loaded yet) = the API decides on the switch-on.
   */
  completeness: Record<string, Record<string, number>> = {};
  addFormError: string = '';

  showUploadModal: boolean = false;
  uploadLangCode: string = '';
  uploadError: string = '';
  uploadSuccess: string = '';
  /** Keys of a refused upload that do not match the primary language (missing / extra), with counts. */
  uploadMismatch: UploadMismatch | null = null;

  langToDelete: LangMeta | null = null;

  /**
   * The list shows only the missing texts ("Chybí" toggle of the search row) - combined with the
   * search, kept on a language switch, turned off by the toggle again.
   */
  onlyMissing: boolean = false;

  /** @returns Count of keys currently marked as missing in the active language. */
  get missingCount(): number { return this.filteredKeys.filter(k => k.missing).length; }
  /** @returns All texts of the active language (not narrowed by the search / the missing filter). */
  get langTotal(): number    { return this.flattenedKeys.length; }
  /** @returns Filled texts of the active language (not narrowed by the search / the missing filter). */
  get langFilled(): number   { return this.flattenedKeys.filter(k => !k.missing && k.value?.trim()).length; }
  /** @returns Missing texts of the active language (not narrowed by the search / the missing filter). */
  get langMissing(): number  { return this.flattenedKeys.filter(k => k.missing).length; }
  /** @returns Total number of keys currently filtered. */
  get totalCount(): number   { return this.filteredKeys.length; }
  /** @returns Count of translated keys currently filtered. */
  get filledCount(): number  { return this.filteredKeys.filter(k => !k.missing && k.value?.trim()).length; }

  /**
   * @description Whether the current actor may perform any mutating action on this
   * page (save translations, upload JSON, add/toggle/delete a language). Viewing needs
   * no frontend gate - see the file header.
   */
  get canUpdate(): boolean {
    return this.permissionService.hasPermission(this.UPDATE_PERMISSION);
  }

  /** @returns Whether the texts of the current language may be edited (permission, loaded). */
  get canEditTexts(): boolean {
    return this.canUpdate && !this.loadFailed;
  }

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
  ) {
    super(dataHandler, cd, genericTableService);
    this.i18n.translations$.pipe(Core.takeUntil(this.destroy$)).subscribe(() => this.cd.markForCheck());
  }

  override ngOnInit(): void {
    this.loadLanguages();
  }

  /**
   * @description Fetches language metadata from the server (through the TTL cache), falling back
   * to local storage if necessary.
   * @param force Bypass cache - called after adding / deleting / toggling a language.
   */
  private loadLanguages(force: boolean = false): void {
    if (force) {
      this.resourceCache.invalidate(this.LANGUAGES_CACHE_KEY);
    }

    this.resourceCache.get(
      this.LANGUAGES_CACHE_KEY,
      () => this.dataHandler.get<LangMeta[]>(`languages/${this.MODULE}`),
      this.LANGUAGES_TTL_MS
    )
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: (res) => {
          this.languages = Array.isArray(res) ? res : this.getBuiltInLanguages();  // payload = the list (finding #6)
          this.persistMetaToLocalStorage();
          this.afterLanguagesLoaded();
        },
        error: (err) => {
          console.error('Language load error:', err);
          migrateLegacyKey(localStorage, LS_KEY, LEGACY_LS_KEY);
          const cached = localStorage.getItem(LS_KEY);
          this.languages = cached ? JSON.parse(cached) : this.getBuiltInLanguages();
          this.afterLanguagesLoaded();
        }
      });
  }

  private getBuiltInLanguages(): LangMeta[] {
    return [
      { code: 'cz', name: 'Čeština', iconUrl: undefined, active: true, isBuiltIn: true }
    ];
  }

  /** Whether there are languages to manage (core-pages.ts); without them only the Czech texts are edited. */
  readonly hasLanguages = hasCorePage('languages');

  /** @description Asks what the languages still lack (for their switch-on) - only with the edit permission. */
  loadCompleteness(): void {
    if (!this.canUpdate || !this.hasLanguages) return;
    this.dataHandler.getQuietly<Record<string, Record<string, number>>>(`languages/${this.MODULE}/completeness`)
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: (result) => {
          this.completeness = result && typeof result === 'object' ? result : {};
          this.cd.markForCheck();
        },
        // unknown: the switch-on is left to the API (it refuses an incomplete language)
        error: () => undefined,
      });
  }

  /**
   * @param code Language code.
   * @returns What it lacks per part ([] when complete or not known), in the order of the parts.
   */
  missingPartsOf(code: string): { part: string; label: string; count: number }[] {
    const parts = this.completeness[code];
    if (!parts) return [];
    return Object.entries(parts)
      .filter(([, count]) => count > 0)
      .map(([part, count]) => ({ part, count, label: this.partName(part) }));
  }

  /**
   * @description Opens where a part of what a language lacks is filled in (a click in the window
   *   Jazyky): the texts → the list of its missing texts; a tab of this page (page titles, FAQ …)
   *   → the tab in that language; a part of another page (an e-mail - `missingPartLinks` of the
   *   application; the company profile texts - CORE_MISSING_PART_LINKS) → that page in the language.
   * @param code Language code.
   * @param part Part of completeness (`texts`, `page_titles`, `faq`, `inquiry_email` …).
   */
  openMissingPart(code: string, part: string): void {
    if (part === 'texts') {
      // the visual editor lists the missing texts of the open language itself
      if (!this.TEXTS_PAGE_URL) this.showMissingIn(code);
      return;
    }
    if (!this.TEXTS_PAGE_URL && this.tabs.some(tab => tab.key === part)) {
      this.switchTab(part);
      this.focusLang = { code, seq: (this.focusLang?.seq ?? 0) + 1 };
      this.cd.markForCheck();
      return;
    }
    const link = missingPartLink(part);
    if (link) {
      this.navigator.navigateByUrl(link.replace('{lang}', encodeURIComponent(code)));
    } else if (this.TEXTS_PAGE_URL) {
      this.navigator.navigateByUrl(`${this.TEXTS_PAGE_URL}?tab=${encodeURIComponent(part)}&lang=${encodeURIComponent(code)}`);
    }
  }

  /**
   * @param part Part of what a language lacks.
   * @returns Whether it can be opened (texts, a tab, a linked page) - otherwise plain text (the
   *   texts in the visual editor: their list is beside it).
   */
  canOpenMissingPart(part: string): boolean {
    if (part === 'texts') return !this.TEXTS_PAGE_URL;
    return !!this.TEXTS_PAGE_URL || this.tabs.some(tab => tab.key === part) || !!missingPartLink(part);
  }

  /**
   * @description The tab and the language named in the address (`?tab=faq&lang=pl` - a part of
   *   what a language lacks clicked in the visual editor): opens the tab in that language;
   *   `?languages=open` asks for the window "Jazyky" (TranslationEditorViewComponent opens it).
   * @param params Query parameters of the page.
   */
  protected openTabOfUrl(params: { get(name: string): string | null }): void {
    // `?languages=open` (a link of the page of the central languages): the window "Jazyky" opens
    if (params.get('languages') === 'open' && this.hasLanguages) this.languagesWindowRequested = true;
    const tab = params.get('tab');
    if (!tab || !this.tabs.some(t => t.key === tab)) return;
    this.switchTab(tab);
    const lang = params.get('lang');
    if (lang) this.focusLang = { code: lang, seq: (this.focusLang?.seq ?? 0) + 1 };
  }

  /**
   * @param code Language code.
   * @returns What it lacks as one line ("Texty 12 · Názvy stránek 3"), '' when complete or unknown.
   */
  missingSummary(code: string): string {
    return this.missingPartsOf(code).map(item => `${item.label} ${item.count}`).join(' · ');
  }

  /**
   * @param code Language code.
   * @returns Whether it lacks texts of this page (the list can show them - showMissingIn()).
   */
  lacksTexts(code: string): boolean {
    return (this.completeness[code]?.['texts'] ?? 0) > 0;
  }

  /**
   * @param lang Language.
   * @returns Whether it may be switched on now: Czech / an active one always; another one when it
   *   is known to lack nothing, or when its completeness is not known (the API decides).
   */
  canActivate(lang: LangMeta): boolean {
    return !!lang.isBuiltIn || lang.active || this.missingPartsOf(lang.code).length === 0;
  }

  /**
   * @param part Part of what a language lacks.
   * @returns Its name (`completeness_parts` of the editor texts; the part itself when unknown).
   */
  private partName(part: string): string {
    const names = this.i18n.getMergedSection(TRANSLATION_EDITOR_SECTION)?.completeness_parts;
    const name = names && typeof names === 'object' ? names[part] : null;
    return typeof name === 'string' && name ? name : part;
  }

  private afterLanguagesLoaded(): void {
    this.loadCompleteness();
    this.loadCzReference(() => {
      this.loadLang(this.currentLang);
    });
  }

  private persistMetaToLocalStorage(): void {
    const stripped = this.languages.map(({ iconUrl, ...rest }) => rest);
    try { localStorage.setItem(LS_KEY, JSON.stringify(stripped)); localStorage.removeItem(LEGACY_LS_KEY); } catch {}
  }

  /**
   * @description Unified load of the translations of a language through the TTL cache SHARED by
   * `loadCzReference()` (CZ reference structure) and `refreshTranslations()` (active language).
   * @param lang Language code.
   * @param force Bypass cache.
   */
  private fetchTranslations(lang: string, force: boolean = false): Observable<any> {
    const key = `${this.TRANSLATIONS_CACHE_PREFIX}${lang}`;
    if (force) {
      this.resourceCache.invalidate(key);
    }
    return this.resourceCache.get(
      key,
      // quietly: the editor explains a failure itself (a missing language is no error)
      () => this.dataHandler.getQuietly<any>(`translations/${this.MODULE}/${lang}`),
      this.TRANSLATIONS_TTL_MS
    );
  }

  /**
   * @description Loads CZ as the master reference structure to identify missing keys in other
   * languages.
   * @param callback Optional hook to trigger once the reference data is fetched.
   */
  private loadCzReference(callback?: () => void): void {
    this.fetchTranslations('cz')
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: (data) => {
          this.czTranslations = structuredClone(data ?? {});
          callback?.();
        },
        error: () => {
          this.czTranslations = {};
          callback?.();
        }
      });
  }

  /**
   * @description Switches active context to a specific language code.
   * @param lang The ISO code of the language to load.
   */
  loadLang(lang: string): void {
    if (this.currentLang === lang && Object.keys(this.translations).length > 0) return;
    this.currentLang = lang;
    this.refreshTranslations();
  }

  /**
   * @description Loads the texts of the current language again (unsaved edits are dropped). A
   *   load still running for another language is cancelled - its answer must never fill this one.
   *   A language without a file yet (404) gets the empty keys of Czech; any other failure leaves
   *   the language unloaded (`loadFailed` - nothing to edit or save).
   */
  public refreshTranslations(): void {
    this.isDirty = false;
    this.changedPaths.clear();
    this.errorMessage = null;
    this.loadFailed = false;
    this.loadCount++;
    this.cd.markForCheck();

    const lang = this.currentLang;
    this.loadSubscription?.unsubscribe();
    this.loadSubscription = this.fetchTranslations(lang)
      .pipe(
        Core.takeUntil(this.destroy$),
        Core.finalize(() => {
          this.cd.markForCheck();
          setTimeout(() => this.resizeAllTextareas(), 50);
        })
      )
      .subscribe({
        next: (data) => {
          if (lang !== this.currentLang) return;
          // a private copy - the cached response must stay untouched
          this.translations = structuredClone(data ?? {});
          this.buildFlatList();
          const edits = this.editsAfterLoad;
          this.editsAfterLoad = null;
          // in the order they were made - the last edited stays the first of the list
          edits?.forEach(edit => this.updateValue(edit.path, edit.value));
          this.applyFilter();
          if (this.missingAfterLoad) {
            this.missingAfterLoad = false;
            this.filterMissing();
          }
        },
        error: (err) => {
          if (lang !== this.currentLang) return;
          this.editsAfterLoad = null;
          if (err?.status !== 404) {
            // the stored texts are unknown - empty fields would look like missing texts and a
            // save would write them
            this.loadFailed = true;
            this.translations = {};
            this.flattenedKeys = [];
            this.savedValues = new Map();
            this.applyFilter();
            this.alertDialogService.open(
              this.i18n.getValue('shared.error'),
              this.t('translations_load_failed_message').replace('{lang}', lang),
              'danger'
            );
            return;
          }
          this.translations = this.buildEmptyFromCz(this.czTranslations);
          this.buildFlatList();
          this.applyFilter();
          this.alertDialogService.open(
            this.t('info_title'),
            this.t('translations_not_found_message').replace('{lang}', lang),
            'info'
          );
        }
      });
  }

  /**
   * @description Compares current language structure against the CZ master reference to identify
   * missing content.
   */
  private buildFlatList(): void {
    this.flattenedKeys = [];
    this.savedValues = new Map();
    const czFlat  = this.flattenToMap(this.czTranslations);
    const curFlat = this.flattenToMap(this.translations);

    for (const [path] of czFlat.entries()) {
      const rawVal = curFlat.get(path) ?? '';
      const curVal = typeof rawVal === 'string' ? rawVal : String(rawVal);

      this.flattenedKeys.push({
        path,
        value: curVal,
        missing: !this.hiddenTextKeys.has(path) && curVal.trim() === ''
      });
    }

    for (const [path, val] of curFlat.entries()) {
      if (!czFlat.has(path)) {
        const safeVal = typeof val === 'string' ? val : String(val);
        this.flattenedKeys.push({ path, value: safeVal, missing: false });
      }
    }
    for (const key of this.flattenedKeys) {
      this.savedValues.set(key.path, key.value);
    }
  }

  private flattenToMap(obj: any, path: string = '', map = new Map<string, string>()): Map<string, string> {
    for (const key in obj) {
      const newPath = path ? `${path}.${key}` : key;
      if (typeof obj[key] === 'object' && obj[key] !== null) {
        this.flattenToMap(obj[key], newPath, map);
      } else {
        map.set(newPath, obj[key] ?? '');
      }
    }
    return map;
  }

  /**
   * @description The texts of a language laid over the empty structure of Czech: own texts win,
   *   keys of Czech the language does not have stay "".
   * @param empty buildEmptyFromCz() of the Czech texts.
   * @param texts Texts of the language.
   */
  private withMissingKeys(empty: any, texts: any): any {
    if (typeof texts !== 'object' || texts === null) return texts ?? empty;
    if (typeof empty !== 'object' || empty === null) return texts;
    const result: any = { ...empty };
    for (const key of Object.keys(texts)) {
      result[key] = this.withMissingKeys(empty[key], texts[key]);
    }
    return result;
  }

  private buildEmptyFromCz(obj: any): any {
    if (typeof obj !== 'object' || obj === null) return '';
    const result: any = {};
    for (const key in obj) {
      result[key] = this.buildEmptyFromCz(obj[key]);
    }
    return result;
  }

  /**
   * @description Narrows the list by the search (key or text) and, with `onlyMissing`, to the
   *   missing texts. A text filled meanwhile stays in the list until the next filtering - the row
   *   being typed into never disappears.
   */
  applyFilter(): void {
    const q = this.searchQuery.toLowerCase().trim();
    // the readable path counts too ("nadpis" finds the headings)
    const withLabels = !!q && this.hasKeyLabels;
    this.filteredKeys = this.flattenedKeys.filter(k =>
      (!this.onlyMissing || k.missing) &&
      (!q || k.path.toLowerCase().includes(q) || String(k.value || '').toLowerCase().includes(q) || (withLabels && this.keyLabel(k.path).toLowerCase().includes(q)))
    );
    this.cd.markForCheck();
  }

  /** @description Shows only the missing texts (clears the search) - the banner, the statistics. */
  filterMissing(): void {
    this.searchQuery = '';
    this.onlyMissing = true;
    this.applyFilter();
  }

  /** @description The "Chybí" toggle of the search row: only the missing texts on / off (the search stays). */
  toggleMissing(): void {
    this.onlyMissing = !this.onlyMissing;
    this.applyFilter();
    setTimeout(() => this.resizeAllTextareas(), 10);
  }

  /**
   * @description Throws away the unsaved edits of the open language - its texts are loaded again
   *   in the saved version (the search and the missing filter stay).
   */
  discardChanges(): void {
    this.refreshTranslations();
  }

  /**
   * @description The sent texts become the saved ones, as the API stored them (plain text - the
   *   field then shows that). A text edited again while the save ran stays a change.
   * @param sent Texts sent by the save.
   * @param stored Texts as stored by the API, by key.
   * @returns The saved texts by key.
   */
  private markSaved(sent: { path: string; value: string }[], stored: Record<string, string>): Record<string, string> {
    const saved: Record<string, string> = {};
    for (const { path, value } of sent) {
      const text = typeof stored[path] === 'string' ? stored[path] : value;
      saved[path] = text;
      this.savedValues.set(path, text);
      const current = this.currentValueOf(path);
      if (current === value && text !== value) {
        this.writeValue(path, text);
      }
      if (this.currentValueOf(path) === text) {
        this.changedPaths.delete(path);
      }
    }
    this.isDirty = this.changedPaths.size > 0;
    return saved;
  }

  /** A language opened from the "texts missing" banner shows only its missing texts once loaded. */
  private missingAfterLoad = false;
  /** Unsaved edits written again once the texts are loaded (an upload of the open language). */
  private editsAfterLoad: { path: string; value: string }[] | null = null;

  /**
   * @description Active languages missing texts - the split of the attention kind
   *   `<module>_texts_missing` (the same numbers as the orange dot in the menu), most missing first.
   * @returns Code, name (from the language list, else the code) and count of every such language.
   */
  get missingLanguages(): { code: string; name: string; count: number }[] {
    const kind = this.notifications.kinds().find(k => k.kind === `${this.MODULE}_texts_missing`);
    return Object.entries(kind?.languages ?? {})
      .filter(([, count]) => count > 0)
      .sort(([, a], [, b]) => b - a)
      .map(([code, count]) => ({ code, count, name: this.languages.find(l => l.code === code)?.name ?? code.toUpperCase() }));
  }

  /**
   * @description Number on a language tab of the texts: the texts it misses - an active language
   *   orange (visitors see 'Cannot load text'), a switched off one grey (being prepared); the
   *   numbers of `<module>_texts_missing` (`languages` / `preparing`), like the menu.
   * @param lang Language.
   * @returns Count and tone, null when it lacks nothing (or nothing is known).
   */
  langTabMissing(lang: LangMeta): { count: number; tone: 'attention' | 'neutral' } | null {
    const kind = this.notifications.kinds().find(k => k.kind === `${this.MODULE}_texts_missing`);
    const count = (lang.active ? kind?.languages : kind?.preparing)?.[lang.code] ?? 0;
    return count > 0 ? { count, tone: lang.active ? 'attention' : 'neutral' } : null;
  }

  /** @returns All texts missing in the active languages (sum of missingLanguages). */
  get missingTotal(): number {
    return this.missingLanguages.reduce((sum, item) => sum + item.count, 0);
  }

  /**
   * @description Banner button: opens a language with only its missing texts (the current
   *   language is filtered at once, another one after it loads).
   * @param code Language code.
   */
  showMissingIn(code: string): void {
    if (this.currentLang === code && this.flattenedKeys.length) {
      this.filterMissing();
      return;
    }
    this.missingAfterLoad = true;
    this.loadLang(code);
  }

  resetFilter(): void {
    this.searchQuery = '';
    this.applyFilter();
    setTimeout(() => this.resizeAllTextareas(), 10);
  }

  /**
   * @description Writes the new value of the key into `translations` (nested structure) and the
   * flat list and marks the page as unsaved.
   * @param path Dot path of the key (e.g. `hero.heading`).
   * @param newValue New translation value.
   */
  updateValue(path: string, newValue: string): void {
    if (this.loadFailed) return;
    this.writeValue(path, newValue);

    // the last edited text goes to the end (the editor lists them from the last one); a text
    // written back to its saved value is no longer a change
    this.changedPaths.delete(path);
    if (newValue !== this.savedValueOf(path)) {
      this.changedPaths.add(path);
    }
    this.isDirty = this.changedPaths.size > 0;
    this.cd.markForCheck();
  }

  /**
   * @description Writes a text into `translations` (nested) and the flat list - no change tracking.
   * @param path Dot path of the key.
   * @param value Text.
   */
  private writeValue(path: string, value: string): void {
    const keys = path.split('.');
    let temp = this.translations;
    for (let i = 0; i < keys.length - 1; i++) {
      if (!temp[keys[i]]) temp[keys[i]] = {};
      temp = temp[keys[i]];
    }
    temp[keys[keys.length - 1]] = value;

    const item = this.flattenedKeys.find(k => k.path === path);
    if (item) {
      item.value   = value;
      item.missing = !this.hiddenTextKeys.has(path) && (typeof value === 'string' ? value : String(value)).trim() === '';
    }
  }

  /**
   * @description Marks a text switched off / on on the public pages (the host page's option, e.g.
   *   the copyright switch): a switched-off one is not missing even when empty.
   * @param path Dot path of the key.
   * @param hidden True = switched off on the public pages.
   */
  setTextHidden(path: string, hidden: boolean): void {
    if (hidden) this.hiddenTextKeys.add(path);
    else this.hiddenTextKeys.delete(path);
    const item = this.flattenedKeys.find(k => k.path === path);
    if (item) item.missing = !hidden && item.value.trim() === '';
    this.cd.markForCheck();
  }

  /**
   * @param path Dot path of the key.
   * @returns Its current (possibly edited) text.
   */
  private currentValueOf(path: string): string {
    const item = this.flattenedKeys.find(k => k.path === path);
    return item ? item.value : '';
  }

  /**
   * @param path Dot path of the key.
   * @returns Its saved text (before the unsaved edit; the current one when not changed).
   */
  savedValueOf(path: string): string {
    return this.savedValues.get(path) ?? '';
  }

  /**
   * @description Restores the saved text of one changed key (no confirmation - one text, the
   *   edit can be written again); the other edits stay.
   * @param path Dot path of the key.
   */
  revertValue(path: string): void {
    if (!this.canUpdate || !this.changedPaths.has(path)) return;
    this.updateValue(path, this.savedValueOf(path));
    setTimeout(() => this.resizeAllTextareas(), 0);
  }

  /** @returns The changed texts of the language, the last edited first (key and current text). */
  get changedTexts(): { path: string; value: string }[] {
    return [...this.changedPaths].reverse().map(path => ({ path, value: this.flattenedKeys.find(k => k.path === path)?.value ?? '' }));
  }

  adjustHeight(event: any): void {
    const el = event.target;
    el.style.height = 'auto';
    el.style.height = el.scrollHeight + 'px';
  }

  /**
   * @description Batch-resizes all textarea elements without layout thrashing: three separate
   * passes (reset -> bulk read -> bulk write) force one reflow for the whole batch instead of
   * one per element (interleaving the scrollHeight read and the style.height write per element
   * caused a ~1 s freeze on pages with many translation keys). Runs purely on the client after
   * the data arrived (network or cache).
   */
  private resizeAllTextareas(): void {
    const elements = Array.from(document.querySelectorAll<HTMLTextAreaElement>('.ew-edit-input'));
    if (elements.length === 0) return;

    // Pass 1: reset (write)
    elements.forEach(el => { el.style.height = 'auto'; });
    // Pass 2: read (one forced reflow for the whole batch)
    const heights = elements.map(el => el.scrollHeight);
    // Pass 3: write
    elements.forEach((el, i) => { el.style.height = `${heights[i]}px`; });
  }

  /**
   * @description Saves the currently edited language. Invalidates the cache key of the language on
   * success.
   */
  onSubmit(): void {
    this.submitChanges(false);
  }

  /**
   * @description Sends the changed texts of the language (with the saved text each edit started
   *   from - the API refuses texts saved meanwhile elsewhere, 409, unless `force`). Quietly: a
   *   failure is told once, by the editor itself.
   * @param force Overwrite texts saved meanwhile elsewhere (the admin chose so).
   */
  private submitChanges(force: boolean): void {
    if (!this.canEditTexts || this.saving || this.changedPaths.size === 0) return;

    const lang = this.currentLang;
    const loadCount = this.loadCount;
    // only the changed texts - the API merges them into the stored language
    const changes = [...this.changedPaths].map(path => ({ path, value: this.currentValueOf(path), base: this.savedValueOf(path) }));
    this.saving = true;
    this.cd.markForCheck();

    this.dataHandler.postQuietly<{ values?: Record<string, string> } | null>(`save_translations/${this.MODULE}`, force ? { lang, changes, force } : { lang, changes }).pipe(
      Core.takeUntil(this.destroy$),
      Core.finalize(() => {
        this.saving = false;
        this.cd.markForCheck();
      })
    ).subscribe({
      next: (answer) => {
        this.resourceCache.invalidate(`${this.TRANSLATIONS_CACHE_PREFIX}${lang}`);
        // open tabs of the website in this browser show the saved texts at once
        announceTexts({ kind: 'texts', module: this.MODULE, lang });
        this.notifications.refresh(); // the orange numbers follow the saved texts at once
        this.loadCompleteness(); // what the languages lack for their switch-on
        if (lang !== this.currentLang || loadCount !== this.loadCount) {
          // the texts were loaded again meanwhile (another language, discarded edits) - their
          // state is not this save's; a reload of the same language shows what is stored now
          if (lang === this.currentLang && !this.isDirty) this.refreshTranslations();
          return;
        }
        const saved = this.markSaved(changes, answer?.values ?? {});
        if (this.saveAlert) {
          this.alertDialogService.open(
            this.t('admin_title'),
            this.t('translations_saved_message').replace('{lang}', lang),
            'success'
          );
        }
        this.applyFilter();
        this.saved$.next(saved);
        this.cd.markForCheck();
      },
      error: (err) => {
        const details = err?.status === 409 ? err?.error?.errors : null;
        const conflicts = Array.isArray(details?.conflicts) ? details.conflicts as { path: string; value: string }[] : null;
        if (conflicts && lang === this.currentLang && loadCount === this.loadCount) {
          void this.resolveConflicts(conflicts, Number(details.conflict_count) || conflicts.length);
          return;
        }
        this.alertDialogService.open(this.i18n.getValue('shared.error'), this.t('save_failed_message'), 'danger');
      }
    });
  }

  /**
   * @description Texts saved meanwhile elsewhere (another tab, another admin): the admin chooses to
   *   overwrite them with the own edits (saved again with `force`), or to keep them - they become
   *   the saved texts (shown as the saved version, ↺ restores them) and the own edits stay
   *   unsaved changes to look at.
   * @param conflicts The texts with their stored version (the first ones).
   * @param count Count of all of them.
   */
  private async resolveConflicts(conflicts: { path: string; value: string }[], count: number): Promise<void> {
    const keys = conflicts.slice(0, 3).map(conflict => conflict.path).join(', ') + (count > 3 ? ' …' : '');
    const overwrite = await this.confirmDialog.open(
      this.t('save_conflict_title'),
      this.t('save_conflict_message').replace('{count}', String(count)).replace('{keys}', keys),
      { confirm: this.t('save_conflict_overwrite'), cancel: this.t('save_conflict_keep') }
    );
    if (overwrite) {
      this.submitChanges(true);
      return;
    }
    for (const { path, value } of conflicts) {
      this.savedValues.set(path, typeof value === 'string' ? value : '');
      if (this.currentValueOf(path) === this.savedValueOf(path)) this.changedPaths.delete(path);
    }
    this.isDirty = this.changedPaths.size > 0;
    this.cd.markForCheck();
  }

  /**
   * @description Opens the window of adding a language: the central languages (Core → Jazyky)
   *   the application does not offer yet are loaded to choose from.
   */
  openAddForm(): void {
    this.showAddForm  = true;
    this.newLangCode  = '';
    this.addFormError = '';
    this.catalogFailed = false;
    this.resourceCache.get(CENTRAL_LANGUAGES_CACHE_KEY, () => this.dataHandler.get<LangMeta[]>('languages'), this.LANGUAGES_TTL_MS)
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: (res) => {
          this.catalog = Array.isArray(res) ? res : [];
          this.cd.markForCheck();
        },
        error: () => {
          this.catalog = [];
          this.catalogFailed = true;
          this.cd.markForCheck();
        },
      });
    this.cd.markForCheck();
  }

  /** Central languages the application does not offer yet (the choice of the window). */
  get catalogChoices(): LangMeta[] {
    return this.catalog.filter(lang => !this.languages.some(own => own.code === lang.code));
  }

  /** Address of the page of the central languages when the user may open it, else null. */
  get centralLanguagesUrl(): string | null {
    return this.adminModules.pageUrl('core', 'languages');
  }

  closeAddForm(): void {
    this.showAddForm = false;
    this.cd.markForCheck();
  }

  /**
   * @description Offers the chosen central language in the application (switched off - its texts
   *   are written first). Invalidates the cache of the language list on success.
   */
  confirmAddLang(): void {
    const code = this.newLangCode.trim().toLowerCase();
    const chosen = this.catalogChoices.find(lang => lang.code === code);
    if (!LANGUAGE_CODE.test(code) || !chosen) {
      this.addFormError = this.t('choose_language_error');
      this.cd.markForCheck();
      return;
    }

    // a new language is offered switched off - it is switched on once complete (`canActivate`)
    const fd = new FormData();
    fd.append('languages', JSON.stringify([...this.languages, { ...chosen, active: false }].map(lang => ({ code: lang.code, active: !!lang.active }))));

    // Quietly: a refusal is explained in the window itself (no second, global dialog).
    this.dataHandler.postQuietly<null>(`languages/${this.MODULE}`, fd)  // 204 since finding #6
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: () => {
          this.showAddForm = false;
          this.cd.markForCheck();
          this.loadLanguages(true);
          announceTexts({ kind: 'languages', module: this.MODULE });
          // the dots follow at once (a language switched on / off / added / deleted changes
          // what is orange and what is grey) - not only at the next poll
          this.notifications.refresh();

          if (this.isDirty) {
            // unsaved edits of the open language are never thrown away: it stays open, the new
            // language waits in the list
            this.alertDialogService.open(
              this.i18n.getValue('shared.success'),
              this.t('language_created_kept_message').replace('{code}', code).replace('{lang}', this.currentLang),
              'success'
            );
            return;
          }
          this.currentLang = code;
          this.translations = this.buildEmptyFromCz(this.czTranslations);
          this.isDirty = false;
          this.changedPaths.clear();
          this.buildFlatList();
          this.applyFilter();

          this.alertDialogService.open(
            this.i18n.getValue('shared.success'),
            this.t('language_created_message').replace('{code}', code),
            'success'
          );
        },
        error: (err) => {
          // 422 errors.unknown: the language was deleted from the central languages meanwhile
          this.addFormError = this.t(err?.error?.errors?.unknown ? 'language_unknown_error' : 'language_save_failed_error');
          this.cd.markForCheck();
        }
      });
  }

  askDeleteLang(lang: LangMeta): void {
    this.langToDelete = lang;
    this.cd.markForCheck();
  }

  cancelDelete(): void {
    this.langToDelete = null;
    this.cd.markForCheck();
  }

  /**
   * @description Deletes a language. Invalidates the cache of the language list and of the
   * translations of the deleted language on success.
   */
  confirmDeleteLang(): void {
    if (!this.langToDelete) return;
    const code = this.langToDelete.code;

    this.dataHandler.delete(`languages/${this.MODULE}/${code}`)
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: () => {
          this.langToDelete = null;
          this.resourceCache.invalidate(`${this.TRANSLATIONS_CACHE_PREFIX}${code}`);
          announceTexts({ kind: 'languages', module: this.MODULE });
          // the dots follow at once (a language switched on / off / added / deleted changes
          // what is orange and what is grey) - not only at the next poll
          this.notifications.refresh();

          if (this.currentLang === code) {
            this.currentLang  = 'cz';
            this.translations = {};
            this.isDirty      = false;
            this.changedPaths.clear();
          }

          this.loadLanguages(true);
          this.cd.markForCheck();
        },
        error: (err) => {
          this.langToDelete = null;
          const msg = err?.error?.message ?? this.t('delete_language_failed_error');
          this.alertDialogService.open(this.i18n.getValue('shared.error'), msg, 'danger');
          this.cd.markForCheck();
        }
      });
  }

  /**
   * @description Toggles language activation state by posting the full updated language metadata
   * list to the server. Invalidates the cache of the language list on success - the local
   * mutation of `lang.active` is optimistic, but the cache could return the earlier (invalid)
   * value after the TTL otherwise.
   * @note A language that lacks something is not switched on (`canActivate` - the window says
   *   what is missing); the API refuses it too (422 `errors.incomplete`) - then the message names the
   *   missing parts. Quietly: one message of the editor, no second general one.
   */
  toggleLangActive(lang: LangMeta): void {
    if (!lang.active && !this.canActivate(lang)) return;
    lang.active = !lang.active;
    this.cd.markForCheck();

    const fd = new FormData();
    fd.append('languages', JSON.stringify(this.languages.map(l => ({ code: l.code, active: !!l.active }))));
    fd.append('module', this.MODULE);

    this.dataHandler.postQuietly<null>(`languages/${this.MODULE}`, fd)  // 204 since finding #6
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: () => {
          this.resourceCache.invalidate(this.LANGUAGES_CACHE_KEY);
          announceTexts({ kind: 'languages', module: this.MODULE });
          // the dots follow at once (a language switched on / off / added / deleted changes
          // what is orange and what is grey) - not only at the next poll
          this.notifications.refresh();
        },
        error: (err) => {
          lang.active = !lang.active;
          const incomplete = err?.status === 422 ? err?.error?.errors?.incomplete : null;
          if (incomplete && typeof incomplete === 'object') {
            // what the API found missing - the window shows it at the language too
            this.completeness = { ...this.completeness, ...incomplete };
            this.alertDialogService.open(
              this.i18n.getValue('shared.error'),
              this.t('activate_incomplete_message').replace('{lang}', lang.name).replace('{parts}', this.missingSummary(lang.code)),
              'danger'
            );
          } else {
            this.alertDialogService.open(this.i18n.getValue('shared.error'), this.t('toggle_failed_error'), 'danger');
          }
          this.cd.markForCheck();
        }
      });
  }

  openUploadModal(lang: string): void {
    this.uploadLangCode = lang;
    this.uploadError    = '';
    this.uploadSuccess  = '';
    this.uploadMismatch = null;
    this.showUploadModal = true;
    this.cd.markForCheck();
  }

  closeUploadModal(): void {
    this.showUploadModal = false;
    this.cd.markForCheck();
  }

  onJsonFileSelected(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file  = input.files?.[0];
    if (!file) return;

    const reader = new FileReader();
    reader.onload = () => {
      try {
        const parsed = JSON.parse(reader.result as string);
        this.uploadJsonToServer(parsed);
      } catch {
        this.uploadError    = this.t('invalid_json_error');
        this.uploadSuccess  = '';
        this.uploadMismatch = null;
        this.cd.markForCheck();
      }
    };
    reader.readAsText(file);
  }

  /**
   * @description Uploads the JSON of a language. The API compares its keys with the primary
   * language (Czech) and refuses a file with missing or extra keys (422 with the lists) - then
   * nothing is saved and the keys are shown. Invalidates the cache key of the language on
   * success, so a refresh of the active language never shows the old (pre-upload) data.
   */
  private uploadJsonToServer(data: any): void {
    // Quietly: a refusal is explained in the upload window itself (no second, global dialog).
    this.dataHandler.postQuietly(`save_translations/${this.MODULE}`, {
      lang: this.uploadLangCode,
      data,
      upload: true
    }).pipe(Core.takeUntil(this.destroy$)).subscribe({
      next: () => {
        this.resourceCache.invalidate(`${this.TRANSLATIONS_CACHE_PREFIX}${this.uploadLangCode}`);
        announceTexts({ kind: 'texts', module: this.MODULE, lang: this.uploadLangCode });
        this.notifications.refresh();
        this.uploadSuccess  = this.t('json_uploaded_message').replace('{lang}', this.uploadLangCode);
        this.loadCompleteness();
        this.uploadError    = '';
        this.uploadMismatch = null;

        if (this.uploadLangCode === this.currentLang) {
          // the uploaded texts are loaded; unsaved edits of the language stay unsaved edits on top
          this.editsAfterLoad = this.isDirty ? this.changedTexts.reverse() : null;
          this.translations = {};
          this.refreshTranslations();
        }

        this.cd.markForCheck();
      },
      error: (err) => {
        const body = err?.status === 422 ? err.error : null;
        this.uploadMismatch = body && Array.isArray(body.missing) && Array.isArray(body.unexpected)
          ? { missing: body.missing, unexpected: body.unexpected, missingCount: body.missing_count ?? body.missing.length, unexpectedCount: body.unexpected_count ?? body.unexpected.length }
          : null;
        this.uploadError   = this.uploadMismatch ? this.t('upload_keys_mismatch_error') : this.t('upload_failed_error');
        this.uploadSuccess = '';
        this.cd.markForCheck();
      }
    });
  }

  /**
   * @description "… and N more" below a cut list of keys of a refused upload ('' when complete).
   * @param shown Keys listed.
   * @param total All of them.
   */
  moreKeys(shown: string[], total: number): string {
    return total > shown.length ? this.t('upload_more_keys').replace('{count}', String(total - shown.length)) : '';
  }

  /**
   * @description Downloads the texts of the current language as a complete file: every key of
   * the primary language (Czech) is there - a missing text as "" - so the file can be translated
   * and uploaded back (an upload must have the keys of Czech).
   */
  downloadJson(): void {
    this.saveJsonFile(this.currentLang, this.withMissingKeys(this.buildEmptyFromCz(this.czTranslations), this.translations));
  }

  /**
   * @description Downloads the SAVED JSON of a language (window "Spravovat jazyky", 2026-11) -
   *   any language, not only the open one; fresh from the server, completed with the keys of the
   *   Czech reference (missing texts empty). Unsaved edits of the open language are not in it
   *   (the window says so). A language without a saved file gives the empty structure.
   * @param code Language code.
   */
  downloadSavedJson(code: string): void {
    this.fetchTranslations(code, true)
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: (data) => this.saveJsonFile(code, this.withMissingKeys(this.buildEmptyFromCz(this.czTranslations), data ?? {})),
        // no file yet: the empty keys of Czech; a failed load gives no file (an empty one taken for
        // the stored texts and uploaded back would wipe them)
        error: (err) => err?.status === 404
          ? this.saveJsonFile(code, this.buildEmptyFromCz(this.czTranslations))
          : this.alertDialogService.open(this.i18n.getValue('shared.error'), this.t('translations_load_failed_message').replace('{lang}', code), 'danger'),
      });
  }

  /**
   * @description Saves a JSON object as the file `<code>.json` (a download of the browser).
   * @param code Language code (the file name).
   * @param content The texts.
   */
  private saveJsonFile(code: string, content: unknown): void {
    const blob = new Blob([JSON.stringify(content, null, 2)], { type: 'application/json' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `${code}.json`;
    a.click();
    URL.revokeObjectURL(a.href);
  }

  trackByPath(_: number, item: FlatKey): string  { return item.path; }
  trackByCode(_: number, lang: LangMeta): string { return lang.code; }

  getCurrentLangMeta(): LangMeta | undefined {
    return this.languages.find(l => l.code === this.currentLang);
  }
}
