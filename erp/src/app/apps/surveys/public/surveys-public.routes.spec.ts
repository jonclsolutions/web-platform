/**
 * @file surveys-public.routes.spec.ts
 * @path src/app/apps/surveys/public/surveys-public.routes.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the public routes of JS Dotazníky: the order (maintenance, embed and
 *   preview before the layout; `link` and the privacy policy before `:slug`), the frames are not
 *   indexed and know they are framed, the layout has the guard, every page loads its component;
 *   a secret link never goes to Google Analytics.
 * @dependencies SURVEYS_PUBLIC_ROUTES.
 */

import { Type } from '@angular/core';
import { Route } from '@angular/router';
import { TestBed } from '@angular/core/testing';
import { SURVEYS_PUBLIC_ROUTES } from './surveys-public.routes';
import { SURVEY_DOCUMENT_LOAD, SURVEY_EMBEDDED, surveyLinkPrivacyGuard, surveysMaintenanceGuard } from './surveys-public.service';
import { AnalyticsService } from '../../../shared/services/analytics.service';
import { SEO_NOINDEX_DATA } from '../../../shared/utils/seo-route-data';

describe('SURVEYS_PUBLIC_ROUTES', () => {
  /**
   * @description The order and the data of the routes.
   * @input The routes.
   * @output paths in order; noindex and SURVEY_EMBEDDED of the frames; the guard of the layout;
   *   its children link / privacy / slug / 404.
   */
  it('keeps the order and protects the pages', () => {
    expect(SURVEYS_PUBLIC_ROUTES.map(route => route.path)).toEqual(['survey/maintenance', 'survey/embed', 'survey/preview', 'survey']);
    for (const frame of SURVEYS_PUBLIC_ROUTES.slice(1, 3)) {
      expect(frame.data?.[SEO_NOINDEX_DATA]).toBeTrue();
      expect(frame.providers).toContain(jasmine.objectContaining({ provide: SURVEY_EMBEDDED, useValue: true }));
    }
    const layout = SURVEYS_PUBLIC_ROUTES[3];
    expect(layout.canActivateChild).toEqual([surveysMaintenanceGuard]);
    expect(layout.children!.map(child => child.path)).toEqual(['', 'link/:token', 'privacy-policy', ':slug', '**']);
    expect(layout.children![1].data?.[SEO_NOINDEX_DATA]).toBeTrue();
  });

  /**
   * @description Every page loads a component.
   * @input loadComponent of every route and child.
   * @output A component class for each.
   */
  it('loads every page', async () => {
    const all: Route[] = SURVEYS_PUBLIC_ROUTES.flatMap(route => [route, ...(route.children ?? [])]);
    for (const route of all.filter(item => item.loadComponent)) {
      expect(typeof await (route.loadComponent!() as Promise<Type<unknown>>)).withContext(String(route.path)).toBe('function');
    }
  });

  /**
   * @description A secret link is guarded: with Google Analytics in the document the guard stops
   *   the single-page navigation and loads the address as a new document (the token never goes to
   *   GA); without it the navigation goes on (security audit 2026-12-22 S1).
   * @input The link route; AnalyticsService.isLoaded false, then true.
   * @output The guard on the route; true without a load; false with the load of the address.
   */
  it('keeps a secret link away from Google Analytics', () => {
    const survey = SURVEYS_PUBLIC_ROUTES.find(route => route.path === 'survey')!;
    expect(survey.children!.find(route => route.path === 'link/:token')!.canActivate).toContain(surveyLinkPrivacyGuard);
    let loaded = false;
    const load = jasmine.createSpy('load');
    TestBed.configureTestingModule({ providers: [
      { provide: AnalyticsService, useValue: { get isLoaded() { return loaded; } } },
      { provide: SURVEY_DOCUMENT_LOAD, useValue: load },
    ] });
    const run = () => TestBed.runInInjectionContext(() => surveyLinkPrivacyGuard({} as any, { url: '/cs/survey/link/abc' } as any));
    expect(run()).toBeTrue();
    expect(load).not.toHaveBeenCalled();
    loaded = true;
    expect(run()).toBeFalse();
    expect(load).toHaveBeenCalledWith('/cs/survey/link/abc');
  });
});
