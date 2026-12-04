/**
 * @file portal-ui.ts
 * @path src/app/apps/project-portal/public/portal-ui.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Small helpers shared by the layout and the section components of the project
 *   portal: the texts of the portal language (re-rendered after a language switch) and the date /
 *   file size formats of the portal; `keepPortalOutOfSearch()` - the pages of the portal and of the
 *   order form are never listed by search engines.
 * @usage `readonly t = portalTexts();` in a component (injection context), then `t('key')` in the
 *   template; `formatPortalDate(iso, lang)`, `formatFileSize(bytes)`; `keepPortalOutOfSearch()` in
 *   the constructor of an entry page (layout, login, order form).
 * @dependencies ProjectPortalLocalizationService, Meta (@angular/platform-browser)
 */

import { ChangeDetectorRef, DestroyRef, inject } from '@angular/core';
import { Meta } from '@angular/platform-browser';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ProjectPortalLocalizationService } from './project-portal-localization.service';

/** @description Robots value of the portal pages (private links with the client's data). */
export const PORTAL_ROBOTS = 'noindex, nofollow';

/** Query parameter of the portal login: the session was ended (`?ended=1`, instant updates). */
export const PORTAL_ENDED_PARAM = 'ended';

/**
 * @description Keeps the current page out of search engines (VP-08): `<meta name="robots"
 *   content="noindex, nofollow">`. The portal has no public layout, so SeoService (which reads the
 *   route data SEO_NOINDEX_DATA) may not run when a link of the portal is opened directly; the
 *   server also sends `X-Robots-Tag` for these addresses. Call in an injection context.
 */
export function keepPortalOutOfSearch(): void {
  inject(Meta).updateTag({ name: 'robots', content: PORTAL_ROBOTS });
}

/** Text lookup of the portal language. */
export type PortalTexts = (key: string) => string;

/**
 * @description Text lookup of the portal language for an OnPush component: the component is
 *   marked for check whenever the texts change (language switch, texts loaded).
 * @returns `t(key)` - the text, or the fallback of the localization service.
 */
export function portalTexts(): PortalTexts {
  const i18n = inject(ProjectPortalLocalizationService);
  const cdr = inject(ChangeDetectorRef);
  i18n.translations$.pipe(takeUntilDestroyed(inject(DestroyRef))).subscribe(() => cdr.markForCheck());
  return (key: string) => i18n.getValue(key);
}

/**
 * @description Date (Y-m-d or ISO) in the portal language, e.g. "24. prosince 2026" / "December 24, 2026".
 *   A day ("2026-12-24", a deadline) is that day; a moment with its time and offset (the API keeps
 *   UTC, issue #86) is the day of the browser - 23:30 UTC is the next day in Prague.
 * @param iso Date; empty = ''.
 * @param language Portal language ('en' = English, otherwise Czech).
 */
export function formatPortalDate(iso: string | null | undefined, language: string): string {
  if (!iso) return '';
  const moment = iso.length > 10 && !isNaN(new Date(iso).getTime());
  return (moment ? new Date(iso) : new Date(iso.slice(0, 10) + 'T00:00:00')).toLocaleDateString(
    language === 'en' ? 'en-US' : 'cs-CZ',
    { day: 'numeric', month: 'long', year: 'numeric' }
  );
}

/**
 * @description Size of a file: "12 KB" below 1 MB, otherwise "1.5 MB".
 * @param bytes Size in bytes.
 */
export function formatFileSize(bytes: number): string {
  if (!bytes && bytes !== 0) return '';
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}
