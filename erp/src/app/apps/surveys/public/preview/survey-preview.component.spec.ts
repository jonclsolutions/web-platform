/**
 * @file survey-preview.component.spec.ts
 * @path src/app/apps/surveys/public/preview/survey-preview.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the preview page: a survey only from a message of the own origin, the
 *   form without the captcha, Send only shows the thank-you (nothing is sent) and "Projít znovu".
 * @dependencies createPublicPageContext, previewSurveyOf.
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { SurveyPreviewComponent, SURVEY_PREVIEW_MESSAGE, previewSurveyOf } from './survey-preview.component';
import { PublicPageContext, createPublicPageContext, textOf } from '../../../../../testing/public-test-helpers';
import { SURVEYS_PUBLIC_AREA } from '../surveys-public.routes';
import { PublicSurvey } from '../surveys-public.models';

describe('SurveyPreviewComponent', () => {
  const SURVEY: PublicSurvey = {
    closed: false, slug: 'x', lang: 'cz', title: 'Náhled', thank_you: 'Díky!', sections: [
      { id: -1, title: '', description: '', next: null, questions: [
        { id: -2, type: 'short_text', required: false, allow_other: false, title: 'Jméno', help: '', scale: null, options: [] },
      ] },
    ],
  };
  let ctx: PublicPageContext;
  let fixture: ComponentFixture<SurveyPreviewComponent>;
  let component: SurveyPreviewComponent;
  const el = () => fixture.nativeElement as HTMLElement;

  beforeEach(() => {
    ctx = createPublicPageContext({ translations: { survey: { preview_badge: 'Náhled', preview_waiting: 'Čekám', submit: 'Odeslat', thank_you_heading: 'Odesláno', preview_again: 'Znovu' }, errors: {} }, area: SURVEYS_PUBLIC_AREA });
    TestBed.configureTestingModule({ imports: [SurveyPreviewComponent], providers: ctx.providers });
    fixture = TestBed.createComponent(SurveyPreviewComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  /**
   * @description Only a survey message of the own origin is taken.
   * @input Messages of another origin, of another type, of the own origin.
   * @output waiting, waiting, the form with its title; previewSurveyOf null for a wrong shape.
   */
  it('takes the survey only from the own origin', () => {
    component.onMessage(new MessageEvent('message', { origin: 'https://evil.example', data: { type: SURVEY_PREVIEW_MESSAGE, survey: SURVEY } }));
    expect(component.survey).toBeNull();
    component.onMessage(new MessageEvent('message', { origin: window.location.origin, data: { type: 'other', survey: SURVEY } }));
    expect(component.survey).toBeNull();
    component.onMessage(new MessageEvent('message', { origin: window.location.origin, data: { type: SURVEY_PREVIEW_MESSAGE, survey: SURVEY } }));
    fixture.detectChanges();
    expect(textOf(el(), 'h1')).toBe('Náhled');
    expect(el().querySelector('app-captcha')).toBeNull();
    expect(previewSurveyOf({ type: SURVEY_PREVIEW_MESSAGE, survey: { title: 'x' } })).toBeNull();
  });

  /**
   * @description Send shows the thank-you without any request; "Znovu" goes back to the form.
   * @input The survey; Send; Znovu.
   * @output no POST; "Díky!"; the form again.
   */
  it('never sends anything', fakeAsync(() => {
    component.onMessage(new MessageEvent('message', { origin: window.location.origin, data: { type: SURVEY_PREVIEW_MESSAGE, survey: SURVEY } }));
    fixture.detectChanges();
    el().querySelector<HTMLButtonElement>('button[type=submit]')!.click();
    tick();
    fixture.detectChanges();
    expect(ctx.publicData.post).not.toHaveBeenCalled();
    expect(textOf(el(), '.sp-lead')).toBe('Díky!');
    component.again();
    tick();
    fixture.detectChanges();
    expect(el().querySelector('app-survey-form')).not.toBeNull();
  }));
});
