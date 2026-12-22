/**
 * @file survey-form.component.spec.ts
 * @path src/app/apps/surveys/public/form/survey-form.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the form of a survey: clearing a non-required choice, "Other…" chosen
 *   by typing and unchosen when its text is emptied, the counter of a long text near its limit, the
 *   hint of a range and a move inside a frame telling the parent page (UX audit 2026-12-22 A4,
 *   A10, A12-A14).
 * @dependencies SurveyFormComponent, SURVEY_EMBEDDED, embed-height.ts.
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { SurveyFormComponent } from './survey-form.component';
import { SURVEY_EMBEDDED } from '../surveys-public.service';
import { PublicSurvey, PublicSurveyQuestion } from '../surveys-public.models';

describe('SurveyFormComponent', () => {
  const question = (id: number, type: PublicSurveyQuestion['type'], extra: Partial<PublicSurveyQuestion> = {}): PublicSurveyQuestion => ({
    id, type, required: false, allow_other: false, title: `Q${id}`, help: '', scale: null, options: [], ...extra,
  });
  const SURVEY: PublicSurvey = {
    closed: false, slug: 's', lang: 'cz', title: 'S',
    sections: [
      { id: 10, title: 'A', description: '', next: null, questions: [
        question(1, 'single', { allow_other: true, options: [{ id: 5, label: 'Ano', go_to: null }] }),
        question(2, 'multiple', { allow_other: true, options: [{ id: 7, label: 'E-shop', go_to: null }] }),
        question(3, 'long_text'),
        question(4, 'number', { range: { min: '1', max: '50' } }),
        question(5, 'email'),
      ] },
      { id: 11, title: 'B', description: '', next: null, questions: [question(6, 'short_text')] },
    ],
  };
  const TEXTS = { range_between: 'Od {min} do {max}', range_min: 'Nejméně {min}', range_max: 'Nejvýše {max}', clear_choice: 'Zrušit výběr', next: 'Další', submit: 'Odeslat' };

  let fixture: ComponentFixture<SurveyFormComponent>;
  let component: SurveyFormComponent;
  const [single, multiple, long, number] = SURVEY.sections![0].questions;

  function setup(embedded = false): void {
    TestBed.configureTestingModule({
      imports: [SurveyFormComponent],
      providers: [provideRouter([]), { provide: SURVEY_EMBEDDED, useValue: embedded }],
    });
    fixture = TestBed.createComponent(SurveyFormComponent);
    component = fixture.componentInstance;
    component.survey = SURVEY;
    component.texts = TEXTS;
    component.preview = true;
    fixture.detectChanges();
  }

  afterEach(() => sessionStorage.clear());

  /**
   * @description A non-required single choice can be cleared; a required one cannot.
   * @input "Ano"; clear().
   * @output canClear true → null answer; a required question never offers it.
   */
  it('clears a non-required choice', () => {
    setup();
    component.set(single, 5);
    expect(component.canClear(single)).toBeTrue();
    component.clear(single);
    expect(component.isChecked(single, 5)).toBeFalse();
    expect(component.canClear({ ...single, required: true })).toBeFalse();
  });

  /**
   * @description "Other…" chosen by typing its text is unchosen when the text is emptied; one
   *   ticked by hand stays.
   * @input Typing and clearing the text of a radio and of a checkbox; ticking by hand first.
   * @output chosen → unchosen; ticked by hand → still ticked.
   */
  it('unchooses "Other…" chosen by typing when its text is emptied', () => {
    setup();
    component.setOther(single, 'Vlastní');
    expect(component.isChecked(single, 'other')).toBeTrue();
    component.setOther(single, '');
    expect(component.isChecked(single, 'other')).toBeFalse();
    component.setOther(multiple, 'x');
    component.setOther(multiple, ' ');
    expect(component.isChecked(multiple, 'other')).toBeFalse();
    component.toggle(multiple, 'other');
    component.setOther(multiple, 'y');
    component.setOther(multiple, '');
    expect(component.isChecked(multiple, 'other')).toBeTrue();
  });

  /**
   * @description "Other…" chosen by typing is remembered in the tab: after a reload an emptied
   *   text still unchooses it (re-audit N9).
   * @input storageKey; typing "x"; a new form (the reload); emptying the text.
   * @output "Other…" unchosen.
   */
  it('remembers "Other…" chosen by typing after a reload', () => {
    setup();
    component.storageKey = 'slug:s';
    component.setOther(single, 'x');
    TestBed.resetTestingModule();
    setup();
    component.storageKey = 'slug:s';
    component.ngOnChanges({ storageKey: { currentValue: 'slug:s', previousValue: null, firstChange: false, isFirstChange: () => false } } as any);
    expect(component.isChecked(single, 'other')).toBeTrue();
    component.setOther(single, '');
    expect(component.isChecked(single, 'other')).toBeFalse();
  });

  /**
   * @description The counter of a long text from 80 % of its limit; the hint of a range.
   * @input 100 and 4000 characters; the range 1-50.
   * @output '' and "4000 / 5000"; "Od 1 do 50".
   */
  it('shows the counter and the range', () => {
    setup();
    component.set(long, 'a'.repeat(100));
    expect(component.counter(long)).toBe('');
    component.set(long, 'a'.repeat(4000));
    expect(component.counter(long)).toBe('4000 / 5000');
    expect(component.rangeHint(number)).toBe('Od 1 do 50');
    expect(component.rangeHint(long)).toBe('');
  });

  /**
   * @description Inside a frame a move to the next part tells the parent page (it scrolls to the frame).
   * @input embedded; next().
   * @output a postMessage to the parent window.
   */
  it('tells the parent page about a move inside a frame', fakeAsync(() => {
    setup(true);
    const post = spyOn(window.parent, 'postMessage');
    component.next();
    tick();
    expect(component.current).toBe(1);
    expect(post).toHaveBeenCalled();
  }));

  /**
   * @description An e-mail is never kept in the tab - the other answers are (security audit
   *   2026-12-22 S6).
   * @input storageKey; an e-mail and a long text.
   * @output sessionStorage has the text, not the e-mail.
   */
  it('keeps no e-mail in the tab', () => {
    setup();
    component.storageKey = 'slug:s';
    component.set(SURVEY.sections![0].questions[4], 'jana@example.com');
    component.set(long, 'Text');
    const kept = sessionStorage.getItem('jsw-survey:slug:s') ?? '';
    expect(kept).toContain('Text');
    expect(kept).not.toContain('jana@example.com');
  });
});
