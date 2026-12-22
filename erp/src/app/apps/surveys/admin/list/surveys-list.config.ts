/**
 * @file surveys-list.config.ts
 * @path src/app/apps/surveys/admin/list/surveys-list.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of the page Dotazníky (/admin/surveys/surveys): the row buttons (the
 *   editor, the results - also of a draft, delete - hidden for an open survey with responses, also
 *   several selected at once), the toolbar, the form of a new
 *   survey (its Czech title only - the rest is set in the editor), the columns, the values of the
 *   export, the filters (SurveyController::filterFields() of the API) and the display values of a
 *   row (the effective state - a published survey past its closing date is closed, visibility).
 * @dependencies AdminLocalizationService, SURVEY_TONES, authorshipColumns / authorshipFilterColumns.
 */

import * as Core from '../../../../shared/imports/core-providers';
import type { BadgeTones } from '../../../../admin/components/builders/badge-tones';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { authorshipColumns, authorshipFilterColumns } from '../../../../admin/components/record-history/record-history';
import { Survey, pickText } from '../surveys.models';

const SECTION = 'surveys-list';

/** Colours of the states: a draft grey, published green, closed amber. */
export const SURVEY_TONES: BadgeTones = { draft: 'neutral', published: 'success', closed: 'warning' };

/**
 * @description Row buttons: the editor (also the read-only questions of a published survey), the
 *   results (with their permission) and the deletion (also "Smazat vybrané").
 * @param i18n Texts of the administration.
 */
export function createSurveyButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_open`), isActive: true, type: 'neutral_button', action: 'generate_form', icon: 'edit' },
    {
      display_name: '', header_name: i18n.getValue(`${SECTION}.btn_results`), isActive: true, type: 'info_button', action: 'details', icon: 'chart',
      permission: 'surveys-results-view',
    },
    // an open survey with responses is deleted only after closing (the API refuses it - re-audit N4)
    {
      display_name: '', header_name: i18n.getValue(`${SECTION}.btn_delete`), isActive: true, type: 'delete_button', action: 'delete', permission: 'surveys-manage', icon: 'delete',
      visibleWhen: (row: Survey) => !isProtected(row),
    },
  ];
}

/**
 * @description Whether a survey cannot be deleted now: open (published, before its closing date)
 *   with responses (SurveyController::isProtected of the API).
 * @param row Row of the table.
 */
export function isProtected(row: Pick<Survey, 'effective_status' | 'responses_count'>): boolean {
  return row.effective_status === 'published' && (row.responses_count ?? 0) > 0;
}

/**
 * @description Toolbar: a new survey (managers), the filters and the export.
 * @param i18n Texts of the administration.
 * @param canManage Whether the user manages the surveys.
 */
export function createSurveyToolbarButtons(i18n: AdminLocalizationService, canManage: boolean): Core.Button[] {
  return [
    { action: 'create', label: i18n.getValue(`${SECTION}.toolbar_create`), icon: '', class: 'btn-primary', showIf: canManage },
    { action: 'toggleFilters', label: i18n.getValue(`${SECTION}.toolbar_filters`), icon: '', class: 'btn-filter', isActive: false },
    { action: 'exportActiveTable', label: i18n.getValue(`${SECTION}.toolbar_export`), icon: '', class: 'btn-export', showIf: true },
  ];
}

/**
 * @description Form of a new survey: its Czech title (the questions in the editor).
 * @param i18n Texts of the administration.
 */
export function createSurveyFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  return [
    {
      column_name: 'title', label: i18n.getValue(`${SECTION}.field_title`), placeholder: i18n.getValue(`${SECTION}.field_title_placeholder`),
      type: 'text', required: true, max: 200, errorMessage: i18n.getValue(`${SECTION}.field_title_error`),
      hint: i18n.getValue(`${SECTION}.field_title_hint`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
  ];
}

/**
 * @description Columns of the list.
 * @param i18n Texts of the administration.
 */
export function createSurveyColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'title_label', header: i18n.getValue(`${SECTION}.col_title`), type: 'text', primary: true },
    { key: 'status_label', header: i18n.getValue(`${SECTION}.col_status`), type: 'text', tones: SURVEY_TONES, toneKey: 'effective_status' },
    { key: 'visibility_label', header: i18n.getValue(`${SECTION}.col_visibility`), type: 'text' },
    { key: 'questions_count', header: i18n.getValue(`${SECTION}.col_questions`), type: 'number', width: 'fit' },
    { key: 'responses_count', header: i18n.getValue(`${SECTION}.col_responses`), type: 'number', width: 'fit', mobile: 'meta' },
    { key: 'closes_at', header: i18n.getValue(`${SECTION}.col_closes_at`), type: 'date', format: 'short' },
    ...authorshipColumns(i18n),
  ];
}

/**
 * @description Values of the export of the list (the export takes the columns of the detail).
 * @param i18n Texts of the administration.
 */
export function createSurveyDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  const column = (key: string, label: string, type = 'text'): Core.ItemDetailsColumns => ({ key, displayName: i18n.getValue(`${SECTION}.${label}`), type } as Core.ItemDetailsColumns);
  return [
    column('id', 'col_id'),
    column('title', 'col_title'),
    column('slug', 'col_slug'),
    column('status_label', 'col_status'),
    column('visibility_label', 'col_visibility'),
    column('questions_count', 'col_questions'),
    column('responses_count', 'col_responses'),
    column('public_url', 'col_public_url'),
    { key: 'closes_at', displayName: i18n.getValue(`${SECTION}.col_closes_at`), type: 'date', format: 'medium' } as Core.ItemDetailsColumns,
    { key: 'published_at', displayName: i18n.getValue(`${SECTION}.col_published_at`), type: 'date', format: 'medium' } as Core.ItemDetailsColumns,
    { key: 'created_at', displayName: i18n.getValue(`${SECTION}.col_created`), type: 'date', format: 'medium' } as Core.ItemDetailsColumns,
  ];
}

/**
 * @description Fields of the filter builder.
 * @param i18n Texts of the administration.
 */
export function createSurveyFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  const option = (prefix: string, value: string) => ({ value, label: i18n.getValue(`${SECTION}.${prefix}_${value}`) });
  return [
    { key: 'title', header: i18n.getValue(`${SECTION}.col_title`), type: 'text', placeholder: '', canSort: true },
    { key: 'status', header: i18n.getValue(`${SECTION}.col_status`), type: 'select', options: ['draft', 'published', 'closed'].map(v => option('status', v)), placeholder: '', canSort: true },
    { key: 'visibility', header: i18n.getValue(`${SECTION}.col_visibility`), type: 'select', options: ['public', 'link'].map(v => option('visibility', v)), placeholder: '', canSort: true },
    { key: 'closes_at', header: i18n.getValue(`${SECTION}.col_closes_at`), type: 'date', placeholder: '', canSort: true },
    { key: 'created_at', header: i18n.getValue(`${SECTION}.col_created`), type: 'date', placeholder: '', canSort: true },
    ...authorshipFilterColumns(i18n),
  ];
}

/**
 * @description Display values of a row: the title in the language of the administration (Czech
 *   where missing - the same name as the editor and the results, re-audit 3 T4), the effective
 *   state and the visibility.
 * @param survey Survey of the API.
 * @param i18n Texts of the administration.
 */
export function withSurveyLabels<T extends Partial<Survey>>(survey: T, i18n: AdminLocalizationService): T & { title_label: string; status_label: string; visibility_label: string } {
  return {
    ...survey,
    title_label: pickText(survey.title_i18n, i18n.getCurrentLanguage()) || survey.title || '',
    status_label: i18n.getValue(`${SECTION}.status_${survey.effective_status ?? survey.status}`),
    visibility_label: i18n.getValue(`${SECTION}.visibility_${survey.visibility}`),
  };
}
