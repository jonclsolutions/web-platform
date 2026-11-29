/**
 * @file admin-search.component.ts
 * @path src/app/admin/components/admin-search/admin-search.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Search of the administration in the top bar: a button (desktop: field-like with
 *   the shortcut, phone: a magnifier) opens a window that finds
 *   - Stránky: the admin pages the user may open by their label and keywords (Czech and English,
 *     any form - admin-search-index.ts), each with its module;
 *   - Nápověda: chapters of the manual the user may read (API knowledge-base/search, at most 5),
 *     each with "Otevřít stránku" when the manual page describes an admin page the user may open,
 *     and "Zobrazit vše v nápovědě" (the manual with the query).
 *   Ctrl+K / ⌘K anywhere and `/` outside a field open it; arrows choose, Enter opens, Escape
 *   closes and gives the focus back. Records (orders, customers …) are not searched - the
 *   filters of their tables are meant for that.
 * @dependencies AdminModulesService (modules and pages the user may open), AdminLocalizationService
 *   (labels, texts `admin-search`), KnowledgeBaseService (search of the manual), KbLinkResolver
 *   (admin page of a manual page), Router, AdminIconComponent.
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, ElementRef, HostListener, OnDestroy, ViewChild, inject } from '@angular/core';
import { NavigationStart, Router, RouterLink } from '@angular/router';
import { Subject, Subscription, debounceTime, distinctUntilChanged, filter, of, switchMap } from 'rxjs';
import { AdminModulesService } from '../../admin-modules.service';
import { AdminModule, CORE_MODULE } from '../../admin-navigation.config';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { KnowledgeBaseService } from '../../intranet/knowledge-base/knowledge-base.service';
import { KbLinkResolver } from '../../intranet/knowledge-base/kb-links/kb-link-resolver.service';
import { KNOWLEDGE_BASE_URL } from '../page-help/page-help.component';
import { KBSearchResult } from '../../../shared/interfaces/kb-content';
import { appById } from '../../../apps/apps.registry';
import { AdminIconComponent } from '../admin-icon/admin-icon.component';
import { FoundPage, SearchPage, buildSearchPages, searchPages } from './admin-search-index';
import { queryStems } from './search-text';

/** Most pages shown. */
const MAX_PAGES = 8;
/** Most chapters of the manual shown. */
const MAX_HELP = 5;

/** One row of the results (keyboard order: pages, then the manual). */
type SearchItem = { kind: 'page'; page: FoundPage } | { kind: 'help'; help: KBSearchResult };

@Component({
  selector: 'app-admin-search',
  standalone: true,
  imports: [RouterLink, AdminIconComponent],
  templateUrl: './admin-search.component.html',
  styleUrl: './admin-search.component.css',
  changeDetection: ChangeDetectionStrategy.OnPush,
  // the admin page of a manual page ("Otevřít stránku")
  providers: [KbLinkResolver],
})
export class AdminSearchComponent implements OnDestroy {
  private readonly modules = inject(AdminModulesService);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly kb = inject(KnowledgeBaseService);
  private readonly links = inject(KbLinkResolver);
  private readonly router = inject(Router);
  private readonly cd = inject(ChangeDetectorRef);

  /** The window is open. */
  isOpen = false;
  /** Text of the field. */
  query = '';
  /** Found pages. */
  pages: FoundPage[] = [];
  /** Found chapters of the manual. */
  help: KBSearchResult[] = [];
  /** The manual is being searched. */
  searchingHelp = false;
  /** Row chosen with the arrows. */
  active = 0;

  /** Pages the user may open (built when the window opens). */
  private index: SearchPage[] = [];
  private readonly help$ = new Subject<string>();
  private readonly subscriptions = new Subscription();
  /** Element focused before the window opened (gets the focus back). */
  private returnFocus: HTMLElement | null = null;

  @ViewChild('searchInput') private searchInput?: ElementRef<HTMLInputElement>;

  constructor() {
    this.subscriptions.add(this.help$.pipe(
      debounceTime(250),
      distinctUntilChanged(),
      switchMap(query => (queryStems(query).length ? this.kb.search(query.trim(), this.i18n.getCurrentLanguage()) : of([] as KBSearchResult[]))),
    ).subscribe(results => {
      this.help = results.slice(0, MAX_HELP);
      this.searchingHelp = false;
      this.active = Math.min(this.active, Math.max(0, this.items.length - 1));
      this.cd.markForCheck();
    }));
    // OnPush: the texts load after the first render (and change with the language) - redraw then;
    // an open window also rebuilds its pages, their names are in the language
    this.subscriptions.add(this.i18n.translations$.subscribe(() => {
      if (this.isOpen) {
        this.buildIndex();
        this.pages = searchPages(this.query, this.index).slice(0, MAX_PAGES);
      }
      this.cd.markForCheck();
    }));
    // a navigation (a result, the back button) closes the window
    this.subscriptions.add(this.router.events.pipe(filter(event => event instanceof NavigationStart)).subscribe(() => {
      if (this.isOpen) this.close(false);
    }));
  }

  /**
   * @description Text of the search.
   * @param key Key of the section `admin-search`.
   */
  t(key: string): string {
    return this.i18n.getValue(`admin-search.${key}`);
  }

  /** Shortcut shown on the button (⌘K on a Mac). */
  get shortcut(): string {
    return /Mac|iPhone|iPad/.test(globalThis.navigator?.platform ?? '') ? '⌘K' : 'Ctrl K';
  }

  /** The query has a word to search. */
  get hasQuery(): boolean {
    return queryStems(this.query).length > 0;
  }

  /** Rows in keyboard order. */
  get items(): SearchItem[] {
    return [...this.pages.map(page => ({ kind: 'page' as const, page })), ...this.help.map(help => ({ kind: 'help' as const, help }))];
  }

  // ── Opening ──────────────────────────────────────────────────────

  /**
   * @description Ctrl+K / ⌘K anywhere toggles the window; `/` outside a field opens it.
   * @param event Keyboard event of the document.
   */
  @HostListener('document:keydown', ['$event'])
  onDocumentKey(event: KeyboardEvent): void {
    if ((event.ctrlKey || event.metaKey) && !event.altKey && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      this.isOpen ? this.close() : this.open();
      return;
    }
    if (event.key !== '/' || this.isOpen || event.ctrlKey || event.metaKey || event.altKey) return;
    const target = event.target as HTMLElement | null;
    if (target && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))) return;
    event.preventDefault();
    this.open();
  }

  /** @description Opens the window (the pages the user may open are collected now). */
  open(): void {
    this.returnFocus = document.activeElement as HTMLElement | null;
    this.buildIndex();
    this.pages = searchPages(this.query, this.index).slice(0, MAX_PAGES);
    this.isOpen = true;
    this.cd.markForCheck();
    setTimeout(() => this.searchInput?.nativeElement.focus());
  }

  /** @description Collects the pages the user may open now (permissions, apps, language). */
  private buildIndex(): void {
    this.index = buildSearchPages(
      [CORE_MODULE, ...this.modules.availableApps().map(app => app.id)],
      (module, path) => this.modules.pageUrl(module, path),
      key => this.label(key),
      module => this.moduleName(module),
    );
  }

  /**
   * @description Closes the window; the query stays for the next opening.
   * @param restoreFocus Give the focus back to where it was (not after a navigation).
   */
  close(restoreFocus = true): void {
    this.isOpen = false;
    this.cd.markForCheck();
    if (restoreFocus) setTimeout(() => this.returnFocus?.focus?.());
  }

  // ── Searching ────────────────────────────────────────────────────

  /**
   * @description Text typed: the pages at once, the manual after a pause.
   * @param event Input event.
   */
  onInput(event: Event): void {
    this.query = (event.target as HTMLInputElement).value;
    this.pages = searchPages(this.query, this.index).slice(0, MAX_PAGES);
    this.searchingHelp = this.hasQuery;
    if (!this.hasQuery) this.help = [];
    this.active = 0;
    this.help$.next(this.query);
    this.cd.markForCheck();
  }

  /**
   * @description Keys of the field: arrows choose, Enter opens, Escape closes (Tab stays inside).
   * @param event Keyboard event.
   */
  onKey(event: KeyboardEvent): void {
    const count = this.items.length;
    if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && count) {
      event.preventDefault();
      this.active = (this.active + (event.key === 'ArrowDown' ? 1 : -1) + count) % count;
      document.getElementById(`admin-search-item-${this.active}`)?.scrollIntoView({ block: 'nearest' });
    } else if (event.key === 'Enter' && count) {
      event.preventDefault();
      this.openItem(this.items[this.active]);
    } else if (event.key === 'Escape') {
      event.preventDefault();
      this.close();
    }
  }

  /**
   * @description Opens a row: a page, or the chapter of the manual.
   * @param item Row.
   */
  openItem(item: SearchItem | undefined): void {
    if (!item) return;
    if (item.kind === 'page') void this.router.navigateByUrl(item.page.url);
    else void this.router.navigate([this.helpUrl(item.help)], { fragment: this.helpFragment(item.help) });
    this.close(false);
  }

  /** @description The manual with the query in its search. */
  showAllHelp(): void {
    void this.router.navigate([KNOWLEDGE_BASE_URL], { queryParams: { q: this.query.trim() } });
    this.close(false);
  }

  // ── Rows ─────────────────────────────────────────────────────────

  /** @param help Chapter. @returns Address of its manual page. */
  helpUrl(help: KBSearchResult): string {
    return `${KNOWLEDGE_BASE_URL}/${help.page}`;
  }

  /** @param help Chapter. @returns Its fragment (none = the top of the page). */
  helpFragment(help: KBSearchResult): string | undefined {
    return help.anchor === null ? undefined : `kb-s-${help.anchor}`;
  }

  /**
   * @description The admin page a chapter of the manual is about, when the user may open it.
   * @param help Chapter.
   */
  helpPage(help: KBSearchResult): string | null {
    return this.links.adminPageOf(help.page);
  }

  /**
   * @description Index of a row in the keyboard order.
   * @param kind Group.
   * @param index Index in the group.
   */
  itemIndex(kind: 'page' | 'help', index: number): number {
    return kind === 'page' ? index : this.pages.length + index;
  }

  /** @param key Key of `admin-layout`. @returns Its label. */
  private label(key: string): string {
    return this.i18n.getMergedSection('admin-layout')?.[key] ?? this.i18n.getValue(`admin-layout.${key}`);
  }

  /** @param module Module. @returns Its name (Core or the application). */
  private moduleName(module: AdminModule): string {
    const app = appById(module);
    return app ? this.label(app.nameKey) : this.label('module_core');
  }

  ngOnDestroy(): void {
    this.subscriptions.unsubscribe();
  }
}
