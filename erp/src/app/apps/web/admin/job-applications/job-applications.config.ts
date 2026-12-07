/**
 * @file job-applications.config.ts
 * @path src/app/apps/web/admin/job-applications/job-applications.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Configuration (buttons, form fields, table / filter / detail columns) of the Job
 * Applications (recruitment) management page.
 * @note No "create" button and no `handleCreateFormOpened` - applications come only from the
 * public form.
 */
import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { mapLabeledOptions } from '../../../../admin/components/builders/labeled-options';
import { BadgeTones } from '../../../../admin/components/builders/badge-tones';
import { LegalVersionSummary, consentProofText } from '../../../../admin/shared-date/consent-proof';
import { authorshipColumns, authorshipFilterColumns } from '../../../../admin/components/record-history/record-history';

const SECTION = 'job-applications';

export const JOB_APPLICATION_STATE_VALUES: string[] = ['new', 'interview', 'selected', 'rejected', 'pool'];

/** Tones of the applicant states (coloured labels of the table, badge-tones.ts). */
export const JOB_APPLICATION_STATE_TONES: BadgeTones = {
  new: 'info',
  interview: 'warning',
  selected: 'success',
  rejected: 'neutral',
  pool: 'neutral',
};

const STATE_LABEL_KEYS: Record<string, string> = {
  new: 'state_new',
  interview: 'state_interview',
  selected: 'state_selected',
  rejected: 'state_rejected',
  pool: 'state_pool',
};

export function createJobApplicationButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_details`), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_edit`), isActive: true, type: 'neutral_button', action: 'edit', permission: 'web-job-applications-update', icon: 'edit' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_delete`), isActive: true, type: 'delete_button', action: 'delete', permission: 'web-job-applications-delete', icon: 'delete' },
  ];
}

export function createJobApplicationToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: i18n.getValue(`${SECTION}.toolbar_filters`), icon: '', class: 'btn-filter', isActive: false },
    { action: 'exportActiveTable', label: i18n.getValue(`${SECTION}.toolbar_export_data`), icon: '', class: 'btn-export', showIf: true },
    { action: 'openGraphBuilder', label: i18n.getValue(`${SECTION}.toolbar_generate_reports`), icon: '', class: 'btn-neutral', showIf: true, permission: 'web-job-applications-view' },
    { action: 'toggleTable', label: i18n.getValue(`${SECTION}.toolbar_show_trash`), icon: '', class: 'btn-trash', permission: 'view-deleted' },
  ];
}

export function createJobApplicationFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  return [
    {
      column_name: 'state',
      label: i18n.getValue(`${SECTION}.field_state_label`),
      type: 'select',
      options: mapLabeledOptions(SECTION, JOB_APPLICATION_STATE_VALUES, STATE_LABEL_KEYS, i18n),
      required: true,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'internal_note',
      label: i18n.getValue(`${SECTION}.field_internal_note_label`),
      placeholder: i18n.getValue(`${SECTION}.field_internal_note_placeholder`),
      type: 'textarea',
      required: false,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'first_name',
      label: i18n.getValue(`${SECTION}.field_first_name_label`),
      type: 'text',
      editable: false, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'last_name',
      label: i18n.getValue(`${SECTION}.field_last_name_label`),
      type: 'text',
      editable: false, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'position_name',
      label: i18n.getValue(`${SECTION}.field_position_label`),
      type: 'text',
      editable: false, show_in_edit: true, show_in_create: false,
    },
  ];
}

export function createJobApplicationColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    { key: 'full_name', header: i18n.getValue(`${SECTION}.col_applicant`), type: 'text' },
    { key: 'position_name', header: i18n.getValue(`${SECTION}.col_position`), type: 'text' },
    { key: 'state', header: i18n.getValue(`${SECTION}.col_state`), type: 'text', tones: JOB_APPLICATION_STATE_TONES },
    { key: 'created_at', header: i18n.getValue(`${SECTION}.col_received`), type: 'date', format: 'short' },
    // who created / changed the record last (issue #82)
    ...authorshipColumns(i18n),
  ];
}

export function createJobApplicationTrashColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    { key: 'full_name', header: i18n.getValue(`${SECTION}.col_applicant`), type: 'text' },
    { key: 'position_name', header: i18n.getValue(`${SECTION}.col_position`), type: 'text' },
    { key: 'deleted_at', header: i18n.getValue(`${SECTION}.col_deleted`), type: 'date', format: 'short' },
  ];
}

export function createJobApplicationFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  // Fields of the filter builder (WebJobApplicationController::filterFields() of the API).
  return [
    { key: 'state', header: i18n.getValue(`${SECTION}.col_state`), type: 'select', options: mapLabeledOptions(SECTION, JOB_APPLICATION_STATE_VALUES, STATE_LABEL_KEYS, i18n), placeholder: i18n.getValue(`${SECTION}.filter_state_placeholder`), canSort: true },
    { key: 'position_name', header: i18n.getValue(`${SECTION}.col_position`), type: 'text', placeholder: i18n.getValue(`${SECTION}.filter_position_placeholder`), canSort: true },
    { key: 'last_name', header: i18n.getValue(`${SECTION}.filter_last_name_label`), type: 'text', placeholder: i18n.getValue(`${SECTION}.filter_last_name_placeholder`), canSort: true },
    { key: 'first_name', header: i18n.getValue(`${SECTION}.field_first_name_label`), type: 'text', placeholder: '', canSort: true },
    { key: 'email', header: i18n.getValue(`${SECTION}.details_email`), type: 'text', placeholder: '', canSort: true },
    { key: 'created_at', header: i18n.getValue(`${SECTION}.col_received`), type: 'date', placeholder: '', canSort: true },
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'number', placeholder: i18n.getValue(`${SECTION}.filter_id_placeholder`), canSort: true },
    // who created / changed the record last (issue #82)
    ...authorshipFilterColumns(i18n),
  ];
}

export function createJobApplicationDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'id', displayName: i18n.getValue(`${SECTION}.details_id`), type: 'text' },
    { key: 'full_name', displayName: i18n.getValue(`${SECTION}.details_full_name`), type: 'text' },
    { key: 'position_name', displayName: i18n.getValue(`${SECTION}.details_position`), type: 'text', chartable: true },
    { key: 'email', displayName: i18n.getValue(`${SECTION}.details_email`), type: 'text' },
    { key: 'phone', displayName: i18n.getValue(`${SECTION}.details_phone`), type: 'text' },
    { key: 'state', displayName: i18n.getValue(`${SECTION}.details_state`), type: 'text', chartable: true, chartPossibleValues: JOB_APPLICATION_STATE_VALUES },
    { key: 'message', displayName: i18n.getValue(`${SECTION}.details_message`), type: 'text' },
    { key: 'internal_note', displayName: i18n.getValue(`${SECTION}.details_internal_note`), type: 'text' },
    // Proof of the consent of the public form (VP-13): when + the privacy policy version.
    { key: 'consent_label', displayName: i18n.getValue(`${SECTION}.details_consent`), type: 'text' },
    { key: 'attachments', displayName: i18n.getValue(`${SECTION}.details_attachments`), type: 'files' },
    { key: 'created_at', displayName: i18n.getValue(`${SECTION}.details_created`), type: 'date', format: 'medium' },
  ];
}

/**
 * @description Display value of the consent kept with a record of the public form (VP-13):
 *   "30. 11. 2026 14:05 · version 3 (cz)", "not required" (created in the administration) or
 *   "not recorded" (older records).
 * @param record Record of the API.
 * @param i18n Admin translations.
 * @returns The record with `consent_label`.
 */
export function withConsentLabel<T extends { privacy_consent_at?: string | null; privacy_policy?: LegalVersionSummary | null; created_by_type?: string | null }>(record: T, i18n: AdminLocalizationService): T & { consent_label: string } {
  return { ...record, consent_label: consentProofText(record.privacy_consent_at, record.privacy_policy, i18n, 'shared.consent_version', 'shared.consent_not_recorded', record.created_by_type) };
}
