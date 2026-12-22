/**
 * @file survey-preview.component.ts
 * @path src/app/apps/surveys/public/preview/survey-preview.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The preview of a survey for the administration (/<language>/survey/preview, in the
 *   frame of the window "Náhled" of the editor): exactly the public form, any state of the survey
 *   (also a draft and unsaved changes). The page has no data of its own - the editor of the same
 *   site sends the survey by postMessage (SURVEY_PREVIEW_MESSAGE, only from the same origin) after
 *   the page says it is ready (SURVEY_PREVIEW_READY). Nothing is ever sent: Send shows the
 *   thank-you with the note of the preview and "Projít znovu".
 * @note No sign-in and no request of the survey: a stranger opening the address sees only the
 *   waiting text. Not indexed (route data + robots.txt).
 * @dependencies BasePublicComponent (texts `survey`, `errors` of the module surveys),
 *   SurveyFormComponent.
 */

import { ChangeDetectionStrategy, Component, HostListener, ViewChild } from '@angular/core';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { PublicSurvey, clearProgress } from '../surveys-public.models';
import { SurveyFormComponent } from '../form/survey-form.component';

/** Type of the message of the editor with the survey. */
export const SURVEY_PREVIEW_MESSAGE = 'jsw-survey-preview';

/** Type of the message of the page: ready for the survey. */
export const SURVEY_PREVIEW_READY = 'jsw-survey-preview-ready';

/**
 * @description Whether a message carries a survey for the preview.
 * @param data Data of the message.
 */
export function previewSurveyOf(data: unknown): PublicSurvey | null {
  const message = data as { type?: unknown; survey?: unknown } | null;
  if (!message || message.type !== SURVEY_PREVIEW_MESSAGE) return null;
  const survey = message.survey as PublicSurvey | null;
  return survey && typeof survey === 'object' && Array.isArray(survey.sections) ? { ...survey, closed: false, preview: true } : null;
}

@Component({
  selector: 'app-survey-preview',
  standalone: true,
  imports: [SurveyFormComponent],
  templateUrl: './survey-preview.component.html',
  styleUrls: ['../survey-theme.css', '../page/survey-page.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SurveyPreviewComponent extends BasePublicComponent {
  protected readonly translationKey = 'survey';

  @ViewChild(SurveyFormComponent) form?: SurveyFormComponent;

  /** The survey of the editor (null until it comes). */
  survey: PublicSurvey | null = null;
  /** Texts `errors`. */
  errors: Record<string, string> | null = null;
  /** Send was pressed - the thank-you is shown. */
  done = false;

  /** @description Keeps the texts of the errors. */
  protected override onTranslationsLoaded(translations: any): void {
    this.errors = translations.errors ?? null;
  }

  /** Background of the page of the frame (the dark look - a framed page is transparent elsewhere). */
  static readonly BACKGROUND = '#0b0b0c';

  /**
   * @description The dark background of the frame (in a page of the site the frame is
   *   transparent; the preview stands alone in the window of the editor) and tells the editor (the
   *   parent window of the same site) that the page is ready.
   */
  protected override onInit(): void {
    document.documentElement.style.background = SurveyPreviewComponent.BACKGROUND;
    document.body.style.background = SurveyPreviewComponent.BACKGROUND;
    if (window.parent && window.parent !== window) {
      window.parent.postMessage({ type: SURVEY_PREVIEW_READY }, window.location.origin);
    }
  }

  /**
   * @description A survey from the editor - only from the same origin.
   * @param event The message.
   */
  @HostListener('window:message', ['$event'])
  onMessage(event: MessageEvent): void {
    if (event.origin !== window.location.origin) return;
    const survey = previewSurveyOf(event.data);
    if (!survey) return;
    // the kept answers of the preview stay (a switch of the language reloads the frame - the same part, the same answers)
    this.survey = survey;
    this.done = false;
    this.cdr.markForCheck();
  }

  /** Key of the answers of the preview kept in the tab. */
  get storageKey(): string | null {
    return this.survey ? `preview:${this.survey.slug}` : null;
  }

  /** @description Send in the preview: only the thank-you (the kept answers are forgotten). */
  finish(): void {
    clearProgress(this.storageKey);
    this.done = true;
    this.cdr.markForCheck();
  }

  /** @description Back to the first part with no answers. */
  again(): void {
    this.done = false;
    this.cdr.markForCheck();
    setTimeout(() => this.form?.restart());
  }
}
