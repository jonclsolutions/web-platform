/**
 * @file survey-preview-modal.component.spec.ts
 * @path src/app/apps/surveys/admin/preview/survey-preview-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the window "Náhled": the frame of the public preview page in the
 *   language, the survey of the editor sent to it (unsaved texts, temporary ids, jumps to the ids
 *   of the sections), the height reported by its page, another language.
 * @dependencies admin-test-helpers, toPreviewSurvey.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { SurveyPreviewModalComponent } from './survey-preview-modal.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';
import { newOption, newQuestion, newSection, toPreviewSurvey } from '../surveys.models';
import { SURVEY_PREVIEW_MESSAGE, SURVEY_PREVIEW_READY } from '../../public/preview/survey-preview.component';

describe('SurveyPreviewModalComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<SurveyPreviewModalComponent>;
  let component: SurveyPreviewModalComponent;

  const draft = () => {
    const first = newSection();
    const second = newSection();
    const question = newQuestion('single');
    question.title = { cz: 'Web?', en: 'Web?' };
    question.options[0].label = { cz: 'Ne' };
    question.options[0].goTo = 'end';
    const yes = newOption();
    yes.label = { cz: 'Ano' };
    yes.goTo = second.key;
    question.options.push(yes);
    first.questions.push(question);
    first.next = second.key;
    return { title: { cz: 'Neuloženo' }, description: {}, thankYou: {}, slug: 's', visibility: 'link' as const, closesAt: '', sections: [first, second] };
  };

  beforeEach(() => {
    ctx = createAdminTestContext();
    TestBed.configureTestingModule({ imports: [SurveyPreviewModalComponent], providers: ctx.providers });
    fixture = TestBed.createComponent(SurveyPreviewModalComponent);
    component = fixture.componentInstance;
    component.draft = draft();
    component.languages = [{ code: 'cz', name: 'Čeština', active: true }, { code: 'en', name: 'English', active: true }];
    component.ngOnChanges();
    fixture.detectChanges();
  });

  afterEach(() => fixture.destroy());

  /**
   * @description The public shape of the editor: temporary ids, jumps to the section ids, Czech
   *   fallback of a missing English text.
   * @input The draft above in English.
   * @output negative ids; next = id of section 2; "Ano" → id of section 2, "Ne" → end; title "Neuloženo".
   */
  it('turns the editor into the public shape', () => {
    const survey = toPreviewSurvey(component.draft, 'en', 's');
    const [first, second] = survey.sections;
    expect(first.id).toBeLessThan(0);
    expect(first.next).toBe(second.id);
    expect(first.questions[0].options.map(option => option.go_to)).toEqual(['end', second.id]);
    expect(survey.title).toBe('Neuloženo');
    expect(first.questions[0].options[1].label).toBe('Ano');
  });

  /**
   * @description The frame is the preview page in the language; its ready message gets the survey;
   *   its height is taken; another language changes the page.
   * @input The frame; READY of the frame window; a height message; switchLang('en').
   * @output src /cs/survey/preview; postMessage of SURVEY_PREVIEW_MESSAGE; height 908; src /en/….
   */
  it('frames the public preview and sends it the survey', () => {
    const frame = fixture.nativeElement.querySelector('iframe') as HTMLIFrameElement;
    expect(frame.getAttribute('src')).toBe('/cs/survey/preview');
    const target = frame.contentWindow!;
    const post = spyOn(target, 'postMessage');
    component.onMessage(new MessageEvent('message', { origin: window.location.origin, source: target, data: { type: SURVEY_PREVIEW_READY } }));
    expect(post.calls.mostRecent().args[0]).toEqual(jasmine.objectContaining({ type: SURVEY_PREVIEW_MESSAGE }));
    component.onMessage(new MessageEvent('message', { origin: window.location.origin, source: target, data: { type: 'js-embed:height', height: 900 } }));
    expect(component.height).toBe(908);
    component.switchLang('en');
    fixture.detectChanges();
    expect(frame.getAttribute('src')).toBe('/en/survey/preview');
  });
});
