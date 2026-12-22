/**
 * @file surveys-public.routes.ts
 * @path src/app/apps/surveys/public/surveys-public.routes.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Public routes of JS Dotazníky (always with the language of the page in front:
 *   /cs/survey/…): the list of the open public surveys, the secret link of a survey
 *   (`link/<token>`), the privacy policy of the surveys, the page of a public survey (`<slug>`) and
 *   the 404 in the survey layout; the maintenance page outside the layout; the framed pages
 *   (`embed/<slug>`, `embed/link/<token>` - EmbedRegistry; `preview` - the preview of the
 *   administration) without header / footer, not indexed.
 * @note The maintenance, embed and preview routes MUST stay BEFORE the 'survey' route, and `link` /
 *   `privacy-policy` before `:slug` (the first matching route wins).
 * @note The secret links, the framed pages, the maintenance page and the 404 carry SEO_NOINDEX_DATA;
 *   robots.txt disallows the secret links and the framed pages too. A secret link opens as a new
 *   document when Google Analytics is in the current one (surveyLinkPrivacyGuard - the token never
 *   goes to GA with a single-page navigation).
 * @usage `publicRoutes` of SURVEYS_APP (surveys.app.ts), composed by app.routes.ts.
 */

import { Routes } from '@angular/router';
import { PUBLIC_AREA_DATA, PublicArea } from '../../../public/public-area';
import { legalPageRoute } from '../../../public/legal/legal-page/legal-page.config';
import { publicNotFoundRoute } from '../../../public/not-found/public-not-found.config';
import { SEO_NOINDEX_DATA } from '../../../shared/utils/seo-route-data';
import { SURVEY_EMBEDDED, surveyLinkPrivacyGuard, surveysMaintenanceGuard } from './surveys-public.service';

/** Public area of the surveys: their texts (module `surveys`), home page and the dark look. */
export const SURVEYS_PUBLIC_AREA: PublicArea = { translationModule: 'surveys', path: 'survey', theme: 'dark' };

/** The page of one survey (the same for the slug, the link and the frame). */
const surveyPage = () => import('./page/survey-page.component').then(m => m.SurveyPageComponent);

export const SURVEYS_PUBLIC_ROUTES: Routes = [
  {
    path: 'survey/maintenance',
    title: 'surveys.maintenance',
    data: { [SEO_NOINDEX_DATA]: true },
    loadComponent: () => import('./maintenance/survey-maintenance.component').then(m => m.SurveyMaintenanceComponent),
  },
  // The framed pages (a page of the site, the preview of the administration): no header / footer,
  // not indexed; the maintenance is a notice of their layout (no redirect).
  {
    path: 'survey/embed',
    data: { [PUBLIC_AREA_DATA]: SURVEYS_PUBLIC_AREA, [SEO_NOINDEX_DATA]: true },
    providers: [{ provide: SURVEY_EMBEDDED, useValue: true }],
    loadComponent: () => import('./embed/survey-embed-layout.component').then(m => m.SurveyEmbedLayoutComponent),
    children: [
      { path: 'link/:token', title: 'surveys.survey', loadComponent: surveyPage },
      { path: ':slug', title: 'surveys.survey', loadComponent: surveyPage },
      publicNotFoundRoute('surveys'),
    ],
  },
  {
    path: 'survey/preview',
    data: { [PUBLIC_AREA_DATA]: SURVEYS_PUBLIC_AREA, [SEO_NOINDEX_DATA]: true },
    providers: [{ provide: SURVEY_EMBEDDED, useValue: true }],
    loadComponent: () => import('./embed/survey-embed-layout.component').then(m => m.SurveyEmbedLayoutComponent),
    children: [
      {
        path: '',
        pathMatch: 'full',
        title: 'surveys.survey',
        loadComponent: () => import('./preview/survey-preview.component').then(m => m.SurveyPreviewComponent),
      },
    ],
  },
  {
    path: 'survey',
    data: { [PUBLIC_AREA_DATA]: SURVEYS_PUBLIC_AREA },
    canActivateChild: [surveysMaintenanceGuard],
    loadComponent: () => import('./layout/survey-layout.component').then(m => m.SurveyLayoutComponent),
    children: [
      {
        path: '',
        pathMatch: 'full',
        title: 'surveys.list',
        loadComponent: () => import('./list/survey-list.component').then(m => m.SurveyListComponent),
      },
      // a secret link never in Google Analytics: a new document when gtag.js is loaded (surveyLinkPrivacyGuard)
      { path: 'link/:token', title: 'surveys.survey', data: { [SEO_NOINDEX_DATA]: true }, canActivate: [surveyLinkPrivacyGuard], loadComponent: surveyPage },
      // the privacy policy of the core (public/legal) in the layout and texts of the surveys
      legalPageRoute('surveys', 'gdpr'),
      { path: ':slug', title: 'surveys.survey', loadComponent: surveyPage },
      // Unknown /survey/… address (more segments) - LAST child (404 in the layout and language).
      publicNotFoundRoute('surveys'),
    ],
  },
];
