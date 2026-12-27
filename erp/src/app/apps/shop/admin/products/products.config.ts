/**
 * @file products.config.ts
 * @path src/app/apps/shop/admin/products/products.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration for shop product management: order / keys / permission strings of
 * the buttons, the filter structure (incl. hidden `type: 'hidden'` sort-only columns) and the
 * form fields; the `label` / `header` / `placeholder` / `errorMessage` texts come from
 * `i18n.getValue()`.
 */
import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { authorshipColumns, authorshipFilterColumns } from '../../../../admin/components/record-history/record-history';

const SECTION = 'shop-products';

export function createToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: i18n.getValue(`${SECTION}.toolbar_filters`), icon: '', class: 'btn-filter', isActive: false },
    { action: 'handleCreateFormOpened', label: i18n.getValue(`${SECTION}.toolbar_create_record`), icon: '', class: 'btn-create', showIf: true, permission: 'shop-products-create' },
    { action: 'exportActiveTable', label: i18n.getValue(`${SECTION}.toolbar_export_data`), icon: '', class: 'btn-export', showIf: true },
    { action: 'openTransfer', label: i18n.getValue(`${SECTION}.toolbar_transfer`), icon: 'export', class: 'btn-export', showIf: true },
    { action: 'openGraphBuilder', label: i18n.getValue(`${SECTION}.toolbar_generate_reports`), icon: '', class: 'btn-neutral', showIf: true, permission: 'shop-view-reports' },
    { action: 'toggleTrash', label: i18n.getValue(`${SECTION}.toolbar_show_trash`), icon: '', class: 'btn-trash', permission: 'view-deleted' },
  ];
}

export function createProductButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_details`), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_edit`), isActive: true, type: 'neutral_button', action: 'edit', permission: 'shop-products-update', icon: 'edit' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_variants`), isActive: true, type: 'neutral_button', action: 'custom_prod_var', permission: 'shop-products-update', icon: 'settings' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_images`), isActive: true, type: 'neutral_button', action: 'custom_prod_img', permission: 'shop-products-update', icon: 'image' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_extras`), isActive: true, type: 'neutral_button', action: 'custom_prod_extras', permission: 'shop-products-update', icon: 'link' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_copy`), isActive: true, type: 'neutral_button', action: 'custom_prod_copy', permission: 'shop-products-create', icon: 'copy' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_delete`), isActive: true, type: 'delete_button', action: 'delete', permission: 'shop-products-delete', icon: 'delete' },
  ];
}

/**
 * @description `category_id` / `supplier_id` have `options: []` - the component fills them after
 * the async `loadCategories()` / `loadSuppliers()` through `updateFormFieldsOptions()`.
 */
export function createProductFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  return [
    { column_name: 'name', label: i18n.getValue(`${SECTION}.field_name_label`), placeholder: i18n.getValue(`${SECTION}.field_name_placeholder`), type: 'text', required: true, errorMessage: i18n.getValue(`${SECTION}.field_name_error`), editable: true, show_in_edit: true, show_in_create: true },
    { column_name: 'sku', label: i18n.getValue(`${SECTION}.field_sku_label`), placeholder: i18n.getValue(`${SECTION}.field_sku_placeholder`), type: 'text', required: true, errorMessage: i18n.getValue(`${SECTION}.field_sku_error`), editable: true, show_in_edit: true, show_in_create: true },
    { column_name: 'category_id', label: i18n.getValue(`${SECTION}.field_category_label`), type: 'select', options: [], required: true, errorMessage: i18n.getValue(`${SECTION}.field_category_error`), editable: true, show_in_edit: true, show_in_create: true },
    { column_name: 'supplier_id', label: i18n.getValue(`${SECTION}.field_supplier_label`), type: 'select', options: [], required: false, editable: true, show_in_edit: true, show_in_create: true },
    { column_name: 'price_eur', label: i18n.getValue(`${SECTION}.field_price_label`), type: 'number', required: true, errorMessage: i18n.getValue(`${SECTION}.field_price_error`), editable: true, show_in_edit: true, show_in_create: true },
    { column_name: 'cost_price_eur', label: i18n.getValue(`${SECTION}.field_cost_price_label`), placeholder: i18n.getValue(`${SECTION}.field_cost_price_placeholder`), type: 'number', required: false, editable: true, show_in_edit: true, show_in_create: true },
    { column_name: 'stock_quantity', label: i18n.getValue(`${SECTION}.field_stock_label`), type: 'number', required: false, editable: true, show_in_edit: true, show_in_create: true },
    { column_name: 'description', label: i18n.getValue(`${SECTION}.field_description_label`), type: 'textarea', required: false, editable: true, show_in_edit: true, show_in_create: true },
    { column_name: 'is_active', label: i18n.getValue(`${SECTION}.field_is_active_label`), type: 'checkbox', editable: true, show_in_edit: true, show_in_create: true },
    { column_name: 'is_featured', label: i18n.getValue(`${SECTION}.field_is_featured_label`), type: 'checkbox', editable: true, show_in_edit: true, show_in_create: true },
  ];
}

export function createTrashProductColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    { key: 'name', header: i18n.getValue(`${SECTION}.col_product`), type: 'text' },
    { key: 'sku', header: i18n.getValue(`${SECTION}.col_sku`), type: 'text', width: 'fit' },
    { key: 'deleted_at', header: i18n.getValue(`${SECTION}.col_deleted`), type: 'date', format: 'short' },
  ];
}

/**
 * @description `category_id` / `supplier_id` have `options: []` - filled by the component (see
 * the `createProductFormFields()` header). The last five `type: 'hidden'` rows are sort-only
 * columns (FilterFormBuilderComponent does not render them, they only enable `canSort`).
 */
export function createFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  // Fields of the filter builder (ShopProductController::filterFields() of the API); the full-text
  // search is the builder's own field, "low stock" a quick choice (an own parameter of the list).
  // The price is one field (= > ≥ < ≤) instead of the pair od / do; sorting by the price works
  // again (filter audit A-02).
  return [
    { key: 'category_id', header: i18n.getValue(`${SECTION}.field_category_label`), type: 'select', options: [], placeholder: i18n.getValue(`${SECTION}.filter_category_placeholder`), canSort: false },
    { key: 'supplier_id', header: i18n.getValue(`${SECTION}.field_supplier_label`), type: 'select', options: [], placeholder: i18n.getValue(`${SECTION}.filter_supplier_placeholder`), canSort: false },
    { key: 'manufacturer_id', header: i18n.getValue(`${SECTION}.label_manufacturer`), type: 'select', options: [], placeholder: i18n.getValue(`${SECTION}.filter_manufacturer_placeholder`), canSort: false },
    { key: 'name', header: i18n.getValue(`${SECTION}.col_product`), type: 'text', placeholder: '', canSort: true },
    { key: 'sku', header: i18n.getValue(`${SECTION}.col_sku`), type: 'text', placeholder: '', canSort: true },
    { key: 'price', header: i18n.getValue(`${SECTION}.col_price`), type: 'number', placeholder: '', canSort: false },
    { key: 'stock_quantity', header: i18n.getValue(`${SECTION}.col_stock`), type: 'number', placeholder: '', canSort: true },
    {
      key: 'is_active', header: i18n.getValue(`${SECTION}.filter_is_active_label`), type: 'select',
      options: [
        { value: '1', label: i18n.getValue('shared.yes') },
        { value: '0', label: i18n.getValue('shared.no') },
      ],
      placeholder: i18n.getValue(`${SECTION}.filter_is_active_placeholder`), canSort: false,
    },
    {
      key: 'is_featured', header: i18n.getValue(`${SECTION}.filter_is_featured_label`), type: 'select',
      options: [
        { value: '1', label: i18n.getValue('shared.yes') },
        { value: '0', label: i18n.getValue('shared.no') },
      ],
      placeholder: i18n.getValue(`${SECTION}.filter_is_featured_placeholder`), canSort: false,
    },
    {
      key: 'low_stock', quick: true,
      header: i18n.getValue(`${SECTION}.filter_low_stock_label`),
      type: 'select',
      options: [
        { value: 'true', label: i18n.getValue(`${SECTION}.filter_low_stock_only`) },
        { value: 'false', label: i18n.getValue(`${SECTION}.filter_low_stock_sufficient`) },
      ],
      placeholder: i18n.getValue(`${SECTION}.filter_low_stock_placeholder`),
      canSort: false,
    },
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'number', placeholder: '', canSort: true },
    { key: 'price_eur', header: i18n.getValue(`${SECTION}.col_price`), type: 'hidden', placeholder: '', canSort: true },
    // who created / changed the record last (issue #82)
    ...authorshipFilterColumns(i18n),
  ];
}

export function createProductColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    // Similar goods are told apart by the picture at a glance.
    { key: 'primary_image.url', header: i18n.getValue(`${SECTION}.col_image`), type: 'image', exportable: false, mobile: false },
    { key: 'name', header: i18n.getValue(`${SECTION}.col_product`), type: 'text', primary: true },
    { key: 'sku', header: i18n.getValue(`${SECTION}.col_sku`), type: 'text', width: 'fit' },
    { key: 'category_name', header: i18n.getValue(`${SECTION}.field_category_label`), type: 'text', width: 'fit' },
    // Phone card (`mobile`): the price, the stock and whether it is sold are what matters at a glance.
    { key: 'price_eur', header: i18n.getValue(`${SECTION}.col_price`), type: 'currency', currencyCode: 'EUR', mobile: 'meta' },
    { key: 'stock_quantity', header: i18n.getValue(`${SECTION}.col_stock`), type: 'text', mobile: 'meta', width: 'fit' },
    { key: 'is_active', header: i18n.getValue(`${SECTION}.field_is_active_label`), type: 'boolean', mobile: 'meta' },
    // who created / changed the record last (issue #82)
    ...authorshipColumns(i18n),
  ];
}

export function createProductDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'id', displayName: i18n.getValue(`${SECTION}.details_id`), type: 'text' },
    { key: 'name', displayName: i18n.getValue(`${SECTION}.details_name`), type: 'text' },
    { key: 'slug', displayName: i18n.getValue(`${SECTION}.details_slug`), type: 'text' },
    { key: 'sku', displayName: i18n.getValue(`${SECTION}.details_sku`), type: 'text' },
    { key: 'ean', displayName: i18n.getValue(`${SECTION}.label_ean`), type: 'text', hideEmpty: true },
    { key: 'category_name', displayName: i18n.getValue(`${SECTION}.field_category_label`), type: 'text', chartable: true },
    { key: 'supplier_name', displayName: i18n.getValue(`${SECTION}.field_supplier_label`), type: 'text', chartable: true },
    { key: 'price_eur', displayName: i18n.getValue(`${SECTION}.details_price`), type: 'text' },
    { key: 'stock_quantity', displayName: i18n.getValue(`${SECTION}.details_total_stock`), type: 'text' },
    { key: 'description', displayName: i18n.getValue(`${SECTION}.details_description`), type: 'text' },
    { key: 'is_active', displayName: i18n.getValue(`${SECTION}.details_is_active`), type: 'boolean', chartable: true, chartPossibleValues: ['1', '0'] },
    { key: 'is_featured', displayName: i18n.getValue(`${SECTION}.details_is_featured`), type: 'boolean', chartable: true, chartPossibleValues: ['1', '0'] },
    { key: 'created_at', displayName: i18n.getValue(`${SECTION}.details_created`), type: 'date', format: 'medium' },
    { key: 'updated_at', displayName: i18n.getValue(`${SECTION}.details_updated`), type: 'date', format: 'medium' },
  ];
}
