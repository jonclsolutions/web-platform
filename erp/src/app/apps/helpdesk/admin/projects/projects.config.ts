/**
 * @file projects.config.ts
 * @path src/app/apps/helpdesk/admin/projects/projects.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of the page Projekty (/admin/helpdesk/projects): the row button, the
 *   toolbar, the columns, the values of the export, the filters
 *   (ProjectController::filterFields() of the API) and the display values of a row.
 * @dependencies AdminLocalizationService, authorshipColumns / authorshipFilterColumns.
 */

import * as Core from '../../../../shared/imports/core-providers';
import type { BadgeTones } from '../../../../admin/components/builders/badge-tones';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { authorshipColumns, authorshipFilterColumns } from '../../../../admin/components/record-history/record-history';
import { HelpdeskProject, PROJECT_TYPES } from '../helpdesk.models';

const SECTION = 'helpdesk-projects';

/** Colours of the states: open green, closed grey. */
export const PROJECT_TONES: BadgeTones = { open: 'success', closed: 'neutral' };

/**
 * @description Row button: the detail.
 * @param i18n Texts of the administration.
 */
export function createProjectButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_open`), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
  ];
}

/**
 * @description Toolbar: a new project (managers), the filters and the export.
 * @param i18n Texts of the administration.
 * @param canManage Whether the user manages the projects.
 */
export function createProjectToolbarButtons(i18n: AdminLocalizationService, canManage: boolean): Core.Button[] {
  return [
    { action: 'create', label: i18n.getValue(`${SECTION}.toolbar_create`), icon: '', class: 'btn-primary', showIf: canManage },
    { action: 'toggleFilters', label: i18n.getValue(`${SECTION}.toolbar_filters`), icon: '', class: 'btn-filter', isActive: false },
    { action: 'exportActiveTable', label: i18n.getValue(`${SECTION}.toolbar_export`), icon: '', class: 'btn-export', showIf: true },
  ];
}

/**
 * @description Columns of the list.
 * @param i18n Texts of the administration.
 */
export function createProjectColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'name', header: i18n.getValue(`${SECTION}.col_name`), type: 'text', primary: true },
    { key: 'client', header: i18n.getValue(`${SECTION}.col_client`), type: 'text' },
    { key: 'status_label', header: i18n.getValue(`${SECTION}.col_status`), type: 'text', tones: PROJECT_TONES, toneKey: 'status' },
    { key: 'type_label', header: i18n.getValue(`${SECTION}.col_type`), type: 'text' },
    { key: 'connection_label', header: i18n.getValue(`${SECTION}.col_connection`), type: 'text' },
    { key: 'contacts_count', header: i18n.getValue(`${SECTION}.col_contacts`), type: 'number', width: 'fit', mobile: 'meta' },
    ...authorshipColumns(i18n),
  ];
}

/**
 * @description Values of the export of the list (without the support code).
 * @param i18n Texts of the administration.
 */
export function createProjectDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  const column = (key: string, label: string, type = 'text'): Core.ItemDetailsColumns => ({ key, displayName: i18n.getValue(`${SECTION}.${label}`), type } as Core.ItemDetailsColumns);
  return [
    column('id', 'col_id'),
    column('name', 'col_name'),
    column('client', 'col_client'),
    column('type_label', 'col_type'),
    column('domain', 'col_domain'),
    column('status_label', 'col_status'),
    column('connection_label', 'col_connection'),
    column('contacts_count', 'col_contacts'),
    { key: 'created_at', displayName: i18n.getValue(`${SECTION}.col_created`), type: 'date', format: 'medium' } as Core.ItemDetailsColumns,
  ];
}

/**
 * @description Fields of the filter builder.
 * @param i18n Texts of the administration.
 */
export function createProjectFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  const options = (prefix: string, values: readonly string[]) => values.map(value => ({ value, label: i18n.getValue(`${SECTION}.${prefix}_${value}`) }));
  return [
    { key: 'name', header: i18n.getValue(`${SECTION}.col_name`), type: 'text', placeholder: '', canSort: true },
    { key: 'client', header: i18n.getValue(`${SECTION}.col_client`), type: 'text', placeholder: '', canSort: true },
    { key: 'domain', header: i18n.getValue(`${SECTION}.col_domain`), type: 'text', placeholder: '', canSort: true },
    { key: 'type', header: i18n.getValue(`${SECTION}.col_type`), type: 'select', options: options('type', PROJECT_TYPES), placeholder: '', canSort: true },
    { key: 'status', header: i18n.getValue(`${SECTION}.col_status`), type: 'select', options: options('status', ['open', 'closed']), placeholder: '', canSort: false },
    { key: 'connection', header: i18n.getValue(`${SECTION}.col_connection`), type: 'select', options: options('connection', ['button', 'code']), placeholder: '', canSort: false },
    { key: 'created_at', header: i18n.getValue(`${SECTION}.col_created`), type: 'date', placeholder: '', canSort: true },
    ...authorshipFilterColumns(i18n),
  ];
}

/**
 * @description Display values of a row: the state, the kind and the way of reporting.
 * @param project Project of the API.
 * @param i18n Texts of the administration.
 */
export function withProjectLabels<T extends Partial<HelpdeskProject>>(project: T, i18n: AdminLocalizationService): T & { status_label: string; type_label: string; connection_label: string } {
  return {
    ...project,
    status_label: i18n.getValue(`${SECTION}.status_${project.status}`),
    type_label: i18n.getValue(`${SECTION}.type_${project.type}`),
    connection_label: i18n.getValue(`${SECTION}.connection_${project.connection}`),
  };
}
