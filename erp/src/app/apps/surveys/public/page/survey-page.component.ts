/**
 * @file survey-page.component.ts
 * @path src/app/apps/surveys/public/page/survey-page.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The page of one survey: a public one by its slug (/<language>/survey/<slug>) or
 *   any one by its secret link (/<language>/survey/link/<token>); also inside a frame
 *   (/survey/embed/…). Loads the survey in the language of the page, shows its form
 *   (SurveyFormComponent), sends the response with the captcha and the time spent, and shows the
 *   thank-you message; a closed survey says so politely, an unknown one shows "not found". The
 *   title of the survey goes in front of the title of the browser tab. A refusal is told under the
 *   form (a closed survey, the captcha, too many attempts), the problems of the answers at their
 *   questions.
 * @note The responses are anonymous - nothing about the respondent is sent but the answers, the
 *   language and the seconds spent (no cookie). The answers being filled in are kept only in the
 *   sessionStorage of the tab (they survive a reload) and forgotten once sent; leaving the page with
 *   answers asks first. A survey closed while being filled in says so (the API still takes a form
 *   opened before the closing date for a while). A secret link shows no way to the list.
 * @dependencies BasePublicComponent (texts `survey`, `errors` of the module surveys),
 *   SurveysPublicService, SurveyFormComponent, CaptchaComponent (through the form), PageTitleStrategy.
 */

import { ChangeDetectionStrategy, Component, HostListener, ViewChild, inject } from '@angular/core';
import { ActivatedRoute, RouterLink, TitleStrategy } from '@angular/router';
import { Subject, catchError, map, of, switchMap, takeUntil } from 'rxjs';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { PageTitleStrategy } from '../../../../shared/services/page-title.strategy.service';
import { SURVEY_EMBEDDED, SurveysPublicService } from '../surveys-public.service';
import { PublicSurvey, clearProgress, serverProblems, surveyErrorKey } from '../surveys-public.models';
import { SurveyFormComponent, SurveyFormSubmission } from '../form/survey-form.component';

/** States of the page. */
export type SurveyPageState = 'loading' | 'open' | 'closed' | 'not_found' | 'error' | 'done';

@Component({
  selector: 'app-survey-page',
  standalone: true,
  imports: [RouterLink, SurveyFormComponent],
  templateUrl: './survey-page.component.html',
  styleUrls: ['../survey-theme.css', './survey-page.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SurveyPageComponent extends BasePublicComponent {
  protected readonly translationKey = 'survey';
  private readonly surveys = inject(SurveysPublicService);
  private readonly route = inject(ActivatedRoute);
  private readonly titleStrategy = inject(TitleStrategy);
  /** The page is inside a frame of another page (no way back to the list). */
  readonly embedded = inject(SURVEY_EMBEDDED);

  @ViewChild(SurveyFormComponent) form?: SurveyFormComponent;

  state: SurveyPageState = 'loading';
  survey: PublicSurvey | null = null;
  /** Texts `errors`. */
  errors: Record<string, string> | null = null;
  /** Slug or token of the address. */
  ref = '';
  /** The address is a secret link. */
  viaLink = false;
  sending = false;
  errorKey: string | null = null;
  problems: Record<number, string> = {};
  /** The thank-you message of the survey ('' = the default text). */
  thankYou = '';
  /** The survey closed while it was being filled in (the closed state says so). */
  closedWhileFilling = false;
  /** When the form was shown (the seconds of the response). */
  private startedAt = Date.now();
  private readonly reload$ = new Subject<void>();

  /** @description Keeps the texts of the errors. */
  protected override onTranslationsLoaded(translations: any): void {
    this.errors = translations.errors ?? null;
  }

  /** @description Loads the survey of the address (again on a change of the language). */
  protected override onInit(): void {
    this.route.paramMap.pipe(
      map(params => {
        this.viaLink = params.has('token');
        this.ref = params.get('token') ?? params.get('slug') ?? '';
        return this.ref;
      }),
      switchMap(() => this.currentLanguage$),
      switchMap(() => this.load()),
      takeUntil(this.destroy$),
    ).subscribe();
    this.reload$.pipe(switchMap(() => this.load()), takeUntil(this.destroy$)).subscribe();
  }

  /** Key of the answers kept in the tab. */
  get storageKey(): string | null {
    return this.ref ? `${this.viaLink ? 'link' : 'slug'}:${this.ref}` : null;
  }

  /**
   * @description Leaving the page with answers not sent asks first (not inside a frame - the
   *   page around decides there; a reload keeps the answers anyway).
   * @param event The event of the window.
   */
  @HostListener('window:beforeunload', ['$event'])
  onLeave(event: BeforeUnloadEvent): void {
    if (this.embedded || this.state !== 'open' || this.sending || !this.form?.hasAnswers) return;
    event.preventDefault();
    event.returnValue = '';
  }

  /** @description Tries the loading again (the error state). */
  retry(): void {
    this.reload$.next();
  }

  /** @description Loads the survey and sets the state. */
  private load() {
    this.state = this.survey ? this.state : 'loading';
    this.cdr.markForCheck();
    return this.surveys.survey(this.ref, this.viaLink).pipe(
      map(survey => {
        // a new language while filling in: a survey that has just reached its closing date stays
        // open in the language it was opened in - the API still takes the form for a while (A2,
        // re-audit N10); the closed state comes only with a refused sending
        if (survey.closed && this.state === 'open' && this.survey && !this.survey.closed && this.survey.slug === survey.slug) {
          this.cdr.markForCheck();
          return this.survey;
        }
        this.survey = survey;
        if (this.state !== 'done') {
          this.state = survey.closed ? 'closed' : 'open';
          this.startedAt = Date.now();
        }
        this.showSubject(survey.title);
        this.cdr.markForCheck();
        return survey;
      }),
      catchError(err => {
        if (err?.status !== 503) {
          this.state = err?.status === 404 ? 'not_found' : 'error';
          this.survey = null;
          this.showSubject(null);
        }
        this.cdr.markForCheck();
        return of(null);
      }),
    );
  }

  /**
   * @description Sends the answers: waits for the token of the captcha, posts the response with
   *   the seconds spent; the thank-you, or the refusal.
   * @param submission The answers of the form.
   */
  send(submission: SurveyFormSubmission): void {
    const captcha = this.form?.captcha;
    if (this.sending || !captcha) return;
    this.sending = true;
    this.errorKey = null;
    this.problems = {};
    this.cdr.markForCheck();
    const duration = Math.max(0, Math.round((Date.now() - this.startedAt) / 1000));
    captcha.nextToken().pipe(
      switchMap(token => this.surveys.submit(this.ref, this.viaLink, { ...submission, duration, ...captcha.fields(token) })),
      takeUntil(this.destroy$),
    ).subscribe({
      next: answer => {
        this.sending = false;
        this.thankYou = answer?.thank_you ?? this.survey?.thank_you ?? '';
        clearProgress(this.storageKey);
        this.state = 'done';
        this.cdr.markForCheck();
        setTimeout(() => (document.querySelector('.sp-done') as HTMLElement | null)?.focus?.());
      },
      error: err => {
        this.sending = false;
        captcha.reset();
        const key = surveyErrorKey(err);
        if (key === 'closed') {
          this.closedWhileFilling = true;
          clearProgress(this.storageKey);
          this.state = 'closed';
        } else if (key === 'check_fields') {
          this.problems = serverProblems(err);
          this.errorKey = 'check_fields';
        } else {
          this.errorKey = key;
        }
        this.cdr.markForCheck();
      },
    });
  }

  /**
   * @description The title of the survey in front of the title of the browser tab.
   * @param title Title of the survey; null = none.
   */
  private showSubject(title: string | null): void {
    if (this.titleStrategy instanceof PageTitleStrategy) {
      this.titleStrategy.setSubject(title, this.viaLink ? `/survey/link/${this.ref}` : `/survey/${this.ref}`);
    }
  }

  /** @description Clears the title subject when the page goes. */
  protected override onDestroy(): void {
    this.showSubject(null);
  }
}
