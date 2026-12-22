/**
 * @file survey-results.component.spec.ts
 * @path src/app/apps/surveys/admin/results/survey-results.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of SurveyResultsComponent: the survey and its summary loaded (columns by
 *   the questions, a card per question), the tabs, the summary following the filters, deleting all
 *   responses, and an account without the results sent to the editor.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles), ActivatedRoute (the id), Router
 *   (spy on navigate).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, Router, convertToParamMap } from '@angular/router';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { BehaviorSubject, of } from 'rxjs';
import { SurveyResultsComponent } from './survey-results.component';
import { Survey, SurveySummary } from '../surveys.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('SurveyResultsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<SurveyResultsComponent>;
  let component: SurveyResultsComponent;
  let navigate: jasmine.Spy;
  let params$: BehaviorSubject<ReturnType<typeof convertToParamMap>>;

  const survey: Survey = {
    id: 5, title: 'Spokojenost', slug: 'spokojenost', status: 'published', effective_status: 'published', visibility: 'public', is_editable: false,
    title_i18n: { cz: 'Spokojenost' }, description_i18n: {}, thank_you_i18n: {}, closes_at: null, published_at: null, closed_at: null, public_url: null,
    sections: [{ id: 7, key: '7', title_i18n: {}, description_i18n: {}, next: null, questions: [
      { id: 9, type: 'single', is_required: true, allow_other: true, title_i18n: { cz: 'Web?' }, help_i18n: {}, scale_min: null, scale_max: null,
        scale_min_label_i18n: {}, scale_max_label_i18n: {}, options: [{ id: 11, label_i18n: { cz: 'Ano' }, go_to: null }] },
      { id: 10, type: 'scale', is_required: false, allow_other: false, title_i18n: { cz: 'Známka' }, help_i18n: {}, scale_min: 1, scale_max: 3,
        scale_min_label_i18n: {}, scale_max_label_i18n: {}, options: [] },
    ] }],
  };
  const summary: SurveySummary = { responses: 4, questions: [
    { id: 9, type: 'single', title: 'Web?', answered: 4, options: [{ id: 11, label: 'Ano', count: 3 }], other: { count: 1, latest: [{ text: 'Portál', count: 1 }] } },
    { id: 10, type: 'scale', title: 'Známka', answered: 2, scale: { min: 1, max: 3, min_label: '', max_label: '', counts: [{ value: 1, count: 0 }, { value: 2, count: 1 }, { value: 3, count: 1 }], average: 2.5 } },
  ] };

  async function create(granted: string[] | 'all' = 'all'): Promise<void> {
    ctx = createAdminTestContext({ granted });
    (ctx.dataHandler as any).getQuietly.and.callFake((url: string) => of(url.includes('/results/summary') ? summary : survey));
    await TestBed.configureTestingModule({
      imports: [SurveyResultsComponent],
      providers: [...ctx.providers, provideHttpClient(), provideHttpClientTesting(),
        { provide: ActivatedRoute, useValue: { snapshot: { paramMap: convertToParamMap({ id: '5' }), queryParamMap: convertToParamMap({}), data: {} }, queryParamMap: of(convertToParamMap({})), paramMap: (params$ = new BehaviorSubject(convertToParamMap({ id: '5' }))) } }],
    }).compileComponents();
    navigate = spyOn(TestBed.inject(Router), 'navigate').and.returnValue(Promise.resolve(true));
    fixture = TestBed.createComponent(SurveyResultsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  }

  afterEach(() => fixture?.destroy());

  /**
   * @description The survey gives the columns (one per question), the summary a card per question
   *   with its bars; the endpoint of the table is the responses of the survey.
   * @input GET surveys/surveys/5 and its summary.
   * @output a_9 / a_10 columns; 2 cards; percent 75; scale top 1.
   */
  it('loads the survey and its summary', async () => {
    await create();
    expect(component.apiEndpoint).toBe('surveys/surveys/5/responses');
    expect(component.columns.map(column => column.key)).toContain('a_10');
    expect(component.graphColumns.map(column => column.key)).toEqual(['a_9', 'a_10', 'lang']);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelectorAll('.sr-card').length).toBe(2);
    expect(component.percent(3, summary.questions[0])).toBe(75);
    expect(component.scaleTop(summary.questions[1])).toBe(1);
    expect(component.numberOf(10)).toBe('1.2');
    // a published survey: the way to its (locked) editor is "Nastavení dotazníku" (audit 4 U2)
    expect(fixture.nativeElement.querySelector('.sr-head-action')?.textContent?.trim()).toBe('surveys-results.open_settings');
  });

  /**
   * @description The summary follows the conditions of the filters; the tabs switch.
   * @input applyFilters with conditions; setTab('responses').
   * @output the summary request with the conditions; tab responses.
   */
  it('follows the filters and switches the tabs', async () => {
    await create();
    component.applyFilters({ conditions: '[{"f":"lang","o":"eq","v":"en"}]' });
    const url = (ctx.dataHandler as any).getQuietly.calls.mostRecent().args[0] as string;
    expect(url).toContain('/results/summary?');
    expect(decodeURIComponent(url)).toContain('"v":"en"');
    component.setTab('responses');
    expect(component.tab).toBe('responses');
  });

  /**
   * @description A click on a bar filters the summary and the table by the choice (a chip with ×);
   *   the same bar again removes it; other filters keep it (UX audit C2).
   * @input filterByChoice(question 9, option 11); applyFilters; clearChoice().
   * @output question=9&option=11 in the summary and the filters; the chip; then none.
   */
  it('filters by a clicked bar', async () => {
    await create();
    component.filterByChoice(summary.questions[0], 11, 'Ano');
    let url = (ctx.dataHandler as any).getQuietly.calls.mostRecent().args[0] as string;
    expect(component.filters['lang']).toBe('cz' as any);
    expect(component.graphEndpoint).toBe('surveys/surveys/5/responses?lang=cz');
    expect(url).toContain('question=9');
    expect(url).toContain('option=11');
    expect(component.filters['question']).toBe(9 as any);
    expect(component.isChosen(summary.questions[0], 11)).toBeTrue();
    expect(component.activeFilterCount).toBe(0);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.sr-chip')?.textContent).toContain('Web?: Ano');
    component.applyFilters({ conditions: '[{"f":"lang","o":"eq","v":"en"}]' });
    expect(component.filters['option']).toBe('11' as any);
    component.clearChoice();
    url = (ctx.dataHandler as any).getQuietly.calls.mostRecent().args[0] as string;
    expect(url).not.toContain('question=');
    expect(component.filters['question']).toBeUndefined();
  });

  /**
   * @description A draft shows its card with the way to the editor instead of the tabs (C5).
   * @input A survey with status draft.
   * @output .sr-draft with the link; no tabs.
   */
  it('shows a draft card', async () => {
    const status = survey.status;
    (survey as any).status = 'draft';
    try {
      await create();
      fixture.detectChanges();
      expect(fixture.nativeElement.querySelector('.sr-draft a')).not.toBeNull();
      expect(fixture.nativeElement.querySelector('.sr-tabs')).toBeNull();
    } finally {
      (survey as any).status = status;
    }
  });

  /**
   * @description Another survey of the same page: its survey, endpoint and summary, no filter of
   *   the previous one (re-audit 3 T1).
   * @input A bar filter on survey 5; the address changes to 6.
   * @output surveyId 6, endpoint …/6/responses, GET surveys/surveys/6, no choice filter.
   */
  it('switches to another survey of the address', async () => {
    await create();
    component.filterByChoice(summary.questions[0], 11, 'Ano');
    params$.next(convertToParamMap({ id: '6' }));
    expect(component.surveyId).toBe(6);
    expect(component.apiEndpoint).toBe('surveys/surveys/6/responses');
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith('surveys/surveys/6');
    expect(component.choiceFilter).toBeNull();
    expect(component.filters['question']).toBeUndefined();
  });

  /**
   * @description Delete all after a question.
   * @input deleteAll with the question accepted.
   * @output POST …/results/delete {all: true}.
   */
  it('deletes all responses', async () => {
    await create();
    // with a filter the question still names all 4 and says the filter does not apply (re-audit N1)
    component.filterByChoice(summary.questions[0], 11, 'Ano');
    expect(component.totalResponses).toBe(4);
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.deleteAll();
    const message = ctx.confirm.open.calls.mostRecent().args[1] as string;
    expect(message).toContain('surveys-results.delete_all_filtered_note');
    expect((ctx.dataHandler as any).post).not.toHaveBeenCalled();
    component.clearChoice();
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    (ctx.dataHandler as any).post.and.returnValue(of({ deleted_count: 4 }));
    await component.deleteAll();
    expect((ctx.dataHandler as any).post).toHaveBeenCalledWith('surveys/surveys/5/results/delete', { all: true });
  });

  /**
   * @description An account that only manages the surveys goes to the editor.
   * @input Permissions without surveys-results-view.
   * @output navigate to the editor; no summary request.
   */
  it('sends a manager without the results to the editor', async () => {
    await create(['surveys-manage']);
    expect(navigate).toHaveBeenCalledWith(['/admin/surveys/surveys', 5], { replaceUrl: true });
    expect((ctx.dataHandler as any).getQuietly).not.toHaveBeenCalledWith(jasmine.stringMatching('/results/summary'));
  });
});
