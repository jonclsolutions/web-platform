/**
 * @file helpdesk-public.routes.ts
 * @path src/app/apps/helpdesk/public/helpdesk-public.routes.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Public routes of the Helpdesk (/<language>/helpdesk): the page (entry, report), the
 *   privacy policy and the 404. They exist only on the installation where the application is
 *   switched on: elsewhere the API has no `helpdesk/public/status` (404), the routes do not match
 *   and the address is the usual unknown page.
 * @note Not for search engines (SEO_NOINDEX_DATA, robots.txt).
 * @usage `publicRoutes` of HELPDESK_APP.
 */

import { inject } from '@angular/core';
import { CanMatchFn, Routes } from '@angular/router';
import { PUBLIC_AREA_DATA, PublicArea } from '../../../public/public-area';
import { legalPageRoute } from '../../../public/legal/legal-page/legal-page.config';
import { publicNotFoundRoute } from '../../../public/not-found/public-not-found.config';
import { SEO_NOINDEX_DATA } from '../../../shared/utils/seo-route-data';
import { HelpdeskPublicService } from './helpdesk-public.service';

/** Public area of the Helpdesk: its texts (module `helpdesk`), home page and the dark look. */
export const HELPDESK_PUBLIC_AREA: PublicArea = { translationModule: 'helpdesk', path: 'helpdesk', theme: 'dark' };

/** @description The routes match only where the application is switched on. */
export const helpdeskInstalledGuard: CanMatchFn = () => inject(HelpdeskPublicService).isInstalled();

export const HELPDESK_PUBLIC_ROUTES: Routes = [
  {
    path: 'helpdesk',
    canMatch: [helpdeskInstalledGuard],
    data: { [PUBLIC_AREA_DATA]: HELPDESK_PUBLIC_AREA, [SEO_NOINDEX_DATA]: true },
    loadComponent: () => import('./layout/helpdesk-layout.component').then(m => m.HelpdeskLayoutComponent),
    children: [
      { path: '', pathMatch: 'full', title: 'helpdesk.helpdesk', loadComponent: () => import('./page/helpdesk-page.component').then(m => m.HelpdeskPageComponent) },
      legalPageRoute('helpdesk', 'gdpr'),
      publicNotFoundRoute('helpdesk'),
    ],
  },
];
