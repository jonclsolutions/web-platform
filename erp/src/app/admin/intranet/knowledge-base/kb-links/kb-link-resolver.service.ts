/**
 * @file kb-link-resolver.service.ts
 * @path src/app/admin/intranet/knowledge-base/kb-links/kb-link-resolver.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Where a link of the manual leads for the signed-in user (provided per opened page
 *   by KbArticleComponent): a chapter of the page (only a section the user sees), another page of
 *   the manual (only a page of the user's menu), a page of the administration (only one the user
 *   may open - AdminModulesService), or outside. A target the user may not open is null - the
 *   text stays plain. Also the admin page a manual page describes (ADMIN_HELP_PAGES).
 * @dependencies AdminModulesService (permissions of the admin pages), ADMIN_HELP_PAGES,
 *   KNOWLEDGE_BASE_URL.
 */

import { Injectable, inject } from '@angular/core';
import { AdminModulesService } from '../../../admin-modules.service';
import { pagesOf } from '../../../admin-navigation.config';
import { KNOWLEDGE_BASE_URL } from '../../../components/page-help/page-help.component';
import { ADMIN_HELP_PAGES, AdminHelpPage } from './admin-help-pages';

/** A resolved link. */
export type KbLinkTarget =
  | { kind: 'router'; url: string; fragment?: string; queryParams?: Record<string, string> }
  | { kind: 'external'; href: string; newTab: boolean };

/** Fragment of a chapter by its key (KbArticleComponent maps it to the section). */
export function chapterFragment(key: string): string {
  return `kb-k-${key}`;
}

@Injectable()
export class KbLinkResolver {
  private readonly modules = inject(AdminModulesService);
  private readonly helpPages = inject(ADMIN_HELP_PAGES);

  /** Id of the open page. */
  private pageId = '';
  /** Keys of the sections the user sees => their index (kb-s-N). */
  private keys = new Map<string, number>();
  /** Pages of the user's menu. */
  private allowedPages = new Set<string>();

  /**
   * @description The open page and the sections the user sees on it.
   * @param pageId Page id.
   * @param sections Its visible sections (with their optional key).
   */
  setPage(pageId: string, sections: readonly { key?: string }[]): void {
    this.pageId = pageId;
    this.keys = new Map(sections.flatMap((section, index) => (section.key ? [[section.key, index] as [string, number]] : [])));
  }

  /**
   * @description The pages of the user's menu.
   * @param ids Page ids.
   */
  setAllowedPages(ids: readonly string[]): void {
    this.allowedPages = new Set(ids);
  }

  /**
   * @param key Section key.
   * @returns Index of the visible section with the key, or null.
   */
  sectionIndexOf(key: string): number | null {
    return this.keys.get(key) ?? null;
  }

  /**
   * @description Where a target leads for the user.
   * @param target Target as written (`#key`, `kb:page#key`, `/admin/…`, `https://…` …).
   * @returns The link, or null (unknown / not allowed - shown as text).
   */
  resolve(target: string): KbLinkTarget | null {
    if (target.startsWith('#')) {
      const index = this.sectionIndexOf(target.slice(1));
      return index === null ? null : { kind: 'router', url: `${KNOWLEDGE_BASE_URL}/${this.pageId}`, fragment: `kb-s-${index}` };
    }
    if (target.startsWith('kb:')) {
      const [page, key] = target.slice(3).split('#', 2);
      if (!/^[a-z0-9-]+$/.test(page) || !this.allowedPages.has(page)) return null;
      if (page === this.pageId && key) return this.resolve(`#${key}`);
      return { kind: 'router', url: `${KNOWLEDGE_BASE_URL}/${page}`, ...(key ? { fragment: chapterFragment(key) } : {}) };
    }
    if (target.startsWith('/admin/')) {
      return this.adminLink(target);
    }
    if (/^https:\/\//.test(target)) return { kind: 'external', href: target, newTab: true };
    if (/^(mailto|tel):/.test(target)) return { kind: 'external', href: target, newTab: false };
    return null;
  }

  /**
   * @description The admin page a manual page describes, when the user may open it.
   * @param pageId Manual page id.
   * @returns The address, or null.
   */
  adminPageOf(pageId: string): string | null {
    const page = this.helpPages.find(entry => entry.help === pageId);
    return page && this.mayOpen(page.module, page.path) ? page.url : null;
  }

  /**
   * @description A link into the administration when the user may open its page.
   * @param target `/admin/<module>/<page>[/…][?query]`.
   */
  private adminLink(target: string): KbLinkTarget | null {
    const [path, query = ''] = target.split('?', 2);
    const segments = path.split('/').filter(Boolean);
    if (segments.length < 3 || segments.some(segment => !/^[a-z0-9_-]+$/.test(segment))) return null;
    if (!this.mayOpen(segments[1], segments[2])) return null;
    const queryParams = Object.fromEntries(new URLSearchParams(query).entries());
    return { kind: 'router', url: path, ...(query ? { queryParams } : {}) };
  }

  /**
   * @description Whether the user may open a page of a module: a page of its sidebar by its
   *   permission (and the tab of the module); another page (e.g. the own account) by the
   *   permission of its route.
   * @param module 'core' or an application id.
   * @param path First segment below `/admin/<module>/`.
   */
  private mayOpen(module: string, path: string): boolean {
    if (this.modules.pageUrl(module, path)) return true;
    if (pagesOf(module).some(item => item.path === path)) return false;
    const route = this.helpPages.find((entry: AdminHelpPage) => entry.module === module && entry.path === path);
    if (!route) return false;
    return this.modules.isSysadmin() || route.permission === null || this.modules.hasAnyPermission([route.permission]);
  }
}
