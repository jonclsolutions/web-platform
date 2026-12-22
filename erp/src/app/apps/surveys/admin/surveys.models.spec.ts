/**
 * @file surveys.models.spec.ts
 * @path src/app/apps/surveys/admin/surveys.models.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the helpers of JS Dotazníky: the editable copy and the payload of a
 *   save, the targets of the jumps (only forward) and their repair, the checks of a save / of
 *   publishing, the problems of the API, the texts missing in a language, the local date-time,
 *   the slug, moving / copying rows and changing the type of a question.
 * @dependencies surveys.models.ts.
 */

import {
  Survey, SurveyDraft, apiProblems, changeType, copyQuestion, draftProblems, fromLocalInput, jumpTargets, missingTexts,
  moveItem, newQuestion, newSection, pickText, pluralText, rangeProblem, rangeValue, repairJumps, sectionsPayload, slugOf, toDraft,
  toLocalInput, toPreviewSurvey,
} from './surveys.models';
import { isProtected, withSurveyLabels } from './list/surveys-list.config';

describe('surveys.models', () => {
  /** A survey of the API: section A (choice "Ne" → end), section B (a scale). */
  const survey = (): Survey => ({
    id: 3, title: 'Spokojenost', slug: 'spokojenost', status: 'draft', effective_status: 'draft', visibility: 'link', is_editable: true,
    title_i18n: { cz: 'Spokojenost', en: 'Satisfaction' }, description_i18n: {}, thank_you_i18n: { cz: 'Díky' },
    closes_at: null, published_at: null, closed_at: null, public_url: null,
    sections: [
      { id: 10, key: '10', title_i18n: { cz: 'Úvod' }, description_i18n: {}, next: null, questions: [
        { id: 20, type: 'single', is_required: true, allow_other: true, title_i18n: { cz: 'Web?' }, help_i18n: {}, scale_min: null, scale_max: null,
          scale_min_label_i18n: {}, scale_max_label_i18n: {}, options: [
            { id: 30, label_i18n: { cz: 'Ano' }, go_to: null }, { id: 31, label_i18n: { cz: 'Ne' }, go_to: 'end' }] },
      ] },
      { id: 11, key: '11', title_i18n: { cz: 'Detail' }, description_i18n: {}, next: 'end', questions: [
        { id: 21, type: 'scale', is_required: false, allow_other: false, title_i18n: { cz: 'Známka' }, help_i18n: {}, scale_min: 1, scale_max: 5,
          scale_min_label_i18n: { cz: 'Málo' }, scale_max_label_i18n: {}, options: [] },
      ] },
    ],
  });

  /**
   * @description The copy keeps the ids, keys and jumps; the payload sends the cleaned texts, the
   *   choices only for choice questions and the scale only for a scale.
   * @input The survey above; " Web? " with spaces; an empty English text.
   * @output keys '10' / '11'; go_to 'end'; payload texts trimmed, empty dropped; scale nulls on a choice.
   */
  it('copies a survey and builds the payload', () => {
    const draft = toDraft(survey(), '');
    expect(draft.sections.map(section => section.key)).toEqual(['10', '11']);
    expect(draft.sections[0].questions[0].options[1].goTo).toBe('end');
    draft.sections[0].questions[0].title = { cz: ' Web? ', en: ' ' };
    const payload = sectionsPayload(draft) as any[];
    expect(payload[0].questions[0]).toEqual(jasmine.objectContaining({
      id: 20, title_i18n: { cz: 'Web?' }, allow_other: true, scale_min: null, scale_max: null,
    }));
    expect(payload[0].questions[0].options[1]).toEqual({ id: 31, label_i18n: { cz: 'Ne' }, go_to: 'end' });
    expect(payload[1].questions[0]).toEqual(jasmine.objectContaining({ scale_min: 1, scale_max: 5, options: [] }));
    expect(toDraft({ ...survey(), sections: [] }, '').sections.length).toBe(1);
  });

  /**
   * @description A jump offers only the later sections and the end; after moving a section the
   *   jumps leading back are cleared.
   * @input Targets of section 0 and 1; swap the sections; repair.
   * @output ['11', 'end'] / ['end']; one jump cleared (B → end stays, A's "Ne" → end stays).
   */
  it('offers only forward jumps and repairs them', () => {
    const draft = toDraft(survey(), '');
    expect(jumpTargets(draft, 0, 'cz').map(target => target.value)).toEqual(['11', 'end']);
    expect(jumpTargets(draft, 1, 'cz').map(target => target.value)).toEqual(['end']);
    draft.sections[0].next = '11';
    moveItem(draft.sections, 0, 1);
    expect(repairJumps(draft)).toBe(1);
    expect(draft.sections[1].next).toBeNull();
    expect(draft.sections[1].questions[0].options[1].goTo).toBe('end');
  });

  /**
   * @description The checks: a save needs the Czech title and a valid slug; publishing needs the
   *   questions, their Czech texts, a choice, a rising scale and a future closing date.
   * @input A complete draft; then broken fields.
   * @output [] for the complete one; the codes with their positions for the broken one.
   */
  it('checks a save and a publication', () => {
    const draft = toDraft(survey(), '');
    expect(draftProblems(draft, true)).toEqual([]);
    draft.title = {};
    draft.slug = 'Špatná adresa';
    draft.closesAt = '2020-01-01T10:00';
    draft.sections[0].questions[0].options[0].label = { cz: '' };
    draft.sections[1].questions[0].title = {};
    draft.sections[1].questions[0].scaleMin = 5;
    expect(draftProblems(draft, false).map(problem => problem.code)).toEqual(['title', 'slug']);
    expect(draftProblems(draft, true)).toEqual([
      { code: 'title' }, { code: 'slug' }, { code: 'closes_at' },
      { code: 'option_label', section: 0, question: 0, option: 0 },
      { code: 'question_title', section: 1, question: 0 },
      { code: 'scale', section: 1, question: 0 },
    ]);
    const empty: SurveyDraft = { ...toDraft(survey(), ''), sections: [newSection()] };
    expect(draftProblems(empty, true).map(problem => problem.code)).toEqual(['no_questions']);
  });

  /**
   * @description The problems of the API become positions of the page (1-based → 0-based).
   * @input ['title', 'question_title:2.3', 1, 'scale:x'].
   * @output title; question_title at 1/2; scale without a position.
   */
  it('reads the problems of the API', () => {
    expect(apiProblems(['title', 'question_title:2.3', 1, 'scale:x'])).toEqual([
      { code: 'title' }, { code: 'question_title', section: 1, question: 2 }, { code: 'scale' },
    ]);
    expect(apiProblems(null)).toEqual([]);
  });

  /**
   * @description Missing texts: every filled Czech text without its translation; Czech counts
   *   only a missing title.
   * @input The survey; English has only the title.
   * @output cz 0; en 8 (thank you, 2 section titles, 2 questions, 2 choices, 1 scale label).
   */
  it('counts the texts missing in a language', () => {
    const draft = toDraft(survey(), '');
    expect(missingTexts(draft, 'cz')).toBe(0);
    expect(missingTexts(draft, 'en')).toBe(8);
    expect(pickText({ cz: 'Ano', en: ' ' }, 'en')).toBe('Ano');
  });

  /**
   * @description The local value of a date-time field and back; a slug of a title.
   * @input An ISO time; '' ; a Czech title.
   * @output The same moment back; null for ''; "spokojenost-zakazniku-2027".
   */
  it('converts the date-time and makes a slug', () => {
    const local = toLocalInput('2027-03-01T09:30:00Z');
    expect(fromLocalInput(local)).toBe('2027-03-01T09:30:00.000Z');
    expect(toLocalInput(null)).toBe('');
    expect(fromLocalInput('')).toBeNull();
    expect(slugOf('  Spokojenost zákazníků 2027! ')).toBe('spokojenost-zakazniku-2027');
  });

  /**
   * @description Rows: moving at the edges refuses; a copy is new (no ids) with the same texts;
   *   a changed type adds a choice / clears the jumps and "Other…".
   * @input Move [a, b]; copy a choice question; change it to multiple, then to a number.
   * @output false at the edge; copy without ids; jumps null; allowOther false for the number.
   */
  it('moves, copies and changes the type of rows', () => {
    const list = ['a', 'b'];
    expect(moveItem(list, 0, -1)).toBeFalse();
    expect(moveItem(list, 0, 1)).toBeTrue();
    expect(list).toEqual(['b', 'a']);

    const question = toDraft(survey(), '').sections[0].questions[0];
    const copy = copyQuestion(question);
    expect([copy.id, copy.options[0].id, copy.title['cz'], copy.options[1].goTo]).toEqual([null, null, 'Web?', 'end']);
    expect(copy.uid).not.toBe(question.uid);
    changeType(copy, 'multiple');
    expect(copy.options.every(option => option.goTo === null)).toBeTrue();
    changeType(copy, 'number');
    expect(copy.allowOther).toBeFalse();
    const text = newQuestion('short_text');
    changeType(text, 'select');
    expect(text.options.length).toBe(1);
  });

  /**
   * @description The range of a number / date question: stored like the API, checked, sent in the
   *   payload and the preview; never on another type.
   * @input A number "1,5"-"10"; "abc"; 10-1; a date range; a text question with a range.
   * @output "1.5"; a problem for "abc" and 10 > 1; the payload / preview range; null for a text.
   */
  it('handles the range of a number and a date', () => {
    expect(rangeValue('number', ' 1,5 ')).toBe('1.5');
    expect(rangeValue('number', 'abc')).toBeNull();
    expect(rangeValue('date', '2026-02-30')).toBeNull();
    const number = { ...newQuestion('number'), title: { cz: 'Kolik?' }, rangeMin: '1,5', rangeMax: '10' };
    expect(rangeProblem(number)).toBeFalse();
    expect(rangeProblem({ ...number, rangeMin: 'abc' })).toBeTrue();
    expect(rangeProblem({ ...number, rangeMin: '10', rangeMax: '1' })).toBeTrue();
    const draft: SurveyDraft = { ...toDraft(survey(), ''), sections: [{ ...newSection(), questions: [number, { ...newQuestion('short_text'), rangeMin: '5' }] }] };
    const payload = sectionsPayload(draft) as any[];
    expect(payload[0].questions[0].range_min).toBe('1.5');
    expect(payload[0].questions[1].range_min).toBeNull();
    expect(toPreviewSurvey(draft, 'cz', 'x').sections[0].questions[0].range).toEqual({ min: '1.5', max: '10' });
    expect(draftProblems({ ...draft, sections: [{ ...draft.sections[0], questions: [{ ...number, rangeMin: '20' }] }] }, true)
      .some(problem => problem.code === 'range')).toBeTrue();
  });

  /**
   * @description The plural form of the admin language.
   * @input Czech forms of "otázka" for 1, 3, 5; a missing form.
   * @output "1 otázka", "3 otázky", "5 otázek"; the _other form.
   */
  it('picks the plural form of a text', () => {
    const texts: Record<string, string> = { 'x.q_one': '{count} otázka', 'x.q_few': '{count} otázky', 'x.q_other': '{count} otázek', 'x.r_other': '{count} odpovědí od {name}' };
    const i18n = { getValue: (path: string) => texts[path] ?? path, findValue: (path: string) => texts[path] ?? null, getDateLocale: () => 'cs-CZ' };
    expect(pluralText(i18n, 'x.q', 1)).toBe('1 otázka');
    expect(pluralText(i18n, 'x.q', 3)).toBe('3 otázky');
    expect(pluralText(i18n, 'x.q', 5)).toBe('5 otázek');
    expect(pluralText(i18n, 'x.r', 2, { name: 'Jana' })).toBe('2 odpovědí od Jana');
  });

  /**
   * @description A change of the type clears the range (re-audit N2); an open survey with
   *   responses is protected from deleting (re-audit N4).
   * @input A number 50-10 changed to a date; rows published / closed with and without responses.
   * @output empty range; protected only published with responses.
   */
  it('clears the range on a type change and tells a protected survey', () => {
    const question = { ...newQuestion('number'), rangeMin: '50', rangeMax: '10' };
    changeType(question, 'date');
    expect([question.rangeMin, question.rangeMax]).toEqual(['', '']);
    expect(rangeProblem(question)).toBeFalse();
    expect(isProtected({ effective_status: 'published', responses_count: 3 })).toBeTrue();
    expect(isProtected({ effective_status: 'published', responses_count: 0 })).toBeFalse();
    expect(isProtected({ effective_status: 'closed', responses_count: 3 })).toBeFalse();
  });

  /**
   * @description The list names a survey in the language of the administration, Czech where it
   *   misses (the same name as the editor and the results - re-audit 3 T4).
   * @input title_i18n cz + en; the admin in English, then in German.
   * @output "Satisfaction"; "Spokojenost".
   */
  it('names a survey of the list in the admin language', () => {
    const i18n = (lang: string) => ({ getValue: (key: string) => key, getCurrentLanguage: () => lang }) as any;
    const row = { title: 'Spokojenost', title_i18n: { cz: 'Spokojenost', en: 'Satisfaction' }, status: 'draft', visibility: 'link' } as any;
    expect(withSurveyLabels(row, i18n('en')).title_label).toBe('Satisfaction');
    expect(withSurveyLabels(row, i18n('de')).title_label).toBe('Spokojenost');
  });
});
