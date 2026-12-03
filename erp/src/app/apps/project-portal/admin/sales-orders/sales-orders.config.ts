/**
 * @file sales-orders.config.ts
 * @path src/app/apps/project-portal/admin/sales-orders/sales-orders.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Configuration (buttons, form fields, table / filter / detail columns) of the
 * Sales Orders management page.
 * @note No "Add" button on purpose - orders come from the public order form of a Sales Lead
 *   (the API has no create route: the client's consents cannot be recorded by the team).
 * @note Audit 2026-11 (PP-11 / PP-17): what the client ordered (the description) is read-only, the
 *   team corrects the contact data, sets the salesman and keeps an internal note; the list shows
 *   the project of the order and filters the orders without one; an order without a lead has no
 *   salesman ("without a lead").
 */
import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { LegalVersionSummary, consentProofText } from '../../../../admin/shared-date/consent-proof';
import { authorshipColumns, authorshipFilterColumns } from '../../../../admin/components/record-history/record-history';

const SECTION = 'sales-orders';

/**
 * @description Row buttons of the order table; "Project" opens / creates the project of the order.
 * @param i18n Admin translations.
 * @returns Buttons in table order.
 */
export function createSalesOrderButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_details`), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_project`), isActive: true, type: 'neutral_button', action: 'generate_form', permission: 'project-portal-projects-create', icon: 'folder' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_edit`), isActive: true, type: 'neutral_button', action: 'edit', permission: 'project-portal-sales-orders-update', icon: 'edit' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_delete`), isActive: true, type: 'delete_button', action: 'delete', permission: 'project-portal-sales-orders-delete', icon: 'delete' },
  ];
}

export function createSalesOrderToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: i18n.getValue(`${SECTION}.toolbar_filters`), icon: '', class: 'btn-filter', isActive: false },
    { action: 'exportActiveTable', label: i18n.getValue(`${SECTION}.toolbar_export_data`), icon: '', class: 'btn-export', showIf: true },
    { action: 'openEmailTemplateEditor', label: i18n.getValue(`${SECTION}.toolbar_edit_email_template`), icon: '', class: 'btn-neutral', showIf: true, permission: 'project-portal-sales-orders-update' },
    { action: 'openGraphBuilder', label: i18n.getValue(`${SECTION}.toolbar_generate_reports`), icon: '', class: 'btn-neutral', showIf: true, permission: 'project-portal-sales-orders-view' },
    { action: 'toggleTable', label: i18n.getValue(`${SECTION}.toolbar_show_trash`), icon: '', class: 'btn-trash', permission: 'view-deleted' },
  ];
}

export function createSalesOrderFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  return [
    {
      column_name: 'client_name',
      label: i18n.getValue(`${SECTION}.field_client_name_label`),
      placeholder: i18n.getValue(`${SECTION}.field_client_name_placeholder`),
      type: 'text',
      required: true,
      errorMessage: i18n.getValue(`${SECTION}.field_client_name_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'ico',
      label: i18n.getValue(`${SECTION}.field_ico_label`),
      placeholder: i18n.getValue(`${SECTION}.field_ico_placeholder`),
      type: 'text',
      required: false,
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'client_email',
      label: i18n.getValue(`${SECTION}.field_email_label`),
      placeholder: i18n.getValue(`${SECTION}.field_email_placeholder`),
      type: 'email',
      required: true,
      pattern: '[^@]+@[^@]+\\.[^@]+',
      errorMessage: i18n.getValue(`${SECTION}.field_email_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'client_phone',
      label: i18n.getValue(`${SECTION}.field_phone_label`),
      placeholder: i18n.getValue(`${SECTION}.field_phone_placeholder`),
      type: 'tel',
      required: false,
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'client_address',
      label: i18n.getValue(`${SECTION}.field_address_label`),
      placeholder: i18n.getValue(`${SECTION}.field_address_placeholder`),
      type: 'text',
      required: false,
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'salesman_name',
      label: i18n.getValue(`${SECTION}.field_salesman_label`),
      placeholder: i18n.getValue(`${SECTION}.field_salesman_placeholder`),
      type: 'text',
      required: false,
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      // What the client ordered stays as sent (the API ignores a change).
      column_name: 'order_description',
      label: i18n.getValue(`${SECTION}.field_description_label`),
      type: 'textarea',
      required: false,
      hint: i18n.getValue(`${SECTION}.field_description_readonly_hint`),
      editable: false, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'internal_note',
      label: i18n.getValue(`${SECTION}.field_internal_note_label`),
      placeholder: i18n.getValue(`${SECTION}.field_internal_note_placeholder`),
      type: 'textarea',
      max: 5000,
      required: false,
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'attachments',
      label: i18n.getValue(`${SECTION}.field_attachments_label`),
      type: 'files',
      uploadProfile: 'sales_order',
      required: false,
      editable: true, show_in_edit: true, show_in_create: true,
    },
  ];
}

export function createSalesOrderColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    { key: 'client_name', header: i18n.getValue(`${SECTION}.col_client`), type: 'text' },
    { key: 'salesman_label', header: i18n.getValue(`${SECTION}.col_salesman`), type: 'text' },
    { key: 'ico', header: i18n.getValue(`${SECTION}.col_ico`), type: 'text', width: 'fit' },
    { key: 'project_label', header: i18n.getValue(`${SECTION}.col_project`), type: 'text', width: 'fit' },
    { key: 'created_at', header: i18n.getValue(`${SECTION}.col_created`), type: 'date', format: 'short' },
    // who created / changed the record last (issue #82)
    ...authorshipColumns(i18n),
  ];
}

export function createSalesOrderTrashColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    { key: 'client_name', header: i18n.getValue(`${SECTION}.col_client`), type: 'text' },
    { key: 'salesman_name', header: i18n.getValue(`${SECTION}.col_salesman`), type: 'text' },
    { key: 'deleted_at', header: i18n.getValue(`${SECTION}.col_deleted`), type: 'date', format: 'short' },
  ];
}

export function createSalesOrderFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  // Fields of the filter builder (SalesOrderController::filterFields() of the API); "without a
  // project" is a quick choice (the preset of the calendar link).
  return [
    { key: 'client_name', header: i18n.getValue(`${SECTION}.col_client`), type: 'text', placeholder: i18n.getValue(`${SECTION}.filter_client_placeholder`), canSort: true },
    { key: 'client_email', header: i18n.getValue(`${SECTION}.details_email`), type: 'text', placeholder: '', canSort: true },
    { key: 'ico', header: i18n.getValue(`${SECTION}.col_ico`), type: 'text', placeholder: i18n.getValue(`${SECTION}.filter_ico_placeholder`), canSort: true },
    { key: 'salesman_name', header: i18n.getValue(`${SECTION}.col_salesman`), type: 'text', placeholder: i18n.getValue(`${SECTION}.filter_salesman_placeholder`), canSort: true },
    { key: 'created_at', header: i18n.getValue(`${SECTION}.col_created`), type: 'date', placeholder: '', canSort: true },
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'number', placeholder: i18n.getValue(`${SECTION}.filter_id_placeholder`), canSort: true },
    { key: 'preset', quick: true, header: i18n.getValue(`${SECTION}.col_project`), type: 'select', options: [{ value: 'without_project', label: i18n.getValue(`${SECTION}.filter_without_project`) }], placeholder: i18n.getValue(`${SECTION}.filter_project_placeholder`), canSort: false },
    // who created / changed the record last (issue #82)
    ...authorshipFilterColumns(i18n),
  ];
}

/**
 * @description `data_processing_agreement` / `tos_agreement` keep `chartPossibleValues:
 * ['1','0']` - canonical (NOT translated) values for the GraphBuilderComponent bucketing, the
 * same logic as enum columns elsewhere (see the @note in user-request.config.ts). Boolean
 * columns get the Yes / No text in the table / detail through `shared.yes` / `shared.no`.
 */
export function createSalesOrderDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'id', displayName: i18n.getValue(`${SECTION}.details_id`), type: 'text' },
    { key: 'client_name', displayName: i18n.getValue(`${SECTION}.details_client`), type: 'text' },
    { key: 'ico', displayName: i18n.getValue(`${SECTION}.details_ico`), type: 'text' },
    { key: 'salesman_name', displayName: i18n.getValue(`${SECTION}.details_salesman`), type: 'text', chartable: true },
    { key: 'project_label', displayName: i18n.getValue(`${SECTION}.details_project`), type: 'text' },
    { key: 'client_email', displayName: i18n.getValue(`${SECTION}.details_email`), type: 'text' },
    { key: 'client_phone', displayName: i18n.getValue(`${SECTION}.details_phone`), type: 'text' },
    { key: 'client_address', displayName: i18n.getValue(`${SECTION}.details_address`), type: 'text' },
    { key: 'order_description', displayName: i18n.getValue(`${SECTION}.details_description`), type: 'lines' },
    { key: 'internal_note', displayName: i18n.getValue(`${SECTION}.details_internal_note`), type: 'lines' },
    { key: 'data_processing_agreement', displayName: i18n.getValue(`${SECTION}.details_gdpr_agreement`), type: 'boolean', chartable: true, chartPossibleValues: ['1', '0'] },
    { key: 'tos_agreement', displayName: i18n.getValue(`${SECTION}.details_tos_agreement`), type: 'boolean', chartable: true, chartPossibleValues: ['1', '0'] },
    // Proof of the consents (VP-13): when + the version of the privacy policy / the terms.
    { key: 'consent_privacy_label', displayName: i18n.getValue(`${SECTION}.details_consent_privacy`), type: 'text' },
    { key: 'consent_terms_label', displayName: i18n.getValue(`${SECTION}.details_consent_terms`), type: 'text' },
    { key: 'attachments', displayName: i18n.getValue(`${SECTION}.details_attachments`), type: 'files' },
    { key: 'created_at', displayName: i18n.getValue(`${SECTION}.details_created`), type: 'date', format: 'medium' },
    { key: 'updated_at', displayName: i18n.getValue(`${SECTION}.details_updated`), type: 'date', format: 'medium' },
  ];
}

/** @description Proof of the consents kept with an order (API, VP-13). */
export interface OrderConsentProof {
  consent_at?: string | null;
  privacy_policy?: LegalVersionSummary | null;
  terms?: LegalVersionSummary | null;
  /** @description Author type of the creation - an order made in the administration needs no consent (issue #82). */
  created_by_type?: string | null;
}

/**
 * @description Display values of an order row (PP-04 / PP-17): the salesman, or "without a lead"
 *   when the order came without one, the project of the order ("#12" / "none") and the proof of
 *   both consents ("30. 11. 2026 14:05 · version 3 (cz)" / "not required" when made in the
 *   administration / "not recorded", VP-13).
 * @param order Order of the API.
 * @param i18n Admin translations.
 * @returns The order with `salesman_label`, `project_label`, `consent_privacy_label`, `consent_terms_label`.
 */
export function withOrderLabels<T extends { salesman_name?: string | null; project_id?: number | null } & OrderConsentProof>(order: T, i18n: AdminLocalizationService):
  T & { salesman_label: string; project_label: string; consent_privacy_label: string; consent_terms_label: string } {
  return {
    ...order,
    salesman_label: order.salesman_name || i18n.getValue(`${SECTION}.salesman_without_lead`),
    project_label: order.project_id ? `#${order.project_id}` : i18n.getValue(`${SECTION}.project_none`),
    consent_privacy_label: consentProofText(order.consent_at, order.privacy_policy, i18n, 'shared.consent_version', 'shared.consent_not_recorded', order.created_by_type),
    consent_terms_label: consentProofText(order.consent_at, order.terms, i18n, 'shared.consent_version', 'shared.consent_not_recorded', order.created_by_type),
  };
}
