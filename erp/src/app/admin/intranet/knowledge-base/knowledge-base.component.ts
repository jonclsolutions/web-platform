/**
 * @file knowledge-base.component.ts
 * @path src/app/admin/intranet/knowledge-base/knowledge-base.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shell component of the Knowledge Base - own header (home = back to the
 * administration, admin language switcher), responsive side menu and the routed pages. The menu
 * comes from the API (`GET knowledge-base`) - only the pages the signed-in user may open, in the
 * current admin language; it is reloaded after a language switch. A page with chapters (its
 * headed sections) can be expanded in the menu - the page that is open is expanded by itself and
 * collapses again when another page opens, unless the user expanded it - and a
 * chapter link opens the page right at that chapter (fragment `kb-s-N`, see KbArticleComponent).
 * Search above the menu (`/` focuses it, arrows + Enter open a result, Escape clears): the pages
 * and chapters the user may see with a snippet and the matched words (API knowledge-base/search);
 * `?q=` (the admin search) opens the manual with that search.
 * @dependencies
 * - KnowledgeBaseService: menu of the allowed pages.
 * - RouterModule: Nested routing (`:pageId` -> KbArticleComponent).
 * - AdminLocalizationService: Static i18n of the admin UI (section `knowledge-base`), current
 *   language, language switch (the same languages as the admin header).
 * - PublicDataService: site settings loaded at startup - the logo of the website (top left).
 * - UiThemeService: the colour mode of the account applies here too (own layout of the admin).
 */

import { Component, ChangeDetectorRef, ElementRef, HostListener, OnDestroy, ViewChild, inject } from '@angular/core';
import { NavigationEnd, Router, RouterModule } from '@angular/router';
import { Subject, Subscription, debounceTime, distinctUntilChanged, filter, of, switchMap } from 'rxjs';
import { KbFooterComponent } from './substitutions/kb-footer/kb-footer.component';
import { KnowledgeBaseService } from './knowledge-base.service';
import { UiThemeService } from '../../../core/services/ui-theme.service';
import { KBMenuItem, KBSearchResult } from '../../../shared/interfaces/kb-content';
import { KNOWLEDGE_BASE_URL } from '../../components/page-help/page-help.component';
import { AdminLanguageMeta, AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { PublicDataService } from '../../../shared/services/public-data.service';

/** One group of the side menu with its sorted pages. */
interface NavGroup {
  /** Stable identifier (KBNavGroupKey) - used as the `track` key in the template. */
  key: string;
  /** Translated display name of the group. */
  label: string;
  pages: KBMenuItem[];
  /** Shown number of the first page of the group - the menu is numbered 1, 2, 3 … through all
   *   groups (the `order` of a page only sorts, its gaps such as 10, 80 or 900 are not shown). */
  start: number;
}

/**
 * @description Layout shell of the internal Knowledge Base.
 * @usage Routed at `/admin/intranet/knowledge-base` (admin-routing.module.ts); child routes render
 *   inside its `<router-outlet>`.
 * @note Group headings come from the admin i18n JSON (section `knowledge-base`, keys
 *   `nav_group_{group}`); page labels from the API. Every group used in the API's structure.json
 *   therefore needs a matching key in EVERY admin language file.
 */
@Component({
  selector: 'app-knowledge-base',
  standalone: true,
  imports: [RouterModule, KbFooterComponent],
  templateUrl: './knowledge-base.component.html',
  styleUrls: ['../../shared-styles/theme.css', './knowledge-base.component.css']
})
export class KnowledgeBaseComponent implements OnDestroy {
  isMenuOpen = false;
  isLangMenuOpen = false;

  public readonly i18n = inject(AdminLocalizationService);
  private readonly kb = inject(KnowledgeBaseService);
  private readonly publicData = inject(PublicDataService);
  /** Colour mode of the account - the manual is a part of the administration. */
  private readonly uiTheme = inject(UiThemeService);
  public get strings(): any { return this.i18n.getMergedSection('knowledge-base'); }
  public t(key: string): string { return this.i18n.getValue(`knowledge-base.${key}`); }

  /** Languages of the switcher - the same as in the admin header. */
  readonly languages: AdminLanguageMeta[] = this.i18n.availableLanguages;

  /** Logo of the website (site settings), null = the neutral square. */
  logoUrl: string | null = null;

  /** Menu model (groups + their sorted pages) bound by the template. */
  navGroups: NavGroup[] = [];
  /** Last loaded menu - regrouped when only the texts of the admin UI change. */
  private menu: KBMenuItem[] = [];

  /** Pages whose chapters the user expanded in the menu. */
  private readonly opened = new Set<string>();
  /** Pages whose chapters the user collapsed (also the open page, which is otherwise expanded). */
  private readonly closed = new Set<string>();
  /** Id of the page that is open (null on the start page of the manual). */
  activePageId: string | null = null;
  /** Fragment of the current URL - the chapter that was opened (`kb-s-N`). */
  activeFragment: string | null = null;

  private readonly subscriptions = new Subscription();

  /** Text of the search field. */
  query = '';
  /** Results of the last search. */
  results: KBSearchResult[] = [];
  /** A search runs. */
  searching = false;
  /** Result chosen with the arrows (-1 = none). */
  activeResult = -1;
  /** Queries of the field (debounced). */
  private readonly search$ = new Subject<string>();
  @ViewChild('searchInput') private searchInput?: ElementRef<HTMLInputElement>;

  /**
   * @description Loads the menu for the current language (again after every language switch) and
   *   rebuilds the group headings whenever the admin texts change.
   */
  constructor(private router: Router, private cd: ChangeDetectorRef) {
    this.uiTheme.attach('admin');
    this.subscriptions.add(this.i18n.currentLanguage$
      .pipe(switchMap(lang => this.kb.menu(lang)))
      .subscribe(menu => {
        this.menu = menu;
        this.navGroups = this.buildNavGroups();
        this.cd.markForCheck();
      }));
    this.subscriptions.add(this.publicData.siteSettingsValue$.subscribe(data => {
      const path = data?.settings?.logo_path;
      this.logoUrl = path ? this.publicData.getStorageUrl(path) : null;
      this.cd.markForCheck();
    }));
    this.subscriptions.add(this.i18n.translations$.subscribe(() => {
      this.navGroups = this.buildNavGroups();
      this.cd.markForCheck();
    }));
    this.subscriptions.add(this.search$.pipe(
      debounceTime(250),
      distinctUntilChanged(),
      switchMap(query => (searchable(query) ? this.kb.search(query.trim(), this.i18n.getCurrentLanguage()) : of([] as KBSearchResult[]))),
    ).subscribe(results => {
      this.results = results;
      this.searching = false;
      this.activeResult = results.length ? 0 : -1;
      this.cd.markForCheck();
    }));
    // `?q=` (the admin search: "Zobrazit vše v nápovědě") starts with that search
    const initial = this.router.parseUrl(this.router.url).queryParams['q'];
    if (typeof initial === 'string' && initial.trim()) {
      this.query = initial.slice(0, 100);
      this.searching = searchable(this.query);
      this.isMenuOpen = true;
      this.search$.next(this.query);
    }
    this.syncWithUrl();
    this.subscriptions.add(this.router.events
      .pipe(filter((event): event is NavigationEnd => event instanceof NavigationEnd))
      .subscribe(() => {
        this.syncWithUrl();
        this.cd.markForCheck();
      }));
  }

  /**
   * @description Reads the open page and chapter from the URL; a newly opened page shows its
   *   chapters even if the user collapsed them before.
   */
  private syncWithUrl(): void {
    const tree = this.router.parseUrl(this.router.url);
    const segments = tree.root.children['primary']?.segments.map(s => s.path) ?? [];
    const base = segments.indexOf('knowledge-base');
    this.activePageId = base >= 0 && segments.length > base + 1 ? segments[base + 1] : null;
    this.activeFragment = tree.fragment;
    if (this.activePageId) this.closed.delete(this.activePageId);
  }

  /**
   * @description Whether the chapters of a page are shown in the menu.
   * @param pageId Page id.
   */
  isExpanded(pageId: string): boolean {
    return !this.closed.has(pageId) && (this.opened.has(pageId) || pageId === this.activePageId);
  }

  /**
   * @description Shows or hides the chapters of a page in the menu.
   * @param pageId Page id.
   */
  toggleChapters(pageId: string): void {
    if (this.isExpanded(pageId)) {
      this.opened.delete(pageId);
      this.closed.add(pageId);
    } else {
      this.closed.delete(pageId);
      this.opened.add(pageId);
    }
  }

  /**
   * @description A chapter link was clicked: closes the mobile menu; on the page that is already
   *   open it scrolls to the chapter at once (the router does not navigate to the same address
   *   again and does not reload the page). Another page jumps to the chapter after it loads.
   * @param pageId Page of the chapter.
   * @param anchor Index of the chapter section.
   */
  openChapter(pageId: string, anchor: number): void {
    this.closeMenu();
    if (pageId !== this.activePageId) return;
    document.getElementById(`kb-s-${anchor}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  // ── Search ───────────────────────────────────────────────────────

  /** The results replace the menu (a word of at least 2 characters typed). */
  get showResults(): boolean {
    return searchable(this.query);
  }

  /**
   * @description Text typed into the search field.
   * @param event Input event.
   */
  onSearchInput(event: Event): void {
    this.query = (event.target as HTMLInputElement).value;
    this.searching = searchable(this.query);
    if (!this.searching) {
      this.results = [];
      this.activeResult = -1;
    }
    this.search$.next(this.query);
  }

  /**
   * @description Keys of the search field: arrows choose a result, Enter opens it, Escape clears.
   * @param event Keyboard event.
   */
  onSearchKey(event: KeyboardEvent): void {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      if (!this.results.length) return;
      event.preventDefault();
      const step = event.key === 'ArrowDown' ? 1 : -1;
      this.activeResult = (this.activeResult + step + this.results.length) % this.results.length;
      document.getElementById(`kb-result-${this.activeResult}`)?.scrollIntoView({ block: 'nearest' });
    } else if (event.key === 'Enter' && this.activeResult >= 0 && this.results[this.activeResult]) {
      event.preventDefault();
      const result = this.results[this.activeResult];
      void this.router.navigate([this.resultUrl(result)], { fragment: this.resultFragment(result) });
      this.openResult(result);
    } else if (event.key === 'Escape') {
      this.clearSearch();
    }
  }

  /**
   * @description `/` anywhere outside a field focuses the search (on a phone it opens the menu first).
   * @param event Keyboard event of the document.
   */
  @HostListener('document:keydown', ['$event'])
  onDocumentKey(event: KeyboardEvent): void {
    if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey) return;
    const target = event.target as HTMLElement | null;
    if (target && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))) return;
    event.preventDefault();
    this.isMenuOpen = true;
    setTimeout(() => this.searchInput?.nativeElement.focus());
  }

  /** @description Clears the search (the menu is shown again). */
  clearSearch(): void {
    this.query = '';
    this.results = [];
    this.searching = false;
    this.activeResult = -1;
    this.search$.next('');
    if (this.searchInput) this.searchInput.nativeElement.value = '';
  }

  /**
   * @description A result was opened: the search is cleared, the mobile menu closed; a result on
   *   the page that is open scrolls at once (the router does not navigate to the same address).
   * @param result Result.
   */
  openResult(result: KBSearchResult): void {
    this.clearSearch();
    this.closeMenu();
    if (result.page === this.activePageId) {
      const id = this.resultFragment(result);
      setTimeout(() => (id ? document.getElementById(id) : null)?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
    }
  }

  /** @param result Result. @returns Address of its page. */
  resultUrl(result: KBSearchResult): string {
    return `${KNOWLEDGE_BASE_URL}/${result.page}`;
  }

  /** @param result Result. @returns Fragment of its chapter (none = the top of the page). */
  resultFragment(result: KBSearchResult): string | undefined {
    return result.anchor === null ? undefined : `kb-s-${result.anchor}`;
  }

  /**
   * @description The snippet split into plain and matched parts (the matches are marked).
   * @param result Result.
   */
  snippetParts(result: KBSearchResult): { text: string; hit: boolean }[] {
    const chars = Array.from(result.snippet);
    const parts: { text: string; hit: boolean }[] = [];
    let at = 0;
    for (const [start, length] of result.highlights ?? []) {
      if (start < at || start >= chars.length) continue;
      if (start > at) parts.push({ text: chars.slice(at, start).join(''), hit: false });
      parts.push({ text: chars.slice(start, start + length).join(''), hit: true });
      at = start + length;
    }
    if (at < chars.length) parts.push({ text: chars.slice(at).join(''), hit: false });
    return parts;
  }

  ngOnDestroy(): void {
    this.uiTheme.detach('admin');
    this.subscriptions.unsubscribe();
  }

  get currentLanguageCode(): string {
    return this.i18n.getCurrentLanguage();
  }

  get currentLanguageMeta(): AdminLanguageMeta | undefined {
    return this.languages.find(l => l.code === this.currentLanguageCode);
  }

  toggleLangMenu(): void {
    this.isLangMenuOpen = !this.isLangMenuOpen;
  }

  closeLangMenu(): void {
    this.isLangMenuOpen = false;
  }

  /**
   * @description Switches the admin language (the whole administration, as in its header).
   * @param code Language code.
   */
  selectLanguage(code: string): void {
    this.i18n.setLanguage(code);
    this.isLangMenuOpen = false;
  }

  /**
   * @description Groups the menu by `group`, sorts inside a group by `order` and the groups by
   *   the lowest `order` they contain. The group name is translated (key `nav_group_{group}`).
   *   The pages are numbered in the order shown, continuously through the groups (`start`).
   */
  private buildNavGroups(): NavGroup[] {
    const groups = new Map<string, KBMenuItem[]>();
    for (const page of this.menu) {
      if (!groups.has(page.group)) groups.set(page.group, []);
      groups.get(page.group)!.push(page);
    }

    return Array.from(groups.entries())
      .map(([key, pages]) => ({
        key,
        label: this.t(`nav_group_${key}`),
        pages: pages.slice().sort((a, b) => a.order - b.order),
        start: 1,
      }))
      .sort((a, b) => Math.min(...a.pages.map(p => p.order)) - Math.min(...b.pages.map(p => p.order)))
      .map((group, index, all) => ({
        ...group,
        start: 1 + all.slice(0, index).reduce((count, g) => count + g.pages.length, 0),
      }));
  }

  toggleMenu(): void {
    this.isMenuOpen = !this.isMenuOpen;
  }

  closeMenu(): void {
    this.isMenuOpen = false;
  }

  isRootPath(): boolean {
    return this.router.url === '/admin/intranet/knowledge-base';
  }
}

/**
 * @description Whether a query is searched: a word of at least 2 characters.
 * @param query Text of the field.
 */
function searchable(query: string): boolean {
  return query.trim().split(/\s+/).some(word => Array.from(word).length >= 2);
}
