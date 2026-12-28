/**
 * @file admin-navigation.config.ts
 * @path src/app/admin/admin-navigation.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Navigation of the admin as data: the sidebar of the core (CORE_NAV) and, through
 *   the registry, the sidebars of the applications (`nav` of their manifests). Every page lists the
 *   permission it needs - the same keys as the routes (`data.permission`) and the API
 *   (`permission:` middleware). AdminLayoutComponent builds the sidebar from it, shows the tab of a
 *   module (core / an application) only when the user may open at least one page of it, and a
 *   click on the tab opens the first such page (in this order). `admin-navigation.config.spec.ts`
 *   compares the pages with the route tables, so a renamed permission cannot silently show a page
 *   the router then refuses.
 * @note Order = order of the sidebar; the first page is the landing page of the module.
 * @note An optional page switched off in the repository (core-pages.ts) is left out by navOf() -
 *   the menu, the search, the links and the manual take the pages from there.
 * @dependencies apps.registry (manifests of the installed applications), AdminIconComponent (icon names),
 *   core-pages.ts.
 */

import { AdminIconName } from './components/admin-icon/admin-icon.component';
import { APPS, appById } from '../apps/apps.registry';
import { hasCorePage } from '../core/config/core-pages';

/** Id of the core module of the admin. */
export const CORE_MODULE = 'core';

/** A module of the admin: the core or the id of an installed application. */
export type AdminModule = string;

/** One page of the sidebar. */
export interface AdminNavItem {
  /** Route path below `/admin/<module>/`. */
  path: string;
  /** Required permission (`a|b` = any of them); null = no permission - with `sysadminOnly` the sysadmin role only, otherwise every signed-in user. */
  permission: string | null;
  /** Page open to the sysadmin role only (no permission key - see sysadminGuard). */
  sysadminOnly?: boolean;
  /** Key of the label in the admin i18n section `admin-layout`. */
  labelKey: string;
  /** Key of the tooltip in `admin-layout` (default: the label). */
  titleKey?: string;
  /** Icon of the item. */
  icon: AdminIconName;
  /**
   * Words people type when they look for the page in the admin search (top bar) - Czech and
   * English, any form (matched from the start of the word, without diacritics and endings);
   * the label of the page is searched anyway.
   */
  keywords?: readonly string[];
}

/** One section of the sidebar. */
export interface AdminNavGroup {
  /** Unique key - the collapsed state is remembered under it (e.g. 'web-business'). */
  key: string;
  /** Key of the heading in the admin i18n section `admin-layout`. */
  labelKey: string;
  /** Pages of the section. */
  items: AdminNavItem[];
}

/**
 * Permission that switches the core tab on ("[recommended: always on] show the … tab"); the
 * applications have theirs in the manifest (`tabPermission`).
 */
export const CORE_TAB_PERMISSION = 'view-core';

/** Sidebar of the core, in order - with every optional page (read it through navOf()). */
export const CORE_NAV: AdminNavGroup[] = [
  {
    key: 'core-overview', labelKey: 'nav_group_overview',
    items: [
      { path: 'welcome-page', permission: 'core-view-welcome-page', labelKey: 'nav_welcome', keywords: ['vítejte', 'úvod', 'domů', 'start', 'welcome', 'home'], icon: 'home' },
      { path: 'dashboard', permission: 'view-core', labelKey: 'nav_dashboard', titleKey: 'nav_core_dashboard', keywords: ['nástěnka', 'přehled', 'statistiky', 'grafy', 'stav systému', 'dashboard', 'overview', 'statistics'], icon: 'bar-chart' },
      { path: 'calendar', permission: null, labelKey: 'nav_calendar', keywords: ['kalendář', 'události', 'termíny', 'připomínky', 'úkoly', 'agenda', 'calendar', 'events', 'reminders', 'tasks'], icon: 'calendar' },
      { path: 'apps', permission: null, labelKey: 'nav_apps', keywords: ['aplikace', 'moduly', 'údržba', 'zapnutí', 'vypnutí', 'stav aplikací', 'applications', 'apps', 'modules', 'maintenance'], icon: 'layers' },
      { path: 'releases', permission: null, labelKey: 'nav_releases', keywords: ['verze', 'novinky', 'změny', 'changelog', 'aktualizace', 'release', 'releases', 'version', 'updates'], icon: 'tag' },
    ],
  },
  {
    key: 'core-legal', labelKey: 'nav_group_legal',
    items: [
      { path: 'edit-legal', permission: 'core-legal-documents-view|core-legal-config-view', labelKey: 'nav_gdpr', keywords: ['právní dokumenty', 'obchodní podmínky', 'vop', 'gdpr', 'ochrana osobních údajů', 'cookies', 'zásady', 'retence', 'uchovávání dat', 'legal', 'terms', 'privacy policy', 'retention'], icon: 'shield' },
      { path: 'settings', permission: 'core-legal-config-view', labelKey: 'nav_company_info', keywords: ['firemní profil', 'firma', 'společnost', 'ičo', 'dič', 'adresa', 'kontakt', 'logo', 'slogan', 'sociální sítě', 'company', 'profile', 'branding', 'social networks'], icon: 'building' },
      { path: 'external-links', permission: 'core-external-links-view', labelKey: 'nav_external_links', keywords: ['externí odkazy', 'odkazy', 'záložky', 'nástroje', 'links', 'external links', 'bookmarks', 'tools'], icon: 'external-link' },
    ],
  },
  {
    key: 'core-users', labelKey: 'nav_group_users',
    items: [
      { path: 'administrators', permission: 'core-administrators-view', labelKey: 'nav_administrators', keywords: ['účty', 'uživatelé', 'administrátoři', 'zaměstnanci', 'pozvánka', 'aktivace', 'accounts', 'users', 'administrators', 'invitation'], icon: 'lock' },
      { path: 'edit-roles', permission: null, sysadminOnly: true, labelKey: 'nav_edit_roles_text', titleKey: 'nav_edit_roles_title', keywords: ['role', 'oprávnění', 'práva', 'přístup', 'roles', 'permissions', 'access rights'], icon: 'shield-check' },
    ],
  },
  {
    key: 'core-system', labelKey: 'nav_group_system',
    items: [
      { path: 'languages', permission: 'core-languages-view', labelKey: 'nav_languages', keywords: ['jazyky', 'překlady', 'lokalizace', 'vlajky', 'jazykové mutace', 'languages', 'translations', 'localization', 'flags'], icon: 'languages' },
      { path: 'logs', permission: 'core-logs-view', labelKey: 'nav_core_logs', keywords: ['logy', 'záznamy', 'audit', 'historie změn', 'chyby', 'logs', 'audit log', 'history', 'errors'], icon: 'file-lines' },
      { path: 'security-events', permission: 'core-security-view', labelKey: 'nav_security_events', keywords: ['bezpečnost', 'přihlášení', 'útoky', 'blokace', 'podezřelé pokusy', 'security', 'login attempts', 'events', 'monitoring'], icon: 'shield' },
      { path: 'support', permission: 'core-support-manage', labelKey: 'nav_support', keywords: ['hlášení chyb', 'nahlásit chybu', 'podpora', 'klíč', 'report a problem', 'support', 'key'], icon: 'message' },
      // The checks of this installation - the sysadmin role only (no permission opens it).
      { path: 'system-status', permission: null, sysadminOnly: true, labelKey: 'nav_system_status', keywords: ['stav systému', 'kontrola serveru', 'zdraví', 'databáze', 'fronta', 'disk', 'certifikát', 'diagnostika', 'system status', 'health', 'server check', 'queue', 'disk space', 'certificate'], icon: 'activity' },
    ],
  },
];

/**
 * @description Pages of the own account - core routes shown at the bottom of the sidebar of EVERY
 *   module (above the manual and sign-out) and in the account panel of the header, not in a
 *   section; every signed-in user may open them (no permission).
 */
export const ACCOUNT_PAGES: readonly AdminNavItem[] = [
  { path: 'personal-info', permission: null, labelKey: 'nav_my_account', keywords: ['můj účet', 'profil', 'heslo', 'dvoufázové ověření', '2fa', 'fotka', 'jazyk administrace', 'předvolby', 'my account', 'password', 'two-factor', 'preferences'], icon: 'user' },
];

/**
 * @description Sidebar of a module.
 * @param module 'core' or an application id.
 * @returns The sections (empty for an unknown module); the core without its switched-off pages.
 */
export function navOf(module: AdminModule): AdminNavGroup[] {
  if (module !== CORE_MODULE) return appById(module)?.nav ?? [];
  return CORE_NAV.map(group => ({ ...group, items: group.items.filter(item => hasCorePage(item.path)) }));
}

/**
 * @description Pages of a module in sidebar order.
 * @param module 'core' or an application id.
 */
export function pagesOf(module: AdminModule): AdminNavItem[] {
  return navOf(module).flatMap(group => group.items);
}

/**
 * @description Tab permission of a module.
 * @param module 'core' or an application id.
 * @returns The key, or null for an unknown module.
 */
export function tabPermissionOf(module: AdminModule): string | null {
  return module === CORE_MODULE ? CORE_TAB_PERMISSION : (appById(module)?.tabPermission ?? null);
}

/** Modules of the admin: the core first, then the installed applications (registry order). */
export function adminModules(): AdminModule[] {
  return [CORE_MODULE, ...APPS.map(app => app.id)];
}
