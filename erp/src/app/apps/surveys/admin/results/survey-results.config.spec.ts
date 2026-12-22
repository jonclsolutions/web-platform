/**
 * @file survey-results.config.spec.ts
 * @path src/app/apps/surveys/admin/results/survey-results.config.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the configuration of the results: a column per question, the
 *   chartable columns of the graph report, the display values of a row and the shares.
 * @dependencies survey-results.config.ts, createI18nStub.
 */

import { createI18nStub } from '../../../../../testing/admin-test-helpers';
import { SurveyQuestion } from '../surveys.models';
import { createResultColumns, createResultDetailsColumns, createResultToolbarButtons, percentOf, shortHeader, withResponseLabels } from './survey-results.config';

describe('survey-results.config', () => {
  const i18n = createI18nStub() as any;
  const question = (id: number, type: SurveyQuestion['type'], extra: Partial<SurveyQuestion> = {}): SurveyQuestion => ({
    id, type, is_required: false, allow_other: false, title_i18n: { cz: `Otázka ${id}` }, help_i18n: {}, scale_min: null, scale_max: null,
    scale_min_label_i18n: {}, scale_max_label_i18n: {}, options: [], ...extra,
  });
  const questions = [
    question(1, 'single', { options: [{ id: 5, label_i18n: { cz: 'Ano' }, go_to: null }, { id: 6, label_i18n: { cz: 'Ne' }, go_to: null }] }),
    question(2, 'scale', { scale_min: 0, scale_max: 3 }),
    question(3, 'number'),
    question(4, 'long_text', { title_i18n: { cz: 'x'.repeat(80) } }),
  ];

  /**
   * @description The table: the time, a column per question (the first primary), language, time.
   * @input Four questions.
   * @output keys in order; the long title shortened with an ellipsis.
   */
  it('builds a column per question', () => {
    const columns = createResultColumns(i18n, questions, 'cz');
    expect(columns.map(column => column.key)).toEqual(['created_at', 'a_1', 'a_2', 'a_3', 'a_4', 'lang_label', 'duration_label']);
    expect(columns[1].primary).toBeTrue();
    expect(columns[4].header.length).toBe(48);
    expect(shortHeader('krátký')).toBe('krátký');
  });

  /**
   * @description The graph report: a choice counted with its labels, a scale with its steps, a
   *   number averaged, a text not chartable.
   * @input The four questions.
   * @output chartable columns and their aggregations.
   */
  it('marks the chartable columns', () => {
    const details = createResultDetailsColumns(i18n, questions, 'cz') as any[];
    const byKey = Object.fromEntries(details.map(column => [column.key, column]));
    expect(byKey['a_1'].chartPossibleValues).toEqual(['Ano', 'Ne']);
    expect(byKey['a_2'].chartPossibleValues).toEqual(['0', '1', '2', '3']);
    expect(byKey['a_3'].chartAggregation).toBe('avg');
    expect(byKey['a_4'].chartable).toBeUndefined();
    expect(byKey['lang'].chartable).toBeTrue();
  });

  /**
   * @description Display values and shares; the toolbar hides "delete all" without the permission.
   * @input 125 seconds, 7 seconds, null; percentOf; the toolbar without delete.
   * @output "2 min 5 s", "7 s", ""; 33 / 0; no deleteAll shown.
   */
  it('formats a row and the shares', () => {
    expect(withResponseLabels({ lang: 'en', duration_seconds: 125 })).toEqual(jasmine.objectContaining({ lang_label: 'EN', duration_label: '2 min 5 s' }));
    expect(withResponseLabels({ lang: 'cz', duration_seconds: 7 }).duration_label).toBe('7 s');
    expect(withResponseLabels({ lang: null, duration_seconds: null }).duration_label).toBe('');
    expect([percentOf(1, 3), percentOf(1, 0)]).toEqual([33, 0]);
    expect(createResultToolbarButtons(i18n, false).find(button => button.action === 'deleteAll')?.showIf).toBeFalse();
  });
});
