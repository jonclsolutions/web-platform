/**
 * @file surveys-public.service.ts
 * @path src/app/apps/surveys/public/surveys-public.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Requests of the public survey pages (`surveys/public/…`): the list of the open
 *   public surveys, one survey by its slug or its secret link, a response - every text in the
 *   language of the page (`lang`), never with the admin session (the pages need no sign-in); an
 *   answer 503 (the surveys were switched to maintenance meanwhile) leads to the maintenance page
 *   with the address to come back to (an embedded page shows a notice instead). Also the guard of
 *   the pages and the token telling a page that it is embedded. The secret link opened in this tab
 *   is remembered in memory only (never stored, gone with a reload): the list then shows its survey
 *   too, so whoever came with a link does not read there that no survey is open.
 * @dependencies PublicDataService (SKIP_ADMIN_AUTH_CONTEXT, getFresh), LocalizationService
 *   (language of the page), Router.
 */

import { Injectable, InjectionToken, inject, signal } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { MonoTypeOperatorFunction, Observable, catchError, map, of, tap } from 'rxjs';
import { PublicDataService } from '../../../shared/services/public-data.service';
import { AnalyticsService } from '../../../shared/services/analytics.service';
import { LocalizationService } from '../../../shared/services/localization.service';
import { SKIP_ADMIN_AUTH_CONTEXT } from '../../../core/interceptors/skip-admin-auth';
import { stripLanguagePrefix } from '../../../shared/utils/language-url';
import { LinkedSurveySummary, PublicSurvey, PublicSurveySummary, PublicSurveysStatus } from './surveys-public.models';

/** Address of the maintenance page of the surveys (outside their layout). */
export const SURVEYS_MAINTENANCE_URL = '/survey/maintenance';

/** Endpoint of the status of the public pages. */
export const SURVEYS_STATUS_ENDPOINT = 'surveys/public/status';

/** Whether the pages are shown inside a frame of another page (provided by the embed route). */
export const SURVEY_EMBEDDED = new InjectionToken<boolean>('SURVEY_EMBEDDED', { factory: () => false });

/**
 * @description An address of the surveys the maintenance page may return to: a path below
 *   /survey of letters, digits, `-` and `_` (never another site, never the maintenance page).
 * @param path Path without the language.
 */
export function isSurveyReturnPath(path: unknown): path is string {
  return typeof path === 'string' && /^\/survey(\/[A-Za-z0-9_-]+)*$/.test(path) && !path.startsWith(SURVEYS_MAINTENANCE_URL);
}

/**
 * @description A path of the pages for embedding (`/survey/embed…`) or of the preview.
 * @param path Path without the language.
 */
export function isSurveyFramePath(path: string): boolean {
  return path === '/survey/embed' || path.startsWith('/survey/embed/') || path === '/survey/preview';
}

@Injectable({ providedIn: 'root' })
export class SurveysPublicService {
  private readonly data = inject(PublicDataService);
  private readonly localization = inject(LocalizationService);
  private readonly router = inject(Router);

  /** The surveys answered "in maintenance" (503) on an embedded page (its layout shows the notice). */
  readonly maintenance = signal(false);

  /** Token of the secret link opened in this tab (null = none, sent or closed meanwhile). */
  private linkToken: string | null = null;

  /** @description Translation code of the language of the page. */
  lang(): string {
    return this.localization.getCurrentLanguage();
  }

  /** @description The open public surveys in the language of the page. */
  list(): Observable<PublicSurveySummary[]> {
    return this.get<PublicSurveySummary[]>('surveys/public/surveys', { lang: this.lang() });
  }

  /**
   * @description One survey: a public one by its slug, any one by its secret link.
   * @param ref Slug or token.
   * @param viaLink The secret link.
   */
  survey(ref: string, viaLink: boolean): Observable<PublicSurvey> {
    const survey$ = this.get<PublicSurvey>(this.path(ref, viaLink), { lang: this.lang() });
    if (!viaLink) return survey$;
    return survey$.pipe(tap({
      next: survey => survey.closed ? this.forgetLink(ref) : this.linkToken = ref,
      error: (err: any) => { if (err?.status === 404) this.forgetLink(ref); },
    }));
  }

  /**
   * @description The survey of the secret link opened in this tab, asked again (its language, and
   *   whether it is still open).
   * @returns The survey for the list; null = no link opened, the survey closed or not available.
   */
  linkedSurvey(): Observable<LinkedSurveySummary | null> {
    const token = this.linkToken;
    if (token === null) return of(null);
    return this.survey(token, true).pipe(
      map(survey => survey.closed ? null : {
        token,
        slug: survey.slug,
        title: survey.title,
        description: survey.description ?? '',
        closes_at: survey.closes_at ?? null,
        questions: (survey.sections ?? []).reduce((sum, section) => sum + section.questions.length, 0),
      }),
      catchError(() => of(null)),
    );
  }

  /**
   * @description Forgets the secret link (another one opened meanwhile stays).
   * @param token Token of the link.
   */
  private forgetLink(token: string): void {
    if (this.linkToken === token) this.linkToken = null;
  }

  /**
   * @description Sends a response (with the fields of the captcha).
   * @param ref Slug or token.
   * @param viaLink The secret link.
   * @param body answers, other, duration and the captcha fields.
   * @returns The thank-you text; null after the honeypot (204).
   */
  submit(ref: string, viaLink: boolean, body: Record<string, unknown>): Observable<{ thank_you: string } | null> {
    return this.data.post<{ thank_you: string } | null>(`${this.path(ref, viaLink)}/responses`, { ...body, lang: this.lang() },
      undefined, SKIP_ADMIN_AUTH_CONTEXT).pipe(
      tap(() => this.forgetLink(ref)), // answered - the list does not offer it again
      this.leaveOnMaintenance(),
    );
  }

  /**
   * @description Path of a survey of the API.
   * @param ref Slug or token.
   * @param viaLink The secret link.
   */
  private path(ref: string, viaLink: boolean): string {
    return viaLink ? `surveys/public/link/${encodeURIComponent(ref)}` : `surveys/public/${encodeURIComponent(ref)}`;
  }

  /**
   * @description GET of the public API without the admin session.
   * @param endpoint Path below the API.
   * @param params Query.
   */
  private get<T>(endpoint: string, params: Record<string, string>): Observable<T> {
    return this.data.get<T>(endpoint, params, undefined, SKIP_ADMIN_AUTH_CONTEXT).pipe(this.leaveOnMaintenance());
  }

  /**
   * @description An answer 503 (maintenance) leads to the maintenance page with the current
   *   address to return to (a page in a frame shows the notice of its layout); the error still
   *   reaches the page.
   */
  private leaveOnMaintenance<T>(): MonoTypeOperatorFunction<T> {
    return tap<T>({
      error: (err: any) => {
        if (err?.status !== 503) return;
        const path = stripLanguagePrefix(this.router.url).split(/[?#]/)[0];
        if (isSurveyFramePath(path)) {
          this.maintenance.set(true);
          return;
        }
        if (!path.startsWith(SURVEYS_MAINTENANCE_URL)) {
          this.router.navigate([SURVEYS_MAINTENANCE_URL], isSurveyReturnPath(path) ? { queryParams: { return: path } } : {});
        }
      },
    });
  }
}

/**
 * @description Guard of the pages of the survey layout: while the surveys are in maintenance →
 *   the maintenance page (with the address to return to); an error of the status lets the page
 *   open (the page itself reports a problem of the API).
 * @param _route Route of the page.
 * @param state Address being opened.
 */
export const surveysMaintenanceGuard: CanActivateFn = (_route, state) => {
  const data = inject(PublicDataService);
  const router = inject(Router);
  return data.getFresh<PublicSurveysStatus>(SURVEYS_STATUS_ENDPOINT).pipe(
    map(status => {
      if (status?.is_surveys_active !== false) return true;
      const path = stripLanguagePrefix(state.url).split(/[?#]/)[0];
      return router.createUrlTree([SURVEYS_MAINTENANCE_URL], isSurveyReturnPath(path) ? { queryParams: { return: path } } : {});
    }),
    catchError(() => of(true)),
  );
};

/**
 * @description A secret link never goes to Google Analytics (security audit 2026-12-22 S1): when
 *   gtag.js is already in the document (the visitor came from the website with the analytics
 *   accepted), GA4 would send the address of the single-page navigation - with the secret token of
 *   the survey. The link then opens as a new document: the survey pages never start the analytics,
 *   so the new document has no script. Nothing to do otherwise (the usual navigation).
 * @returns true = go on; false = the browser loads the address itself.
 */
export const surveyLinkPrivacyGuard: CanActivateFn = (_route, state) => {
  if (!inject(AnalyticsService).isLoaded) return true;
  inject(SURVEY_DOCUMENT_LOAD)(state.url);
  return false;
};

/** Loads an address as a new document (the browser itself) - a token for the tests. */
export const SURVEY_DOCUMENT_LOAD = new InjectionToken<(url: string) => void>('SURVEY_DOCUMENT_LOAD', {
  factory: () => (url: string) => window.location.assign(url),
});

