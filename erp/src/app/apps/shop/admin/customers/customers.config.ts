/**
 * @file customers.config.ts
 * @path src/app/apps/shop/admin/customers/customers.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Static-turned-dynamic configuration for shop customer management.
 */
import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { authorshipColumns, authorshipFilterColumns } from '../../../../admin/components/record-history/record-history';

const SECTION = 'shop-customers';

/** @description Domain of the replacement e-mail of an anonymised customer (ShopCustomer::ANONYMIZED_EMAIL_DOMAIN). */
export const ANONYMIZED_EMAIL_DOMAIN = 'anonymized.invalid';

/**
 * @description Whether a customer row was anonymised (GDPR erasure, finding #22).
 * @param row Customer row.
 * @returns True for the replacement e-mail domain.
 */
export function isAnonymizedCustomer(row: { email?: string | null } | null | undefined): boolean {
  return !!row?.email?.endsWith('@' + ANONYMIZED_EMAIL_DOMAIN);
}

export function createCustomerButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_details`), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_edit`), isActive: true, type: 'neutral_button', action: 'edit', permission: 'shop-customers-update', icon: 'edit' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_orders`), isActive: true, type: 'neutral_button', action: 'customer_orders', permission: 'shop-orders-view', icon: 'package' },
    // Everything the e-shop holds about the customer (GDPR access request).
    {
      display_name: '', header_name: i18n.getValue(`${SECTION}.btn_export_data`), isActive: true, type: 'neutral_button', action: 'export_personal_data',
      permission: 'shop-orders-view', icon: 'export', visibleWhen: (row: any) => !isAnonymizedCustomer(row),
    },
    // One person with more records.
    {
      display_name: '', header_name: i18n.getValue(`${SECTION}.btn_merge`), isActive: true, type: 'neutral_button', action: 'merge',
      permission: 'shop-delete-permanently', icon: 'link', visibleWhen: (row: any) => !isAnonymizedCustomer(row),
    },
    // GDPR erasure that keeps the orders (finding #22) - hidden for already anonymised customers.
    {
      display_name: '', header_name: i18n.getValue(`${SECTION}.btn_anonymize`), isActive: true, type: 'neutral_button', action: 'anonymize',
      permission: 'shop-delete-permanently', icon: 'purge', visibleWhen: (row: any) => !isAnonymizedCustomer(row),
    },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_delete`), isActive: true, type: 'delete_button', action: 'delete', permission: 'shop-customers-delete', icon: 'delete' },
  ];
}

export function createCustomerToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: i18n.getValue(`${SECTION}.toolbar_filters`), icon: '', class: 'btn-filter', isActive: false },
    { action: 'handleCreateFormOpened', label: i18n.getValue(`${SECTION}.toolbar_create_record`), icon: '', class: 'btn-create', showIf: true, permission: 'shop-customers-create' },
    { action: 'exportActiveTable', label: i18n.getValue(`${SECTION}.toolbar_export_data`), icon: '', class: 'btn-export', showIf: true },
    { action: 'openGraphBuilder', label: i18n.getValue(`${SECTION}.toolbar_generate_reports`), icon: '', class: 'btn-neutral', showIf: true, permission: 'shop-view-reports' },
    { action: 'toggleTable', label: i18n.getValue(`${SECTION}.toolbar_show_trash`), icon: '', class: 'btn-trash', permission: 'view-deleted' },
  ];
}

export function createCustomerFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  return [
    {
      column_name: 'first_name',
      label: i18n.getValue(`${SECTION}.field_first_name_label`),
      placeholder: i18n.getValue(`${SECTION}.field_first_name_placeholder`),
      type: 'text',
      required: true,
      pattern: '^.{1,100}$',
      errorMessage: i18n.getValue(`${SECTION}.field_first_name_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'last_name',
      label: i18n.getValue(`${SECTION}.field_last_name_label`),
      placeholder: i18n.getValue(`${SECTION}.field_last_name_placeholder`),
      type: 'text',
      required: true,
      pattern: '^.{1,100}$',
      errorMessage: i18n.getValue(`${SECTION}.field_last_name_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'email',
      label: i18n.getValue(`${SECTION}.field_email_label`),
      placeholder: i18n.getValue(`${SECTION}.field_email_placeholder`),
      type: 'email',
      required: true,
      pattern: '[^@]+@[^@]+\\.[^@]+',
      errorMessage: i18n.getValue(`${SECTION}.field_email_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'phone',
      label: i18n.getValue(`${SECTION}.field_phone_label`),
      placeholder: '+420...',
      type: 'tel',
      required: false,
      pattern: '^[+0-9][0-9\\s().\\/-]{7,19}$', // the exact shape by the country checks the API (Support/Phone)
      errorMessage: i18n.getValue(`${SECTION}.field_phone_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'company',
      label: i18n.getValue(`${SECTION}.field_company_label`),
      placeholder: i18n.getValue(`${SECTION}.field_company_placeholder`),
      type: 'text',
      required: false,
      pattern: '^.{0,150}$',
      errorMessage: i18n.getValue(`${SECTION}.field_company_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    // IČO / DIČ (U-03): the API normalises them (spaces removed, upper case) - spaces allowed here.
    {
      column_name: 'ico',
      label: i18n.getValue(`${SECTION}.field_ico_label`),
      placeholder: '12345678',
      type: 'text',
      required: false,
      pattern: '^[A-Za-z0-9 ]{0,24}$',
      errorMessage: i18n.getValue(`${SECTION}.field_ico_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'dic',
      label: i18n.getValue(`${SECTION}.field_dic_label`),
      placeholder: 'CZ12345678',
      type: 'text',
      required: false,
      pattern: '^([A-Za-z]{2} ?[A-Za-z0-9 ]{2,14})?$',
      errorMessage: i18n.getValue(`${SECTION}.field_dic_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'address',
      label: i18n.getValue(`${SECTION}.field_address_label`),
      placeholder: i18n.getValue(`${SECTION}.field_address_placeholder`),
      type: 'text',
      required: false,
      pattern: '^.{0,255}$',
      errorMessage: i18n.getValue(`${SECTION}.field_address_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'city',
      label: i18n.getValue(`${SECTION}.field_city_label`),
      placeholder: i18n.getValue(`${SECTION}.field_city_placeholder`),
      type: 'text',
      required: false,
      pattern: '^.{0,100}$',
      errorMessage: i18n.getValue(`${SECTION}.field_city_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'postal_code',
      label: i18n.getValue(`${SECTION}.field_postal_code_label`),
      placeholder: '123 45',
      type: 'text',
      required: false,
      pattern: '^.{0,10}$',
      errorMessage: i18n.getValue(`${SECTION}.field_postal_code_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'is_active',
      label: i18n.getValue(`${SECTION}.field_is_active_label`),
      hint: i18n.getValue(`${SECTION}.field_is_active_hint`),
      type: 'select',
      options: [
        { value: '1', label: i18n.getValue('shared.yes') },
        { value: '0', label: i18n.getValue('shared.no') },
      ],
      required: true,
      errorMessage: i18n.getValue(`${SECTION}.field_is_active_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'notes',
      label: i18n.getValue(`${SECTION}.field_notes_label`),
      placeholder: i18n.getValue(`${SECTION}.field_notes_placeholder`),
      type: 'textarea',
      required: false,
      max: 1000,
      editable: true, show_in_edit: true, show_in_create: true,
    },

    // Hidden system fields
    { column_name: 'user_id', label: '', type: 'hidden', required: false, editable: false, show_in_edit: true, show_in_create: true },
    { column_name: 'country', label: '', type: 'hidden', required: false, editable: false, show_in_edit: true, show_in_create: true },
  ];
}

export function createCustomerColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  // Phone card (`mobile`): the whole name as its title ("Novák Jan"), the e-mail and the phone under it.
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    { key: 'last_name', header: i18n.getValue(`${SECTION}.col_last_name`), type: 'text', mobile: 'title' },
    { key: 'first_name', header: i18n.getValue(`${SECTION}.col_first_name`), type: 'text', mobile: 'title' },
    { key: 'email', header: i18n.getValue(`${SECTION}.col_email`), type: 'text' },
    { key: 'phone', header: i18n.getValue(`${SECTION}.col_phone`), type: 'text', width: 'fit' },
    { key: 'total_spent', header: i18n.getValue(`${SECTION}.col_total_spent`), type: 'currency', currencyCode: 'EUR', width: 'fit' },
    { key: 'is_active', header: i18n.getValue(`${SECTION}.field_is_active_label`), type: 'boolean' },
    // who created / changed the record last (issue #82)
    ...authorshipColumns(i18n),
  ];
}

export function createCustomerTrashColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    { key: 'email', header: i18n.getValue(`${SECTION}.col_email`), type: 'text' },
    { key: 'deleted_at', header: i18n.getValue(`${SECTION}.col_deleted`), type: 'date', format: 'short' },
  ];
}

export function createCustomerFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  // Fields of the filter builder (ShopCustomerController::filterFields() of the API); the
  // full-text search is the builder's own field.
  return [
    { key: 'email', header: i18n.getValue(`${SECTION}.col_email`), type: 'text', placeholder: '', canSort: true },
    { key: 'last_name', header: i18n.getValue(`${SECTION}.col_last_name`), type: 'text', placeholder: '', canSort: true },
    { key: 'first_name', header: i18n.getValue(`${SECTION}.col_first_name`), type: 'text', placeholder: '', canSort: true },
    { key: 'phone', header: i18n.getValue(`${SECTION}.col_phone`), type: 'text', placeholder: '', canSort: false },
    { key: 'city', header: i18n.getValue(`${SECTION}.field_city_label`), type: 'text', placeholder: '', canSort: true },
    {
      key: 'is_active', header: i18n.getValue(`${SECTION}.filter_status_label`), type: 'select',
      options: [
        { value: '1', label: i18n.getValue('shared.yes') },
        { value: '0', label: i18n.getValue('shared.no') },
      ],
      placeholder: i18n.getValue(`${SECTION}.filter_status_placeholder`), canSort: true,
    },
    { key: 'total_spent', header: i18n.getValue(`${SECTION}.col_total_spent`), type: 'number', placeholder: '', canSort: true },
    { key: 'created_at', header: i18n.getValue(`${SECTION}.details_registration`), type: 'date', placeholder: '', canSort: true },
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'number', placeholder: '', canSort: true },
    // who created / changed the record last (issue #82)
    ...authorshipFilterColumns(i18n),
  ];
}

/** @description Values of the opened customer: the country and the amount for people (CustomersComponent.getItemDetails()), the export keeps the stored ones. */
export function customerRecordColumns(columns: Core.ItemDetailsColumns[]): Core.ItemDetailsColumns[] {
  const readable: Record<string, string> = { country: 'country_label', total_spent: 'total_label' };
  return columns.map(column => ({ ...column, key: readable[column.key] ?? column.key }));
}

export function createCustomerDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'id', displayName: i18n.getValue(`${SECTION}.details_id`), type: 'text' },
    { key: 'first_name', displayName: i18n.getValue(`${SECTION}.col_first_name`), type: 'text', importable: true },
    { key: 'last_name', displayName: i18n.getValue(`${SECTION}.col_last_name`), type: 'text', importable: true },
    { key: 'email', displayName: i18n.getValue(`${SECTION}.col_email`), type: 'text', importable: true },
    { key: 'other_emails', displayName: i18n.getValue(`${SECTION}.details_other_emails`), type: 'text' },
    { key: 'phone', displayName: i18n.getValue(`${SECTION}.col_phone`), type: 'text', importable: true },
    { key: 'company', displayName: i18n.getValue(`${SECTION}.details_company`), type: 'text', importable: true },
    { key: 'ico', displayName: i18n.getValue(`${SECTION}.field_ico_label`), type: 'text', importable: true },
    { key: 'dic', displayName: i18n.getValue(`${SECTION}.field_dic_label`), type: 'text', importable: true },
    { key: 'address', displayName: i18n.getValue(`${SECTION}.field_address_label`), type: 'text', importable: true },
    { key: 'city', displayName: i18n.getValue(`${SECTION}.field_city_label`), type: 'text', importable: true },
    { key: 'postal_code', displayName: i18n.getValue(`${SECTION}.field_postal_code_label`), type: 'text', importable: true },
    { key: 'country', displayName: i18n.getValue(`${SECTION}.details_country`), type: 'text', importable: true, chartable: true },
    { key: 'total_spent', displayName: i18n.getValue(`${SECTION}.col_total_spent`), type: 'text', importable: true },
    {
      key: 'is_active', displayName: i18n.getValue(`${SECTION}.field_is_active_label`), type: 'text', importable: true,
      chartable: true, chartPossibleValues: ['1', '0'],
    },
    { key: 'notes', displayName: i18n.getValue(`${SECTION}.field_notes_label`), type: 'text', importable: true },
    { key: 'created_at', displayName: i18n.getValue(`${SECTION}.details_registration`), type: 'date', format: 'medium' },
  ];
}
