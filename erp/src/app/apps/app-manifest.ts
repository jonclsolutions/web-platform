/**
 * @file app-manifest.ts
 * @path src/app/apps/app-manifest.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shape of the manifest of one application of the frontend - everything the core
 *   (routing, admin layout, the "Applications" page) needs to know about it. The core never
 *   imports a file of an application; it reads the manifests listed in apps.registry.ts.
 * @usage `export const WEB_APP: AppManifest = { id: 'web', … }` in apps/<app>/<app>.app.ts and
 *   one line in apps.registry.ts.
 * @note An application built in may still be switched off in the installation (API
 *   config/apps.php `enabled`) - the session tells which are on (AuthService.isAppEnabled()).
 * @dependencies admin-navigation.config (types of the sidebar), AdminIconComponent (icon names).
 */

import type { Routes } from '@angular/router';
import type { AdminNavGroup } from '../admin/admin-navigation.config';
import type { AdminIconName } from '../admin/components/admin-icon/admin-icon.component';
import type { PublicArea } from '../public/public-area';

/** Colour of an application in the shared views of the core (e.g. the calendar):
 *  a palette of shared/styles/tokens.css (`--color-<name>-600` / `-50`). */
export type AppColor = 'indigo' | 'emerald' | 'rose' | 'amber';

/**
 * Maintenance switch of the public part of an application (shown by the core: dashboard header,
 * page Applications). The API endpoint answers GET with the state and takes PUT
 * `{ <activeField>, <messageField>, confirm_password }`.
 */
export interface AppMaintenance {
  /** Admin endpoint of the switch (e.g. `web/settings`). */
  endpoint: string;
  /** Permission of the endpoint - without it the state is shown, the switch is not. */
  permission: string;
  /** Field of the on / off state. */
  activeField: string;
  /** Field of the text of the maintenance page (also the message of the API answer 503). */
  messageField: string;
  /**
   * The public maintenance page shows the saved text (`messageField`; empty = its own translated
   * default text in the language of the visitor) - the switch then lets the admin write it. Without
   * it the page has only its own translated texts and the saved one is never shown to visitors.
   */
  showsMessage?: boolean;
}

/** Ids of the applications (the same as the API registry, config/apps.php). */
export type AppId = 'web' | 'shop' | 'project-portal' | 'js-creator' | 'js-servers' | 'booking' | 'surveys' | 'helpdesk';

/** Manifest of one application. */
export interface AppManifest {
  /** Id - also the URL segment of its admin (`/admin/<id>/…`) and of its admin i18n folder. */
  id: AppId;
  /** Icon of the tab / switcher / application card. */
  icon: AdminIconName;
  /** Colour of its items in the calendar. */
  color: AppColor;
  /** Key of the name in the admin i18n section `admin-layout`. */
  nameKey: string;
  /** Key of the short description (application card) in `admin-layout`. */
  descriptionKey: string;
  /** Permission that shows the application in the admin at all. */
  tabPermission: string;
  /**
   * The application is for the sysadmin role only (API `AppManifest::sysadminOnly()`): no
   * permission shows its tab or opens its pages (appAccessGuard); its pages also use
   * `sysadminOnly` in `nav`.
   */
  sysadminOnly?: boolean;
  /** Sidebar of its admin; the first page the user may open is its landing page. */
  nav: AdminNavGroup[];
  /** Loads the routes below `/admin/<id>/` (pages lazy-loaded with `loadComponent`, `data.permission` + `data.help`). A dynamic
   *  import: the visitors of the public pages never download them, the admin loads all tables when it opens (loadAdmin()). */
  adminRoutes: () => Promise<Routes>;
  /** Public area of its public pages (also in the data of its layout route) - the bootstrap
   *  loads the texts of the area of the first URL before the first render. */
  publicArea?: PublicArea;
  /** Top-level public routes (placed before the admin routes). */
  publicRoutes?: Routes;
  /** Public catch-all routes - placed after every other route (e.g. the 404 of the public web). */
  publicFallbackRoutes?: Routes;
  /** The admin has its own translations (apps/<id>/admin/i18n/{lang}.json). */
  adminI18n?: boolean;
  /** Maintenance switch of its public part (none = the application cannot be switched off). */
  maintenance?: AppMaintenance;
  /**
   * Path of its audit log page below `/admin/<id>/` (a page of `nav`) - the page Applications
   * links its errors there (`?preset=errors`); none = no link.
   */
  logsPage?: string;
  /**
   * Admin pages of the parts of what a language lacks that live outside the texts page
   * (`AppManifest::contentMissing()` of the API, e.g. the confirmation e-mail): part → address,
   * `{lang}` = the language. A click on the part in the window Jazyky opens it.
   */
  missingPartLinks?: Record<string, string>;
  /**
   * Page of `nav` (path below `/admin/<id>/`) with its window "Jazyky" - the languages the
   * application offers from the central languages (Core → Jazyky); `?languages=open` opens the
   * window. None = the application has no public texts of its own.
   */
  languagesPage?: string;
  /**
   * Types of the security events its API writes (`CoreSecurityEvent::record()` of the API, e.g.
   * a failed sign-in to its portal). The security monitoring of the core lists them with the
   * core types; their texts (`event_<type>`, `explain_<type>_what`, `explain_<type>_recommendation`)
   * are in the `security-events` section of its admin translations (`adminI18n`).
   */
  securityEventTypes?: readonly string[];
}
