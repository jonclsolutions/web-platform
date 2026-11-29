/**
 * @file admin-search-index.ts
 * @path src/app/admin/components/admin-search/admin-search-index.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The pages of the admin search (top bar): every page of the sidebars of the core
 *   and the applications plus the own account, only the ones the user may open, with their label,
 *   module, group and keywords (AdminNavItem.keywords - Czech and English); searchPages() ranks
 *   them for a query (search-text.ts: no diacritics, no endings, from the start of a word).
 * @dependencies admin-navigation.config (CORE_NAV, app navs, ACCOUNT_PAGES), search-text.ts
 */

import { ACCOUNT_PAGES, AdminModule, AdminNavItem, CORE_MODULE, navOf } from '../../admin-navigation.config';
import { hasWordStart, normalizeSearch, queryStems, stemWord } from './search-text';

/** One page the search can find. */
export interface SearchPage {
  module: AdminModule;
  path: string;
  /** Address of the page. */
  url: string;
  /** Label of the page (current language). */
  title: string;
  /** Name of the module ('Core', 'Web' …). */
  moduleName: string;
  /** Heading of its group in the sidebar. */
  groupName: string;
  icon: AdminNavItem['icon'];
  /** Keywords of the page. */
  keywords: readonly string[];
  /** Position in the sidebars (ties keep the order of the menu). */
  order: number;
}

/** A found page with its score. */
export interface FoundPage extends SearchPage {
  score: number;
}

/**
 * @description The pages of the given modules the user may open.
 * @param modules Modules the user may open (core and applications).
 * @param canOpen Whether the user may open a page (module, path) → its address or null.
 * @param label Label of a key of the section `admin-layout`.
 * @param moduleName Name of a module.
 */
export function buildSearchPages(
  modules: readonly AdminModule[],
  canOpen: (module: AdminModule, path: string) => string | null,
  label: (key: string) => string,
  moduleName: (module: AdminModule) => string,
): SearchPage[] {
  const pages: SearchPage[] = [];
  for (const module of modules) {
    for (const group of navOf(module)) {
      for (const item of group.items) {
        const url = canOpen(module, item.path);
        if (!url) continue;
        pages.push({ module, path: item.path, url, title: label(item.labelKey), moduleName: moduleName(module),
          groupName: label(group.labelKey), icon: item.icon, keywords: item.keywords ?? [], order: pages.length });
      }
    }
  }
  // the own account - every signed-in user
  for (const item of ACCOUNT_PAGES) {
    pages.push({ module: CORE_MODULE, path: item.path, url: `/admin/${CORE_MODULE}/${item.path}`, title: label(item.labelKey),
      moduleName: moduleName(CORE_MODULE), groupName: '', icon: item.icon, keywords: item.keywords ?? [], order: pages.length });
  }
  return pages;
}

/**
 * @description Pages matching a query: every word must match a word of the label, the keywords,
 *   the module or the group (from its start, in any form - matchesAny()). A word in the label counts most, then in the keywords, then the
 *   module / group; the label equal to the query wins.
 * @param query What the user typed.
 * @param pages Pages (buildSearchPages()).
 * @returns Found pages, best first (ties in the order of the menu).
 */
export function searchPages(query: string, pages: readonly SearchPage[]): FoundPage[] {
  const stems = queryStems(query);
  if (!stems.length) return [];
  const whole = normalizeSearch(query.trim());
  const found: FoundPage[] = [];
  for (const page of pages) {
    const title = normalizeSearch(page.title);
    const keywords = wordsOf(page.keywords.join(' '));
    const titleWords = wordsOf(page.title);
    const context = wordsOf(`${page.moduleName} ${page.groupName}`);
    let score = 0;
    let all = true;
    for (const stem of stems) {
      if (hasWordStart(title, stem) || matchesAny(titleWords, stem)) score += 30;
      else if (matchesAny(keywords, stem)) score += 20;
      else if (matchesAny(context, stem)) score += 5;
      else { all = false; break; }
    }
    if (!all) continue;
    if (title === whole) score += 100;
    found.push({ ...page, score });
  }
  return found.sort((a, b) => b.score - a.score || a.order - b.order);
}

/** A word of a page: as written (normalized) and its stem. */
interface PageWord {
  word: string;
  stem: string;
}

/**
 * @description The words of a text with their stems.
 * @param text Label / keywords / module and group.
 */
function wordsOf(text: string): PageWord[] {
  return normalizeSearch(text).split(/[^\p{L}\p{N}]+/u).filter(Boolean).map(word => ({ word, stem: stemWord(word) }));
}

/**
 * @description Whether a stem of the query matches a word of the page: the word (or its stem)
 *   begins with it, or it begins with the stem of the word (4+ characters) - so the forms meet
 *   from both sides ("zakaznik" ↔ "zákazníci", "objednavek" ↔ "objednávky").
 * @param words Words of the page.
 * @param stem Stem of a word of the query.
 */
function matchesAny(words: readonly PageWord[], stem: string): boolean {
  return words.some(({ word, stem: own }) => word.startsWith(stem) || own.startsWith(stem) || (own.length >= 4 && stem.startsWith(own)));
}
