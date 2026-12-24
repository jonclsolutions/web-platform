/**
 * @file payment-methods.config.ts
 * @path src/app/apps/shop/admin/payment-methods/payment-methods.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration for shop payment method management.
 * @note `PAYMENT_TOOLBAR_BUTTONS` has NO "Add record" - payment methods are created only by a
 * seed / migration, the admin only edits them.
 */
import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { mapLabeledOptions } from '../../../../admin/components/builders/labeled-options';
import { authorshipColumns, authorshipFilterColumns } from '../../../../admin/components/record-history/record-history';
import { SHOP_CURRENCIES } from '../shared/currency-prices';

const SECTION = 'shop-payment-methods';

export const VARIABLE_SYMBOL_TYPE_VALUES: string[] = ['order_number', 'phone_number', 'none'];
export const PROVIDER_VALUES: string[] = ['manual', 'stripe', 'paypal'];

const VARIABLE_SYMBOL_TYPE_LABEL_KEYS: Record<string, string> = {
  order_number: 'vs_type_order_number',
  phone_number: 'vs_type_phone_number',
  none: 'vs_type_none',
};

const PROVIDER_LABEL_KEYS: Record<string, string> = {
  manual: 'provider_manual',
  stripe: 'provider_stripe',
  paypal: 'provider_paypal',
};

function yesNoOptions(i18n: AdminLocalizationService) {
  return [
    { value: '1', label: i18n.getValue('shared.yes') },
    { value: '0', label: i18n.getValue('shared.no') },
  ];
}

export function createPaymentButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_details`), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_edit`), isActive: true, type: 'neutral_button', action: 'edit', permission: 'shop-payment-methods-update', icon: 'edit' },
  ];
}

export function createPaymentToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: i18n.getValue(`${SECTION}.toolbar_filters`), icon: '', class: 'btn-filter', isActive: false },
    { action: 'openGraphBuilder', label: i18n.getValue(`${SECTION}.toolbar_generate_reports`), icon: '', class: 'btn-neutral', showIf: true, permission: 'shop-view-reports' },
    { action: 'exportActiveTable', label: i18n.getValue(`${SECTION}.toolbar_export_data`), icon: '', class: 'btn-export', showIf: true },
  ];
}

/**
 * @description ALL fields `show_in_create: false` - payment methods are created only by a seed /
 * migration, the admin only edits them (no "Add" button / handler in the component) - see the
 * file header.
 */
export function createPaymentFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  return [
    {
      column_name: 'name',
      label: i18n.getValue(`${SECTION}.field_name_label`),
      placeholder: i18n.getValue(`${SECTION}.field_name_placeholder`),
      type: 'text',
      required: true,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'price',
      label: i18n.getValue(`${SECTION}.field_price_label`),
      type: 'number',
      required: true,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      // Nothing ticked = every currency; e.g. a payment QR code of a SEPA account is only for EUR.
      column_name: 'currencies',
      label: i18n.getValue(`${SECTION}.field_currencies_label`),
      type: 'multiselect',
      options: SHOP_CURRENCIES.map(code => ({ value: code, label: code })),
      required: false,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'bank_account_number',
      label: i18n.getValue(`${SECTION}.field_bank_account_number_label`),
      placeholder: '123456789',
      type: 'text',
      required: false,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'bank_account_code',
      label: i18n.getValue(`${SECTION}.field_bank_account_code_label`),
      placeholder: '0100',
      type: 'text',
      required: false,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'bank_iban',
      label: i18n.getValue(`${SECTION}.field_bank_iban_label`),
      placeholder: 'CZ65 0800 0000 1920 0014 5399',
      type: 'text',
      required: false,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'bank_swift_bic',
      label: i18n.getValue(`${SECTION}.field_bank_swift_bic_label`),
      placeholder: 'GIBACZPX',
      type: 'text',
      required: false,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'variable_symbol_type',
      label: i18n.getValue(`${SECTION}.field_variable_symbol_type_label`),
      type: 'select',
      options: mapLabeledOptions(SECTION, VARIABLE_SYMBOL_TYPE_VALUES, VARIABLE_SYMBOL_TYPE_LABEL_KEYS, i18n),
      required: true,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'sort_order',
      label: i18n.getValue(`${SECTION}.field_sort_order_label`),
      type: 'number',
      required: false,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'is_active',
      label: i18n.getValue(`${SECTION}.field_is_active_label`),
      type: 'select',
      options: yesNoOptions(i18n),
      required: true,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'description',
      label: i18n.getValue(`${SECTION}.field_description_label`),
      type: 'textarea',
      required: false,
      editable: true, show_in_edit: true, show_in_create: false,
    },
  ];
}

export function createPaymentColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    { key: 'name', header: i18n.getValue(`${SECTION}.col_name`), type: 'text' },
    { key: 'code', header: i18n.getValue(`${SECTION}.col_code`), type: 'text', width: 'fit' },
    { key: 'provider', header: i18n.getValue(`${SECTION}.col_provider`), type: 'text' },
    // Phone card (`mobile`): the price first, then the code.
    { key: 'price', header: i18n.getValue(`${SECTION}.col_price`), type: 'currency', mobile: 'meta' },
    { key: 'sort_order', header: i18n.getValue(`${SECTION}.field_sort_order_label`), type: 'text', width: 'fit' },
    { key: 'is_active', header: i18n.getValue(`${SECTION}.field_is_active_label`), type: 'boolean' },
    // who created / changed the record last (issue #82)
    ...authorshipColumns(i18n),
  ];
}

export function createPaymentFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  // Fields of the filter builder (ShopPaymentMethodController::filterFields() of the API) - the
  // name and the ID work now, the API ignored them before (filter audit A-01).
  return [
    { key: 'name', header: i18n.getValue(`${SECTION}.col_name`), type: 'text', placeholder: i18n.getValue(`${SECTION}.filter_name_placeholder`), canSort: true },
    { key: 'provider', header: i18n.getValue(`${SECTION}.col_provider`), type: 'select', options: mapLabeledOptions(SECTION, PROVIDER_VALUES, PROVIDER_LABEL_KEYS, i18n), placeholder: i18n.getValue(`${SECTION}.filter_provider_placeholder`), canSort: true },
    { key: 'code', header: i18n.getValue(`${SECTION}.col_code`), type: 'text', placeholder: '', canSort: true },
    { key: 'price', header: i18n.getValue(`${SECTION}.col_price`), type: 'number', placeholder: '', canSort: true },
    { key: 'is_active', header: i18n.getValue(`${SECTION}.field_is_active_label`), type: 'select', options: [
        { value: '1', label: i18n.getValue('shared.yes') },
        { value: '0', label: i18n.getValue('shared.no') },
      ], placeholder: '', canSort: true },
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'number', placeholder: i18n.getValue(`${SECTION}.filter_id_placeholder`), canSort: true },
    // who created / changed the record last (issue #82)
    ...authorshipFilterColumns(i18n),
  ];
}

export function createPaymentDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'id', displayName: i18n.getValue(`${SECTION}.details_id`), type: 'text' },
    { key: 'name', displayName: i18n.getValue(`${SECTION}.field_name_label`), type: 'text' },
    { key: 'code', displayName: i18n.getValue(`${SECTION}.col_code`), type: 'text' },
    { key: 'price', displayName: i18n.getValue(`${SECTION}.col_price`), type: 'currency' },
    { key: 'provider', displayName: i18n.getValue(`${SECTION}.col_provider`), type: 'text', chartable: true, chartPossibleValues: PROVIDER_VALUES },
    { key: 'bank_account_number', displayName: i18n.getValue(`${SECTION}.field_bank_account_number_label`), type: 'text' },
    { key: 'bank_account_code', displayName: i18n.getValue(`${SECTION}.field_bank_account_code_label`), type: 'text' },
    { key: 'bank_iban', displayName: i18n.getValue(`${SECTION}.field_bank_iban_label`), type: 'text' },
    { key: 'bank_swift_bic', displayName: i18n.getValue(`${SECTION}.field_bank_swift_bic_label`), type: 'text' },
    {
      key: 'variable_symbol_type', displayName: i18n.getValue(`${SECTION}.details_vs_type`), type: 'text',
      chartable: true, chartPossibleValues: VARIABLE_SYMBOL_TYPE_VALUES,
    },
    { key: 'is_active', displayName: i18n.getValue(`${SECTION}.field_is_active_label`), type: 'boolean', chartable: true, chartPossibleValues: ['1', '0'] },
    { key: 'sort_order', displayName: i18n.getValue(`${SECTION}.field_sort_order_label`), type: 'text' },
    // The keys themselves never leave the server, only whether they are filled in.
    { key: 'config_set', displayName: i18n.getValue(`${SECTION}.details_config`), type: 'boolean' },
    { key: 'description', displayName: i18n.getValue(`${SECTION}.field_description_label`), type: 'text' },
    { key: 'created_at', displayName: i18n.getValue(`${SECTION}.details_created`), type: 'date', format: 'medium' },
  ];
}
