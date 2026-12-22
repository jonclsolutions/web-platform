/**
 * @file survey-editor.component.spec.ts
 * @path src/app/apps/surveys/admin/editor/survey-editor.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of SurveyEditorComponent: loading (also missing), the dirty state,
 *   adding / moving / removing sections, questions and choices, saving a draft (the whole
 *   structure) and a published survey (only visibility and closing), the checks before saving and
 *   publishing (also the problems of the API), close / reopen / duplicate / delete, the language
 *   bar and leaving with unsaved changes; dragging a question, the address from the title, the
 *   question before the import of the texts, the warning of the privacy policy, an open survey with
 *   responses never deleted, the note of a new section (UX audit 2026-12-22).
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles), ActivatedRoute (the id), Router
 *   (spy on navigate).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, Router, convertToParamMap } from '@angular/router';
import { HttpErrorResponse, provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { BehaviorSubject, of, throwError } from 'rxjs';
import { SurveyEditorComponent } from './survey-editor.component';
import { Survey } from '../surveys.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('SurveyEditorComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<SurveyEditorComponent>;
  let component: SurveyEditorComponent;
  let navigate: jasmine.Spy;
  let params$: BehaviorSubject<ReturnType<typeof convertToParamMap>>;

  /** A stored draft with one section and one choice question. */
  const stored = (extra: Partial<Survey> = {}): Survey => ({
    id: 5, title: 'Spokojenost', slug: 'spokojenost', status: 'draft', effective_status: 'draft', visibility: 'link', is_editable: true,
    title_i18n: { cz: 'Spokojenost' }, description_i18n: {}, thank_you_i18n: {}, closes_at: null, published_at: null, closed_at: null,
    public_url: null, link_url: 'https://x.cz/survey/link/abc', responses_count: 0, questions_count: 1,
    sections: [{ id: 7, key: '7', title_i18n: {}, description_i18n: {}, next: null, questions: [
      { id: 9, type: 'single', is_required: true, allow_other: false, title_i18n: { cz: 'Web?' }, help_i18n: {}, scale_min: null, scale_max: null,
        scale_min_label_i18n: {}, scale_max_label_i18n: {}, options: [{ id: 11, label_i18n: { cz: 'Ano' }, go_to: null }] },
    ] }],
    ...extra,
  });

  const languages = [{ code: 'cz', name: 'Čeština', active: true }, { code: 'en', name: 'English', active: true }];

  async function create(id = '5', answer: unknown = stored(), granted: string[] | 'all' = 'all'): Promise<void> {
    ctx = createAdminTestContext({ granted });
    (ctx.dataHandler as any).getQuietly.and.callFake((url: string) => {
      if (url === 'languages/surveys') return of(languages);
      return answer instanceof HttpErrorResponse ? throwError(() => answer) : of(answer);
    });
    await TestBed.configureTestingModule({
      imports: [SurveyEditorComponent],
      providers: [...ctx.providers, provideHttpClient(), provideHttpClientTesting(),
        { provide: ActivatedRoute, useValue: { snapshot: { paramMap: convertToParamMap({ id }) }, paramMap: (params$ = new BehaviorSubject(convertToParamMap({ id }))) } }],
    }).compileComponents();
    navigate = spyOn(TestBed.inject(Router), 'navigate').and.returnValue(Promise.resolve(true));
    fixture = TestBed.createComponent(SurveyEditorComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  }

  afterEach(() => fixture?.destroy());

  /**
   * @description The survey is loaded into the form, not dirty; a change makes it dirty.
   * @input GET surveys/surveys/5; then a new question.
   * @output 1 section / 1 question; isDirty false → true; the cards of the page.
   */
  it('loads the survey and tracks changes', async () => {
    await create();
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith('surveys/surveys/5');
    expect(component.draft.sections[0].questions.length).toBe(1);
    expect(component.isDirty).toBeFalse();
    expect(component.languages.length).toBe(2);
    component.addQuestion(component.draft.sections[0], 'scale');
    expect(component.isDirty).toBeTrue();
    expect(component.questionCount).toBe(2);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelectorAll('.sv-question').length).toBe(2);
  });

  /**
   * @description A wrong id or 404 shows "not found"; another error goes to the error dialog.
   * @input id 'x'; 404; 500.
   * @output notFound true, true, false + reportError.
   */
  it('handles a missing survey', async () => {
    await create('x');
    expect(component.notFound).toBeTrue();
    fixture.destroy();
    TestBed.resetTestingModule();
    await create('5', new HttpErrorResponse({ status: 404 }));
    expect(component.notFound).toBeTrue();
    fixture.destroy();
    TestBed.resetTestingModule();
    await create('5', new HttpErrorResponse({ status: 500 }));
    expect(component.notFound).toBeFalse();
    expect((ctx.dataHandler as any).reportError).toHaveBeenCalled();
  });

  /**
   * @description Sections and rows: add, move (the jumps back cleared with a message), remove.
   * @input Add a section; jump section 1 → section 2; move section 2 up; add / remove choices.
   * @output 2 sections; next cleared + info dialog; a choice question keeps one choice.
   */
  it('edits sections, questions and choices', async () => {
    await create();
    component.addSection();
    const second = component.draft.sections[1].key;
    component.draft.sections[0].next = second;
    component.moveSection(1, -1);
    expect(component.draft.sections[0].key).toBe(second);
    expect(component.draft.sections[1].next).toBeNull();
    expect(ctx.alert.open).toHaveBeenCalled();
    const question = component.draft.sections[1].questions[0];
    component.addOption(question);
    expect(question.options.length).toBe(2);
    component.removeOption(question, 0);
    component.removeOption(question, 0);
    expect(question.options.length).toBe(1);
    component.copyQuestion(component.draft.sections[1], 0);
    component.moveQuestion(1, 0, -1);
    expect(component.draft.sections[0].questions.length).toBe(1);
    expect(component.targetsOf(0).map(target => target.value)).toEqual([component.draft.sections[1].key, 'end']);
  });

  /**
   * @description Saving a draft sends the whole structure; a published survey only visibility and
   *   closing; a missing title is refused by the page.
   * @input Change the title and save; a published survey with a closing date; an empty title.
   * @output PUT with sections; PUT {visibility, closes_at}; no PUT + problem 'title'.
   */
  it('saves a draft and a published survey', async () => {
    await create();
    (ctx.dataHandler as any).put.and.returnValue(of(stored({ title: 'Nový', title_i18n: { cz: 'Nový' } })));
    component.draft.title['cz'] = 'Nový';
    expect(await component.save()).toBeTrue();
    const [url, body] = (ctx.dataHandler as any).put.calls.mostRecent().args;
    expect(url).toBe('surveys/surveys/5');
    expect(body.sections[0].questions[0].options[0]).toEqual({ id: 11, label_i18n: { cz: 'Ano' }, go_to: null });
    expect(component.isDirty).toBeFalse();

    component.draft.title = {};
    (ctx.dataHandler as any).put.calls.reset();
    expect(await component.save()).toBeFalse();
    expect((ctx.dataHandler as any).put).not.toHaveBeenCalled();
    expect(component.problems.map(problem => problem.code)).toEqual(['title']);

    fixture.destroy();
    TestBed.resetTestingModule();
    await create('5', stored({ status: 'published', effective_status: 'published', is_editable: false }));
    component.draft.visibility = 'public';
    (ctx.dataHandler as any).put.and.returnValue(of(stored({ status: 'published', effective_status: 'published', is_editable: false, visibility: 'public' })));
    await component.save();
    expect((ctx.dataHandler as any).put.calls.mostRecent().args[1]).toEqual({ visibility: 'public', closes_at: null });
    expect(component.editable).toBeFalse();
  });

  /**
   * @description Publishing: the problems of the page first, then the problems of the API (422),
   *   then success.
   * @input A question without a title; the API answering SURVEY_INCOMPLETE; the API publishing.
   * @output No request + a problem; problems of the API at positions; published + success dialog.
   */
  it('publishes after the checks', async () => {
    await create();
    component.draft.sections[0].questions[0].title = {};
    await component.publish();
    expect((ctx.dataHandler as any).postQuietly).not.toHaveBeenCalled();
    expect(component.problems).toEqual([{ code: 'question_title', section: 0, question: 0 }]);

    (component as any).apply(stored());
    (ctx.dataHandler as any).postQuietly.and.returnValue(throwError(() => new HttpErrorResponse({
      status: 422, error: { error_code: 'SURVEY_INCOMPLETE', problems: ['no_options:1.1'] },
    })));
    await component.publish();
    expect(component.problems).toEqual([{ code: 'no_options', section: 0, question: 0 }]);

    (ctx.dataHandler as any).postQuietly.and.returnValue(of(stored({ status: 'published', effective_status: 'published', is_editable: false })));
    await component.publish();
    expect(component.survey?.status).toBe('published');
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'surveys-editor.published_done', 'success');
  });

  /**
   * @description Close, reopen (a past closing date removed), duplicate (opens the copy), delete.
   * @input The actions with the confirmations accepted.
   * @output The requests; navigation to the copy and to the list.
   */
  it('runs the actions of the state', async () => {
    await create('5', stored({ status: 'published', effective_status: 'published', is_editable: false, closes_at: '2020-01-01T00:00:00Z' }));
    (ctx.dataHandler as any).post.and.returnValue(of(stored({ status: 'closed', effective_status: 'closed', is_editable: false })));
    await component.close();
    expect((ctx.dataHandler as any).post).toHaveBeenCalledWith('surveys/surveys/5/close', {});
    await component.reopen();
    expect((ctx.dataHandler as any).post).toHaveBeenCalledWith('surveys/surveys/5/reopen', { closes_at: null });

    (ctx.dataHandler as any).post.and.returnValue(of(stored({ id: 8 })));
    await component.duplicate();
    expect(navigate).toHaveBeenCalledWith(['/admin/surveys/surveys', 8]);
    // the address of the copy loads it - the same component never keeps the previous survey (T1)
    (ctx.dataHandler as any).getQuietly.and.callFake((url: string) => of(url === 'languages/surveys' ? languages : stored({ id: 8, title: 'Kopie' })));
    params$.next(convertToParamMap({ id: '8' }));
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith('surveys/surveys/8');
    expect(component.surveyId).toBe(8);
    expect(component.survey?.title).toBe('Kopie');

    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.remove();
    expect((ctx.dataHandler as any).delete).not.toHaveBeenCalled();
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    await component.remove();
    expect((ctx.dataHandler as any).delete).toHaveBeenCalledWith('surveys/surveys/8');
    expect(navigate).toHaveBeenCalledWith(['/admin/surveys/surveys']);
  });

  /**
   * @description The language bar counts the missing texts; leaving asks only with changes.
   * @input English with nothing translated; leave clean, then dirty and stay.
   * @output a missing count; confirmLeave true, then the answer of the question (false).
   */
  it('shows missing translations and asks before leaving', async () => {
    await create();
    component.switchLang('en');
    expect(component.isMissing(component.draft.title)).toBeTrue();
    expect(component.placeholderOf(component.draft.title)).toBe('Spokojenost');
    expect(component.confirmLeave()).toBeTrue();
    component.draft.title['en'] = 'Satisfaction';
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    expect(await component.confirmLeave()).toBeFalse();
  });

  /**
   * @description Without surveys-manage the page is read-only (no save bar).
   * @input Only surveys-results-view.
   * @output editable false; no save bar.
   */
  it('is read-only without the permission to manage', async () => {
    await create('5', stored(), ['surveys-results-view']);
    expect(component.editable).toBeFalse();
    expect(fixture.nativeElement.querySelector('.sv-savebar')).toBeNull();
  });

  /**
   * @description A question dragged by its handle lands where the line is - also in another section.
   * @input Two questions in section 1 and a new section 2; drag 1.1 below 1.2, then 1.2 into section 2.
   * @output the order swapped; the question moved into section 2.
   */
  it('drags a question', async () => {
    await create();
    const first = component.draft.sections[0];
    component.addQuestion(first, 'scale');
    component.addSection();
    const [a, b] = first.questions;
    const drag = (section: number, question: number) => component.dragStart({ dataTransfer: null, target: null } as any, section, question);
    const over = (section: number, question: number) => component.dragOver({ preventDefault() {}, dataTransfer: null, currentTarget: null, clientY: 0 } as any, section, question);
    drag(0, 0);
    over(0, 2);
    component.drop({ preventDefault() {} } as any);
    expect(first.questions).toEqual([b, a]);
    drag(0, 0);
    over(1, 0);
    component.drop({ preventDefault() {} } as any);
    expect(component.draft.sections[1].questions).toEqual([b]);
    expect(component.dragging).toBeNull();
  });

  /**
   * @description "Podle názvu" makes the address from the Czech title again; a new section after
   *   one that ended the survey says so.
   * @input The title "Nová anketa 2027"; addSection().
   * @output slug nova-anketa-2027; an info dialog.
   */
  it('makes the address from the title and tells about a new section', async () => {
    await create();
    component.draft.title['cz'] = 'Nová anketa 2027';
    component.slugFromTitle();
    expect(component.draft.slug).toBe('nova-anketa-2027');
    component.addSection();
    expect(ctx.alert.open).toHaveBeenCalledWith('surveys-editor.section_added_title', jasmine.any(String), 'info');
  });

  /**
   * @description Publishing a survey that asks for an e-mail warns when the privacy policy is not
   *   published (404).
   * @input An e-mail question; public/legal/gdpr answering 404; the question declined.
   * @output the question with the warning; nothing published.
   */
  it('warns about an unpublished privacy policy', async () => {
    await create();
    component.addQuestion(component.draft.sections[0], 'email');
    component.draft.sections[0].questions[1].title = { cz: 'E-mail' };
    (ctx.dataHandler as any).getQuietly.and.callFake((url: string) => url.startsWith('public/legal/gdpr')
      ? throwError(() => new HttpErrorResponse({ status: 404 })) : of(stored()));
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.publish();
    expect(ctx.confirm.open.calls.mostRecent().args[1]).toContain('surveys-editor.publish_privacy_missing');
    expect((ctx.dataHandler as any).postQuietly).not.toHaveBeenCalled();
  });

  /**
   * @description The import of the texts asks first; an open survey with responses is never deleted.
   * @input A JSON file declined at the question; remove() of a published survey with 3 responses.
   * @output no request; an info dialog and no delete.
   */
  it('asks before the import and keeps an open survey with responses', async () => {
    await create();
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    const input = { files: [new File(['{"title":"x"}'], 'en.json')], value: 'x' };
    await component.importTexts({ target: input } as any);
    expect(ctx.confirm.open).toHaveBeenCalledWith('surveys-editor.import_confirm_title', jasmine.any(String), jasmine.any(Object));
    expect((ctx.dataHandler as any).post).not.toHaveBeenCalled();
    fixture.destroy();
    TestBed.resetTestingModule();
    await create('5', stored({ status: 'published', effective_status: 'published', is_editable: false, responses_count: 3 }));
    await component.remove();
    expect(ctx.alert.open).toHaveBeenCalledWith('surveys-editor.delete_open_title', 'surveys-editor.delete_open_message', 'info');
    expect((ctx.dataHandler as any).delete).not.toHaveBeenCalled();
  });
});

