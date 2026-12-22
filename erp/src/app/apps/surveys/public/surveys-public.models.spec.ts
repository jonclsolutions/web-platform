/**
 * @file surveys-public.models.spec.ts
 * @path src/app/apps/surveys/public/surveys-public.models.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the helpers of the public survey form: the path along the jumps, the
 *   check of every type of answer, the body of a response (only the answers of the path) and the
 *   keys of the errors of the API, the range of a number / date, the plural forms, the answers kept
 *   in the tab and whether the path branches.
 * @dependencies surveys-public.models.ts.
 */

import { HttpErrorResponse } from '@angular/common/http';
import {
  PublicSurveyQuestion, PublicSurveySection, answerProblem, clearProgress, fitProgress, isLinear, loadProgress, nextIndex, pathOf, pluralText,
  responseBody, saveProgress, serverProblems, surveyErrorKey,
} from './surveys-public.models';

describe('surveys-public.models', () => {
  const q = (id: number, type: PublicSurveyQuestion['type'], extra: Partial<PublicSurveyQuestion> = {}): PublicSurveyQuestion => ({
    id, type, required: false, allow_other: false, title: `Q${id}`, help: '', scale: null, options: [], ...extra,
  });
  /** A: single (Ano → on, Ne → end); B: text; C: number (B continues to C). */
  const sections: PublicSurveySection[] = [
    { id: 10, title: 'A', description: '', next: null, questions: [q(1, 'single', { required: true, options: [{ id: 5, label: 'Ano', go_to: null }, { id: 6, label: 'Ne', go_to: 'end' }] })] },
    { id: 11, title: 'B', description: '', next: null, questions: [q(2, 'short_text', { required: true })] },
    { id: 12, title: 'C', description: '', next: 'end', questions: [q(3, 'number')] },
  ];

  /**
   * @description The path: "Ne" ends after A, "Ano" goes through all; a jump back is never taken.
   * @input Answers "Ne" / "Ano"; a section continuing to an earlier one.
   * @output [0] / [0, 1, 2]; the next of the backward section is the following one.
   */
  it('follows the jumps forward only', () => {
    expect(pathOf(sections, { values: { 1: 6 }, other: {} })).toEqual([0]);
    expect(pathOf(sections, { values: { 1: 5 }, other: {} })).toEqual([0, 1, 2]);
    const back = sections.map(section => ({ ...section }));
    back[1].next = 10;
    expect(nextIndex(back, 1, { values: {}, other: {} })).toBe(2);
    expect(nextIndex(sections, 2, { values: {}, other: {} })).toBe(-1);
  });

  /**
   * @description Every type of answer is checked like the API.
   * @input Missing required, a long text, a bad e-mail / number / date, a scale out of range,
   *   "Other…" without its text, valid answers.
   * @output The keys; null for the valid ones.
   */
  it('checks the answers', () => {
    expect(answerProblem(q(1, 'short_text', { required: true }), ' ', undefined)).toBe('required');
    expect(answerProblem(q(1, 'short_text'), 'x'.repeat(501), undefined)).toBe('too_long');
    expect(answerProblem(q(1, 'email'), 'ne-email', undefined)).toBe('email');
    expect(answerProblem(q(1, 'email'), 'jana@example.com', undefined)).toBeNull();
    expect(answerProblem(q(1, 'number'), 'deset', undefined)).toBe('number');
    expect(answerProblem(q(1, 'number'), '1 250,5', undefined)).toBeNull();
    expect(answerProblem(q(1, 'date'), '2026-13-01', undefined)).toBe('date');
    expect(answerProblem(q(1, 'scale', { scale: { min: 1, max: 5, min_label: '', max_label: '' } }), 6, undefined)).toBe('invalid');
    expect(answerProblem(q(1, 'multiple', { allow_other: true }), ['other'], ' ')).toBe('other_required');
    expect(answerProblem(q(1, 'multiple', { allow_other: true }), [5, 'other'], 'Vlastní')).toBeNull();
    expect(answerProblem(q(1, 'short_text'), '', undefined)).toBeNull();
  });

  /**
   * @description The body: only the answers of the path, the number with a dot, "Other…" texts.
   * @input "Ne" with answers of B and C; "Ano" with B, C '1,5'.
   * @output {1: 6}; {1: 5, 2: 'ok', 3: '1.5'}.
   */
  it('builds the body of the path', () => {
    expect(responseBody(sections, { values: { 1: 6, 2: 'x', 3: '2' }, other: {} })).toEqual({ answers: { 1: 6 }, other: {} });
    expect(responseBody(sections, { values: { 1: 5, 2: ' ok ', 3: '1,5' }, other: {} })).toEqual({ answers: { 1: 5, 2: 'ok', 3: '1.5' }, other: {} });
  });

  /**
   * @description The keys of the errors of the API and the problems of the answers.
   * @input 409 SURVEY_CLOSED, 429, 0, 422 with errors, 422 captcha, 500.
   * @output closed, too_many_requests, network, check_fields with {2: 'required'}, captcha, generic.
   */
  it('reads the errors of the API', () => {
    const error = (status: number, body: unknown) => new HttpErrorResponse({ status, error: body });
    expect(surveyErrorKey(error(409, { error_code: 'SURVEY_CLOSED' }))).toBe('closed');
    expect(surveyErrorKey(error(429, {}))).toBe('too_many_requests');
    expect(surveyErrorKey(error(0, null))).toBe('network');
    const invalid = error(422, { errors: { 'answers.2': ['required'], 'answers.3': ['weird'], other: ['x'] } });
    expect(surveyErrorKey(invalid)).toBe('check_fields');
    expect(serverProblems(invalid)).toEqual({ 2: 'required', 3: 'invalid' });
    expect(surveyErrorKey(error(422, { captcha_required: true }))).toBe('captcha');
    expect(surveyErrorKey(error(500, {}))).toBe('generic');
  });

  /**
   * @description The range of a number and a date question.
   * @input A number 1-50: 0, 12, "60,5"; a date from 2020-01-01: 2019-12-31, 2024-05-01.
   * @output out_of_range, null, out_of_range; out_of_range, null.
   */
  it('checks the range of a number and a date', () => {
    const number = q(4, 'number', { range: { min: '1', max: '50' } });
    expect(answerProblem(number, '0', '')).toBe('out_of_range');
    expect(answerProblem(number, '12', '')).toBeNull();
    expect(answerProblem(number, '60,5', '')).toBe('out_of_range');
    const date = q(5, 'date', { range: { min: '2020-01-01', max: null } });
    expect(answerProblem(date, '2019-12-31', '')).toBe('out_of_range');
    expect(answerProblem(date, '2024-05-01', '')).toBeNull();
  });

  /**
   * @description The plural forms of Czech and English.
   * @input questions_one / _few / _other; counts 1, 3, 8 in cz; 1, 2 in en.
   * @output "1 otázka", "3 otázky", "8 otázek"; "1 question", "2 questions".
   */
  it('picks the plural form', () => {
    const cz = { questions_one: '{count} otázka', questions_few: '{count} otázky', questions_other: '{count} otázek' };
    expect(pluralText(cz, 'questions', 1, 'cz')).toBe('1 otázka');
    expect(pluralText(cz, 'questions', 3, 'cz')).toBe('3 otázky');
    expect(pluralText(cz, 'questions', 8, 'cz')).toBe('8 otázek');
    const en = { questions_one: '{count} question', questions_other: '{count} questions' };
    expect(pluralText(en, 'questions', 1, 'en')).toBe('1 question');
    expect(pluralText(en, 'questions', 2, 'en')).toBe('2 questions');
  });

  /**
   * @description The answers kept in the tab, fitted to the survey as it is now.
   * @input Saved answers of 1 and 99 (gone), part 5 (gone); then cleared.
   * @output Only question 1, part 0 with no way back; then nothing.
   */
  it('keeps the answers in the tab and fits them', () => {
    saveProgress('slug:x', { values: { 1: 5, 99: 'x' }, other: { 99: 'y' }, current: 5, history: [0, 1] });
    const kept = loadProgress('slug:x')!;
    expect(fitProgress(sections, kept)).toEqual({ values: { 1: 5 }, other: {}, current: 0, history: [], auto: [] });
    saveProgress('slug:x', { values: { 2: 'B' }, other: {}, current: 1, history: [0, 2] });
    expect(fitProgress(sections, loadProgress('slug:x')!).history).toEqual([0]);
    clearProgress('slug:x');
    expect(loadProgress('slug:x')).toBeNull();
    expect(loadProgress(null)).toBeNull();
  });

  /**
   * @description Whether the path branches (only then the total of the parts is hidden).
   * @input The sections with a jump; the same without jumps and "after the section".
   * @output false; true.
   */
  it('tells a linear survey', () => {
    expect(isLinear(sections)).toBeFalse();
    const plain = sections.map(section => ({ ...section, next: null, questions: section.questions.map(question => ({ ...question, options: question.options.map(option => ({ ...option, go_to: null })) })) }));
    expect(isLinear(plain)).toBeTrue();
  });
});
