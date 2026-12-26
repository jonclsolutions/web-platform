/**
 * @file admin-help-pages.ts
 * @path src/app/admin/intranet/knowledge-base/kb-links/admin-help-pages.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The admin pages of the help topics (`data.help` of the admin routes): which page
 *   of the administration a page of the manual describes - the manual offers "Otevřít stránku v
 *   administraci". Collected from the admin routes by loadAdmin() (ADMIN_HELP_PAGES), so
 *   the manual never imports the routes itself (no import cycle).
 * @dependencies Angular Router (Routes), core-pages.ts (a switched-off core page is left out).
 */

import { InjectionToken } from '@angular/core';
import type { Routes } from '@angular/router';
import { CORE_PAGE_KEY, hasCorePage } from '../../../../core/config/core-pages';

/** One admin page with its help topic. */
export interface AdminHelpPage {
  /** Help topic = id of the manual page. */
  help: string;
  /** Module of the page ('core' or an application id). */
  module: string;
  /** Path below `/admin/<module>/` (first segment). */
  path: string;
  /** Address of the page. */
  url: string;
  /** Permission of its route (`data.permission`, `a|b`), null = every signed-in user. */
  permission: string | null;
}

/** The admin pages of the help topics (provided by loadAdmin(); empty elsewhere). */
export const ADMIN_HELP_PAGES = new InjectionToken<readonly AdminHelpPage[]>('ADMIN_HELP_PAGES', {
  factory: () => [],
});

/**
 * @description Collects the admin pages with a help topic: the children of the module routes
 *   (`core`, every application) below the layout route of the admin.
 * @param routes adminRoutes() of admin-routing.module.ts.
 * @returns Pages in route order; a path with a parameter (`:id`), without a help topic or of a
 *   switched-off core page is left out.
 */
export function helpPagesOf(routes: Routes): AdminHelpPage[] {
  const pages: AdminHelpPage[] = [];
  const layout = routes.find(route => route.path === '' && Array.isArray(route.children));
  for (const moduleRoute of layout?.children ?? []) {
    const module = moduleRoute.path;
    if (!module || !Array.isArray(moduleRoute.children)) continue;
    for (const page of moduleRoute.children) {
      const help = page.data?.['help'];
      const path = page.path ?? '';
      if (!hasCorePage(String(page.data?.[CORE_PAGE_KEY] ?? ''))) continue;
      if (typeof help !== 'string' || !/^[a-z0-9-]+$/.test(path)) continue;
      if (!pages.some(entry => entry.help === help)) {
        const permission = page.data?.['permission'];
        pages.push({ help, module, path, url: `/admin/${module}/${path}`, permission: typeof permission === 'string' ? permission : null });
      }
    }
  }
  return pages;
}
