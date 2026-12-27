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

/** A payment method as the list returns it - what the form decides by. */
export interface PaymentMethodRow {
  code?: string;
  /** State of the gateway, only for the card payment (the keys themselves never come). */
  gateway?: {
    mode: 'test' | 'live' | null;
    secret_key_set: boolean;
    webhook_secret_set: boolean;
    webhook_url: string;
    webhook_ok_at: string | null;
    webhook_failed_at: string | null;
  } | null;
}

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

/** @description Name of a provider in the language of the administration, an unknown one as it is. */
export function providerLabel(i18n: AdminLocalizationService, provider: string | null): string {
  const key = PROVIDER_LABEL_KEYS[provider ?? ''];
  return key ? i18n.getValue(`${SECTION}.${key}`) : provider ?? '';
}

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
      // Keys of the gateway: only written, an empty field keeps the stored one.
      column_name: 'stripe_secret_key',
      label: i18n.getValue(`${SECTION}.field_stripe_secret_key_label`),
      type: 'password',
      required: false,
      hint: i18n.getValue(`${SECTION}.field_stripe_secret_key_hint`),
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'stripe_webhook_secret',
      label: i18n.getValue(`${SECTION}.field_stripe_webhook_secret_label`),
      type: 'password',
      required: false,
      hint: i18n.getValue(`${SECTION}.field_stripe_webhook_secret_hint`),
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
      // Only for cash (paymentFieldsOf()).
      column_name: 'rounds_cash',
      label: i18n.getValue(`${SECTION}.field_rounds_cash_label`),
      hint: i18n.getValue(`${SECTION}.field_rounds_cash_hint`),
      type: 'select',
      options: yesNoOptions(i18n),
      required: false,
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

/** Fields that belong only to one kind of payment. */
const BANK_FIELDS = ['bank_account_number', 'bank_account_code', 'bank_iban', 'bank_swift_bic', 'variable_symbol_type'];
const GATEWAY_FIELDS = ['stripe_secret_key', 'stripe_webhook_secret'];
/** Rows of the detail that say something about the gateway only. */
const GATEWAY_ROWS = ['config_set', 'gateway_mode', 'gateway_url', 'gateway_messages'];
/** The only payments that may have a fee (the law forbids it for the others). */
const PAID_IN_CASH = ['cash', 'cash_on_delivery'];

/**
 * @description Whether a field or a row says something about the method: the account for a transfer, the gateway for the card, the fee
 *   (in every currency) for a payment in cash; the others always.
 */
function belongsTo(name: string, method: PaymentMethodRow | null): boolean {
  if (BANK_FIELDS.includes(name)) return !!method?.code?.startsWith('bank_transfer');
  if (GATEWAY_FIELDS.includes(name) || GATEWAY_ROWS.includes(name)) return !!method?.gateway;
  if (name === 'price' || name === 'rounds_cash' || name.endsWith('__price')) return PAID_IN_CASH.includes(method?.code ?? '');
  return true;
}

/** @description Rows of the detail of one method. */
export function paymentDetailsOf(rows: Core.ItemDetailsColumns[], method: PaymentMethodRow | null): Core.ItemDetailsColumns[] {
  return rows.filter(row => belongsTo(row.key, method)).map(row => row.key === 'provider' ? { ...row, key: 'provider_label' } : row);
}

/**
 * @description Fields of the form of one method (belongsTo()).
 * @param fields All fields.
 * @param method The edited method.
 * @param i18n Texts of the administration.
 * @returns The fields with the address for the messages of the gateway and a note at the stored keys.
 */
export function paymentFieldsOf(fields: Core.InputDefinition[], method: PaymentMethodRow | null, i18n: AdminLocalizationService): Core.InputDefinition[] {
  const gateway = method?.gateway;
  const stored: Record<string, boolean | undefined> = { stripe_secret_key: gateway?.secret_key_set, stripe_webhook_secret: gateway?.webhook_secret_set };
  return fields
    .filter(field => belongsTo(field.column_name, method))
    .map(field => GATEWAY_FIELDS.includes(field.column_name) ? {
      ...field,
      placeholder: stored[field.column_name] ? i18n.getValue(`${SECTION}.key_stored_placeholder`) : '',
      hint: field.hint?.replace('{url}', gateway?.webhook_url ?? ''),
    } : field);
}

export function createPaymentColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    { key: 'name', header: i18n.getValue(`${SECTION}.col_name`), type: 'text' },
    { key: 'code', header: i18n.getValue(`${SECTION}.col_code`), type: 'text', width: 'fit' },
    { key: 'provider_label', header: i18n.getValue(`${SECTION}.col_provider`), type: 'text' },
    // Phone card (`mobile`): the price and whether it is offered.
    { key: 'price', header: i18n.getValue(`${SECTION}.col_price`), type: 'currency', mobile: 'meta' },
    { key: 'sort_order', header: i18n.getValue(`${SECTION}.field_sort_order_label`), type: 'text', width: 'fit' },
    { key: 'is_active', header: i18n.getValue(`${SECTION}.field_is_active_label`), type: 'boolean', mobile: 'meta' },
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
    { key: 'price', displayName: i18n.getValue(`${SECTION}.col_price`), type: 'text' },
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
    { key: 'rounds_cash', displayName: i18n.getValue(`${SECTION}.field_rounds_cash_label`), type: 'boolean' },
    // The keys themselves never leave the server, only whether they are filled in.
    { key: 'config_set', displayName: i18n.getValue(`${SECTION}.details_config`), type: 'boolean' },
    { key: 'gateway_mode', displayName: i18n.getValue(`${SECTION}.details_gateway_mode`), type: 'text' },
    { key: 'gateway_url', displayName: i18n.getValue(`${SECTION}.details_gateway_url`), type: 'text' },
    { key: 'gateway_messages', displayName: i18n.getValue(`${SECTION}.details_gateway_messages`), type: 'text' },
    { key: 'description', displayName: i18n.getValue(`${SECTION}.field_description_label`), type: 'text' },
    { key: 'created_at', displayName: i18n.getValue(`${SECTION}.details_created`), type: 'date', format: 'medium' },
  ];
}
