/**
 * @file coupons.config.ts
 * @path src/app/apps/shop/admin/coupons/coupons.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description i18n-aware configuration (buttons, form fields, table / filter / detail columns)
 *   of the shop coupons page. Every text comes from the admin translation section `shop-coupons`.
 *
 * @dependencies
 * - AdminLocalizationService: translated texts (`shop-coupons.*`, `shared.yes` / `shared.no`).
 */
import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { authorshipColumns, authorshipFilterColumns } from '../../../../admin/components/record-history/record-history';

const SECTION = 'shop-coupons';

/** @description Discount types stored by the API (`shop_coupons.discount_type`). */
export const DISCOUNT_TYPE_VALUES: string[] = ['percent', 'fixed'];

/** @description Scopes stored by the API (`shop_coupons.applies_to`). */
export const APPLIES_TO_VALUES: string[] = ['all', 'products', 'categories'];

/**
 * @description Shortcut for a text of the `shop-coupons` section.
 * @param i18n Admin localization service.
 * @param key Key inside the section.
 * @returns Translated text.
 */
function tr(i18n: AdminLocalizationService, key: string): string {
  return i18n.getValue(`${SECTION}.${key}`);
}

/**
 * @description Maps stored values to select options with translated labels (`<prefix>_<value>`).
 * @param values Stored values.
 * @param prefix Key prefix in the section.
 * @param i18n Admin localization service.
 * @returns Options `{ value, label }`.
 */
function labeledOptions(values: string[], prefix: string, i18n: AdminLocalizationService): { value: string; label: string }[] {
  return values.map(v => ({ value: v, label: tr(i18n, `${prefix}_${v}`) }));
}

/**
 * @description Row buttons of the coupons table.
 * @param i18n Admin localization service.
 * @returns Details / edit / delete buttons (edit and delete permission-gated).
 */
export function createCouponButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: tr(i18n, 'btn_details'), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: tr(i18n, 'btn_edit'), isActive: true, type: 'neutral_button', action: 'edit', permission: 'shop-coupons-update', icon: 'edit' },
    { display_name: '', header_name: tr(i18n, 'btn_delete'), isActive: true, type: 'delete_button', action: 'delete', permission: 'shop-coupons-delete', icon: 'delete' },
  ];
}

/**
 * @description Toolbar actions of the coupons page.
 * @param i18n Admin localization service.
 * @returns Filters, create, export, import, reports and trash actions.
 */
export function createCouponToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: tr(i18n, 'toolbar_filters'), icon: '', class: 'btn-filter', isActive: false },
    { action: 'handleCreateFormOpened', label: tr(i18n, 'toolbar_add_record'), icon: '', class: 'btn-create', showIf: true, permission: 'shop-coupons-create' },
    { action: 'exportActiveTable', label: tr(i18n, 'toolbar_export_data'), icon: '', class: 'btn-export', showIf: true },
    { action: 'openGraphBuilder', label: tr(i18n, 'toolbar_generate_reports'), icon: '', class: 'btn-neutral', showIf: true, permission: 'shop-view-reports' },
    { action: 'toggleTable', label: tr(i18n, 'toolbar_show_trash'), icon: '', class: 'btn-trash', permission: 'view-deleted' },
  ];
}

/**
 * @description Create / edit form of a coupon.
 * @param i18n Admin localization service.
 * @returns Form field definitions.
 */
export function createCouponFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  const editable = { editable: true, show_in_edit: true, show_in_create: true };
  return [
    {
      column_name: 'code', label: tr(i18n, 'field_code_label'), placeholder: tr(i18n, 'field_code_placeholder'),
      type: 'text', required: true, pattern: '^[a-zA-Z0-9_-]{3,50}$', errorMessage: tr(i18n, 'field_code_error'), ...editable,
    },
    {
      column_name: 'discount_type', label: tr(i18n, 'field_discount_type_label'), type: 'select',
      options: labeledOptions(DISCOUNT_TYPE_VALUES, 'discount_type', i18n), required: true, ...editable,
    },
    {
      column_name: 'discount_value', label: tr(i18n, 'field_discount_value_label'),
      placeholder: tr(i18n, 'field_discount_value_placeholder'), type: 'number', required: true, ...editable,
    },
    { column_name: 'min_order_amount', label: tr(i18n, 'field_min_order_amount_label'), placeholder: '0', type: 'number', required: false, ...editable },
    {
      column_name: 'max_usage', label: tr(i18n, 'field_max_usage_label'), placeholder: tr(i18n, 'field_max_usage_placeholder'),
      type: 'number', required: false, ...editable,
    },
    {
      column_name: 'max_usage_per_customer', label: tr(i18n, 'field_max_usage_per_customer_label'), placeholder: tr(i18n, 'field_max_usage_placeholder'),
      hint: tr(i18n, 'field_max_usage_per_customer_hint'), type: 'number', required: false, ...editable,
    },
    {
      column_name: 'applies_to', label: tr(i18n, 'field_applies_to_label'), type: 'select',
      options: labeledOptions(APPLIES_TO_VALUES, 'applies_to', i18n), required: true, ...editable,
    },
    { column_name: 'valid_from', label: tr(i18n, 'field_valid_from_label'), type: 'date', required: false, ...editable },
    { column_name: 'valid_until', label: tr(i18n, 'field_valid_until_label'), type: 'date', required: false, ...editable },
    {
      column_name: 'is_active', label: tr(i18n, 'field_is_active_label'), type: 'select',
      options: [{ value: '1', label: i18n.getValue('shared.yes') }, { value: '0', label: i18n.getValue('shared.no') }],
      required: true, ...editable,
    },
    {
      column_name: 'description', label: tr(i18n, 'field_description_label'), placeholder: tr(i18n, 'field_description_placeholder'),
      type: 'textarea', required: false, ...editable,
    },
  ];
}

/**
 * @description The form with the choice of goods below the scope.
 * @param fields Fields of createCouponFormFields().
 * @param scope Scope of the coupon ('all' = nothing to choose).
 * @param options Products / categories to choose from.
 * @param i18n Admin localization service.
 */
export function withTargets(fields: Core.InputDefinition[], scope: string, options: { value: string; label: string; detail?: string }[], i18n: AdminLocalizationService): Core.InputDefinition[] {
  if (scope !== 'products' && scope !== 'categories') return fields;
  const at = fields.findIndex(field => field.column_name === 'applies_to') + 1;
  return [...fields.slice(0, at), {
    column_name: 'target_ids', label: tr(i18n, `field_target_${scope}_label`), type: 'multiselect', options,
    required: true, editable: true, show_in_edit: true, show_in_create: true,
  }, ...fields.slice(at)];
}

/**
 * @description Columns of the active coupons table.
 * @param i18n Admin localization service.
 * @returns Column definitions.
 */
export function createCouponColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: tr(i18n, 'col_id'), type: 'text' },
    { key: 'code', header: tr(i18n, 'col_code'), type: 'text', width: 'fit' },
    { key: 'discount_type', header: tr(i18n, 'col_type'), type: 'text', width: 'fit' },
    { key: 'discount_label', header: tr(i18n, 'col_discount'), type: 'text', width: 'fit' },
    { key: 'usage_count', header: tr(i18n, 'col_usage_count'), type: 'text', width: 'fit' },
    { key: 'is_active', header: tr(i18n, 'col_is_active'), type: 'boolean' },
    // a day of the installation, valid as a whole - no time (audit 2026-12-03, 2nd round R4)
    { key: 'valid_until', header: tr(i18n, 'col_valid_until'), type: 'date', format: 'date' },
    // who created / changed the record last (issue #82)
    ...authorshipColumns(i18n),
  ];
}

/**
 * @description Columns of the coupons trash table.
 * @param i18n Admin localization service.
 * @returns Column definitions.
 */
export function createCouponTrashColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: tr(i18n, 'col_id'), type: 'text' },
    { key: 'code', header: tr(i18n, 'col_code'), type: 'text', width: 'fit' },
    { key: 'deleted_at', header: tr(i18n, 'col_deleted_at'), type: 'date', format: 'short' },
  ];
}

/**
 * @description Filter panel of the coupons page.
 * @param i18n Admin localization service.
 * @returns Filter definitions (discount type with translated labels).
 */
export function createCouponFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  // Fields of the filter builder (ShopCouponController::filterFields() of the API) - the code and
  // the ID work now, the API ignored them before (filter audit A-01).
  return [
    { key: 'code', header: tr(i18n, 'col_code'), type: 'text', placeholder: tr(i18n, 'filter_code_placeholder'), canSort: true },
    {
      key: 'discount_type', header: tr(i18n, 'col_type'), type: 'select',
      options: labeledOptions(DISCOUNT_TYPE_VALUES, 'discount_type', i18n), placeholder: tr(i18n, 'filter_type_placeholder'), canSort: true,
    },
    { key: 'discount_value', header: tr(i18n, 'details_discount_value'), type: 'number', placeholder: '', canSort: true },
    {
      key: 'is_active', header: tr(i18n, 'col_is_active'), type: 'select',
      options: [
        { value: '1', label: i18n.getValue('shared.yes') },
        { value: '0', label: i18n.getValue('shared.no') },
      ],
      placeholder: '', canSort: true,
    },
    { key: 'valid_from', header: tr(i18n, 'details_valid_from'), type: 'date', placeholder: '', canSort: true },
    { key: 'valid_until', header: tr(i18n, 'col_valid_until'), type: 'date', placeholder: '', canSort: true },
    { key: 'description', header: tr(i18n, 'details_description'), type: 'text', placeholder: '', canSort: false },
    { key: 'id', header: tr(i18n, 'col_id'), type: 'number', placeholder: tr(i18n, 'filter_id_placeholder'), canSort: true },
    // who created / changed the record last (issue #82)
    ...authorshipFilterColumns(i18n),
  ];
}

/**
 * @description Detail / import / chart columns of a coupon.
 * @param i18n Admin localization service.
 * @returns Detail column definitions (discount type, scope and active flag chartable).
 */
export function createCouponDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'id', displayName: tr(i18n, 'details_id'), type: 'text', importable: true },
    { key: 'code', displayName: tr(i18n, 'details_code'), type: 'text', importable: true },
    { key: 'description', displayName: tr(i18n, 'details_description'), type: 'text', importable: true },
    { key: 'discount_type', displayName: tr(i18n, 'details_discount_type'), type: 'text', importable: true, chartable: true, chartPossibleValues: DISCOUNT_TYPE_VALUES },
    { key: 'discount_value', displayName: tr(i18n, 'details_discount_value'), type: 'text', importable: true },
    { key: 'max_usage', displayName: tr(i18n, 'details_max_usage'), type: 'text', importable: true },
    { key: 'max_usage_per_customer', displayName: tr(i18n, 'field_max_usage_per_customer_label'), type: 'text', importable: true },
    { key: 'usage_count', displayName: tr(i18n, 'details_usage_count'), type: 'text', importable: true },
    { key: 'min_order_amount', displayName: tr(i18n, 'details_min_order_amount'), type: 'text', importable: true },
    { key: 'applies_to', displayName: tr(i18n, 'details_applies_to'), type: 'text', importable: true, chartable: true, chartPossibleValues: APPLIES_TO_VALUES },
    { key: 'valid_from', displayName: tr(i18n, 'details_valid_from'), type: 'date', format: 'date', importable: true },
    { key: 'valid_until', displayName: tr(i18n, 'details_valid_until'), type: 'date', format: 'date', importable: true },
    { key: 'is_active', displayName: tr(i18n, 'details_is_active'), type: 'text', importable: true, chartable: true, chartPossibleValues: ['1', '0'] },
    { key: 'created_at', displayName: tr(i18n, 'details_created_at'), type: 'date', format: 'medium' },
  ];
}
