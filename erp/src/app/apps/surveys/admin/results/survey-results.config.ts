/**
 * @file survey-results.config.ts
 * @path src/app/apps/surveys/admin/results/survey-results.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of the results of a survey: the toolbar (filters, the export of the
 *   table, the graph report, the CSV of the server, delete all), the row button (delete a response),
 *   the columns of the table (one per question `a_<id>`, the title shortened), the columns of the
 *   export and the graph report (choices / scale / language count, a number averaged), the filters
 *   (SurveyResultController::filterFields() of the API) and the display values of a row.
 * @dependencies AdminLocalizationService, surveys.models.ts.
 */

import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { SurveyQuestion, hasChoices, pickText } from '../surveys.models';

const SECTION = 'surveys-results';

/** Longest header of a question column (characters). */
export const HEADER_MAX = 48;

/**
 * @description Toolbar of the responses.
 * @param i18n Texts of the administration.
 * @param canDelete Whether the user deletes responses.
 */
export function createResultToolbarButtons(i18n: AdminLocalizationService, canDelete: boolean): Core.Button[] {
  return [
    { action: 'toggleFilters', label: i18n.getValue(`${SECTION}.toolbar_filters`), icon: '', class: 'btn-filter', isActive: false },
    { action: 'openGraphBuilder', label: i18n.getValue(`${SECTION}.toolbar_reports`), icon: '', class: 'btn-neutral', showIf: true },
    { action: 'exportActiveTable', label: i18n.getValue(`${SECTION}.toolbar_export`), icon: '', class: 'btn-export', showIf: true },
    { action: 'downloadCsv', label: i18n.getValue(`${SECTION}.toolbar_csv`), icon: '', class: 'btn-export', showIf: true },
    { action: 'downloadCsvSplit', label: i18n.getValue(`${SECTION}.toolbar_csv_split`), icon: '', class: 'btn-export', showIf: true },
    { action: 'deleteAll', label: i18n.getValue(`${SECTION}.toolbar_delete_all`), icon: '', class: 'btn-danger', showIf: canDelete },
  ];
}

/**
 * @description Row button: delete the response (also "Smazat vybrané").
 * @param i18n Texts of the administration.
 */
export function createResultTableButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_delete`), isActive: true, type: 'delete_button', action: 'delete', permission: 'surveys-results-delete', icon: 'delete' },
  ];
}

/**
 * @description A header shortened to HEADER_MAX characters.
 * @param text The title of the question.
 */
export function shortHeader(text: string): string {
  return text.length > HEADER_MAX ? `${text.slice(0, HEADER_MAX - 1).trimEnd()}…` : text;
}

/**
 * @description Columns of the table: the time, then one per question (the first one primary on
 *   the phone), the language and the seconds.
 * @param i18n Texts of the administration.
 * @param questions Questions of the survey in their order.
 * @param lang Language of the titles.
 */
export function createResultColumns(i18n: AdminLocalizationService, questions: SurveyQuestion[], lang: string): Core.ColumnDefinition[] {
  return [
    { key: 'created_at', header: i18n.getValue(`${SECTION}.col_time`), type: 'date', format: 'short', primary: !questions.length },
    ...questions.map((question, index) => ({
      key: `a_${question.id}`, header: shortHeader(pickText(question.title_i18n, lang)), type: 'text', primary: index === 0,
    } as Core.ColumnDefinition)),
    { key: 'lang_label', header: i18n.getValue(`${SECTION}.col_lang`), type: 'text', width: 'fit' },
    { key: 'duration_label', header: i18n.getValue(`${SECTION}.col_duration`), type: 'text', width: 'fit' },
  ];
}

/**
 * @description Columns of the export and of the graph report: the choices, the scale and the
 *   language counted (the possible values = the labels of the choices / the steps of the scale),
 *   a number averaged.
 * @param i18n Texts of the administration.
 * @param questions Questions of the survey.
 * @param lang Language of the texts.
 */
export function createResultDetailsColumns(i18n: AdminLocalizationService, questions: SurveyQuestion[], lang: string): Core.ItemDetailsColumns[] {
  const column = (key: string, displayName: string, extra: Partial<Core.ItemDetailsColumns> = {}): Core.ItemDetailsColumns =>
    ({ key, displayName, type: 'text', ...extra } as Core.ItemDetailsColumns);
  return [
    column('id', i18n.getValue(`${SECTION}.col_id`)),
    column('created_at', i18n.getValue(`${SECTION}.col_time`), { type: 'date', format: 'medium' } as Partial<Core.ItemDetailsColumns>),
    ...questions.map(question => {
      const title = pickText(question.title_i18n, lang);
      if (question.type === 'single' || question.type === 'select') {
        return column(`a_${question.id}`, title, { chartable: true, chartAggregation: 'count', chartPossibleValues: question.options.map(option => pickText(option.label_i18n, lang)) });
      }
      if (question.type === 'scale') {
        const steps: string[] = [];
        for (let value = question.scale_min ?? 1; value <= (question.scale_max ?? 5); value++) steps.push(String(value));
        return column(`a_${question.id}`, title, { chartable: true, chartAggregation: 'count', chartPossibleValues: steps });
      }
      if (question.type === 'number') return column(`a_${question.id}`, title, { chartable: true, chartAggregation: 'avg' });
      if (hasChoices(question.type)) return column(`a_${question.id}`, title, { chartable: true, chartAggregation: 'count' });
      return column(`a_${question.id}`, title);
    }),
    column('lang', i18n.getValue(`${SECTION}.col_lang`), { chartable: true, chartAggregation: 'count' }),
    column('duration_seconds', i18n.getValue(`${SECTION}.col_duration_seconds`)),
  ];
}

/**
 * @description Fields of the filter builder (the API: id, created_at, lang, duration_seconds); the
 *   language as a choice of the languages of the surveys. The answers of the questions are no
 *   field of the builder (no sorting by them, UX audit C1) - a bar of the summary filters them.
 * @param i18n Texts of the administration.
 * @param languages Language codes of the surveys.
 */
export function createResultFilterColumns(i18n: AdminLocalizationService, languages: string[] = ['cz', 'en']): Core.FilterColumns[] {
  return [
    { key: 'created_at', header: i18n.getValue(`${SECTION}.col_time`), type: 'date', placeholder: '', canSort: true },
    { key: 'lang', header: i18n.getValue(`${SECTION}.col_lang`), type: 'select', options: languages.map(code => ({ value: code, label: code.toUpperCase() })), placeholder: '', canSort: true },
    { key: 'duration_seconds', header: i18n.getValue(`${SECTION}.col_duration_seconds`), type: 'number', placeholder: '', canSort: true },
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'number', placeholder: '', canSort: true },
  ];
}

/**
 * @description Display values of a row: the language in capitals, the time as "2 min 5 s".
 * @param row Row of the API.
 */
export function withResponseLabels<T extends { lang?: string | null; duration_seconds?: number | null }>(row: T): T & { lang_label: string; duration_label: string } {
  const seconds = row.duration_seconds;
  let duration = '';
  if (typeof seconds === 'number' && seconds >= 0) {
    const minutes = Math.floor(seconds / 60);
    duration = minutes ? `${minutes} min ${seconds % 60} s` : `${seconds} s`;
  }
  return { ...row, lang_label: (row.lang ?? '').toUpperCase(), duration_label: duration };
}

/**
 * @description A share in per cent (0 for an empty base).
 * @param count The count.
 * @param total The base.
 */
export function percentOf(count: number, total: number): number {
  return total > 0 ? Math.round((count / total) * 100) : 0;
}
