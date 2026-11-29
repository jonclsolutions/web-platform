/**
 * @file kb-article.component.ts
 * @path src/app/admin/intranet/knowledge-base/kb-article/kb-article.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Generic renderer of ONE Knowledge Base page - takes `id` from the route parameter,
 * loads the page in the current admin language from the API (only the sections the user may see)
 * and renders it by `page.sections` / `block.type`. The ONLY component for ALL static manual
 * pages - a new page needs no new component, only a new entry in the JSON files of the API.
 * @note Texts may hold links (`[text](target)`, KbTextComponent): chapters, other pages of the
 *   manual, pages of the administration - KbLinkResolver (provided here) knows the open page and
 *   the user's pages. A fragment `kb-k-<key>` opens the chapter with that key.
 * @dependencies
 * - ActivatedRoute: Reads the `:pageId` route parameter and the fragment (chapter `kb-s-N` / `kb-k-key`).
 * - ElementRef: the scroll container of the manual (`.kb-main-content` of the shell) - a newly
 *   opened page starts at its top, or at the chapter of the fragment.
 * - KnowledgeBaseService: the page from the API (null = missing / not allowed) and the menu.
 * - KbLinkResolver: the links of the texts and the admin page of the topic.
 * - AdminLocalizationService: current language, breadcrumb texts.
 */

import { Component, OnDestroy, ChangeDetectionStrategy, ChangeDetectorRef, ElementRef, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { RouterModule, ActivatedRoute } from '@angular/router';
import { Subscription, combineLatest, distinctUntilChanged, map, of, skip, switchMap, tap } from 'rxjs';
import { KBPage } from '../../../../shared/interfaces/kb-content';
import { KnowledgeBaseService } from '../knowledge-base.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { KbLinkResolver } from '../kb-links/kb-link-resolver.service';
import { KbTextComponent } from '../kb-links/kb-text.component';

@Component({
  selector: 'app-kb-article',
  standalone: true,
  imports: [CommonModule, RouterModule, KbTextComponent],
  templateUrl: './kb-article.component.html',
  styleUrl: './kb-article.component.css',
  changeDetection: ChangeDetectionStrategy.OnPush,
  // where the links of the texts of the open page lead (its chapters, the user's pages)
  providers: [KbLinkResolver],
})
export class KbArticleComponent implements OnDestroy {
  page: KBPage | null = null;
  /** The page is being loaded (no "not found" flash before the answer). */
  loading = true;

  public readonly i18n = inject(AdminLocalizationService);
  private readonly kb = inject(KnowledgeBaseService);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly links = inject(KbLinkResolver);
  /** The admin page of the topic when the user may open it (button "Otevřít stránku v administraci"). */
  adminPageUrl: string | null = null;
  /** Pending scroll after a render (cleared on destroy). */
  private scrollTimer: ReturnType<typeof setTimeout> | null = null;

  private readonly subscriptions = new Subscription();

  /**
   * @description Loads the page of the route parameter in the current language - again after a
   *   navigation to another page or a language switch.
   */
  constructor(private route: ActivatedRoute, private cd: ChangeDetectorRef) {
    this.subscriptions.add(combineLatest([
      this.route.paramMap.pipe(map(params => params.get('pageId') ?? '')),
      this.i18n.currentLanguage$,
    ]).pipe(
      tap(() => { this.loading = true; this.cd.markForCheck(); }),
      // the page and the menu (the pages a link of the texts may lead to)
      switchMap(([id, lang]) => combineLatest([this.kb.page(id, lang), this.kb.menu(lang)])),
    ).subscribe(([page, menu]) => {
      this.links.setAllowedPages(menu.map(item => item.id));
      if (page) this.links.setPage(page.id, page.sections);
      this.adminPageUrl = page ? this.links.adminPageOf(page.id) : null;
      this.page = page;
      this.loading = false;
      this.cd.markForCheck();
      this.scheduleScroll();
    }));
    // a link to a chapter of the open page changes only the fragment - jump to it
    this.subscriptions.add((this.route.fragment ?? of(null)).pipe(distinctUntilChanged(), skip(1)).subscribe(() => {
      if (this.page && !this.loading) this.scheduleScroll();
    }));
    // Breadcrumb / "not found" texts follow the admin texts.
    this.subscriptions.add(this.i18n.translations$.subscribe(() => this.cd.markForCheck()));
  }

  /**
   * @description Breadcrumb from the translated root, the group name and the menu label of the page.
   */
  get breadcrumb(): string {
    if (!this.page) return '';
    const root = this.i18n.getValue('knowledge-base.breadcrumb_root');
    const group = this.i18n.getValue(`knowledge-base.nav_group_${this.page.group}`);
    return `${root} / ${group} / ${this.page.navLabel}`;
  }

  /**
   * @description After the loaded page is rendered: jumps to the chapter of the URL fragment
   *   (`kb-s-N`), otherwise scrolls the manual to the top - the component is reused between pages,
   *   so without it a new page would open at the scroll position of the previous one.
   */
  private scheduleScroll(): void {
    if (this.scrollTimer) clearTimeout(this.scrollTimer);
    this.scrollTimer = setTimeout(() => {
      this.scrollTimer = null;
      const target = this.fragmentTarget(this.route.snapshot?.fragment ?? null);
      if (target && this.host.nativeElement.contains(target)) {
        target.scrollIntoView({ block: 'start' });
        return;
      }
      const container = this.host.nativeElement.closest('.kb-main-content');
      container?.scrollTo({ top: 0, behavior: 'instant' });
    });
  }

  /**
   * @description Element of a fragment: `kb-s-N` (a chapter by its index - the menu) or `kb-k-key`
   *   (a chapter by its key - links of the texts, the help button of an admin tab); a chapter the
   *   user does not see is null (the page opens at its top).
   * @param fragment Fragment of the URL.
   */
  private fragmentTarget(fragment: string | null): HTMLElement | null {
    if (!fragment) return null;
    const byKey = /^kb-k-([a-z0-9_-]+)$/.exec(fragment);
    if (byKey) {
      const index = this.links.sectionIndexOf(byKey[1]);
      return index === null ? null : document.getElementById(`kb-s-${index}`);
    }
    return /^kb-s-\d+$/.test(fragment) ? document.getElementById(fragment) : null;
  }

  /** Text of the button of the admin page. */
  get openAdminText(): string {
    return this.i18n.getValue('knowledge-base.open_admin_page');
  }

  get notFoundText(): string {
    return this.i18n.getValue('knowledge-base.page_not_found');
  }

  ngOnDestroy(): void {
    this.subscriptions.unsubscribe();
    if (this.scrollTimer) clearTimeout(this.scrollTimer);
  }
}
