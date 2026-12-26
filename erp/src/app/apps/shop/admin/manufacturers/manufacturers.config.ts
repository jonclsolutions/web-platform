/**
 * @file manufacturers.config.ts
 * @path src/app/apps/shop/admin/manufacturers/manufacturers.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Toolbar, form, columns and filters of the manufacturers.
 */

import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { authorshipColumns, authorshipFilterColumns } from '../../../../admin/components/record-history/record-history';

/** Translation section of the page. */
export const SECTION = 'shop-manufacturers';
/** Cached choice of the manufacturers in the form of a product. */
export const MANUFACTURERS_CACHE_KEY = 'shop-products:manufacturers';
/** E-mail or a web address - the same rule as in the API. */
const ADDRESS_PATTERN = '^([^\\s@]+@[^\\s@]+\\.[^\\s@]{2,}|https?://\\S+\\.\\S+)$';

const tr = (i18n: AdminLocalizationService, key: string): string => i18n.getValue(`${SECTION}.${key}`);
/** Yes / no choice. */
const yesNo = (i18n: AdminLocalizationService) => [
  { value: '0', label: i18n.getValue('shared.no') },
  { value: '1', label: i18n.getValue('shared.yes') },
];

/** @description Buttons of a row. */
export function createManufacturerButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: tr(i18n, 'btn_details'), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: tr(i18n, 'btn_edit'), isActive: true, type: 'neutral_button', action: 'edit', permission: 'shop-products-update', icon: 'edit' },
    { display_name: '', header_name: tr(i18n, 'btn_delete'), isActive: true, type: 'delete_button', action: 'delete', permission: 'shop-products-delete', icon: 'delete' },
  ];
}

/** @description Toolbar of the page. */
export function createManufacturerToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: tr(i18n, 'toolbar_filters'), icon: '', class: 'btn-filter', isActive: false },
    { action: 'handleCreateFormOpened', label: tr(i18n, 'toolbar_create_record'), icon: '', class: 'btn-create', showIf: true, permission: 'shop-products-create' },
    { action: 'exportActiveTable', label: tr(i18n, 'toolbar_export_data'), icon: '', class: 'btn-export', showIf: true },
    { action: 'toggleTable', label: tr(i18n, 'toolbar_show_trash'), icon: '', class: 'btn-trash', permission: 'view-deleted' },
  ];
}

/** @description Form with the responsible person (the page leaves it out for a manufacturer in the EU). */
export function createManufacturerFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  const always = { editable: true, show_in_edit: true, show_in_create: true };
  const text = (name: string, extra: Partial<Core.InputDefinition> = {}): Core.InputDefinition => ({
    column_name: name, label: tr(i18n, `field_${name}`), type: 'text', required: true, ...always, ...extra,
  });
  const address = { placeholder: tr(i18n, 'address_placeholder'), errorMessage: tr(i18n, 'address_error') };
  const contact = { placeholder: 'info@vyrobce.cz', pattern: ADDRESS_PATTERN, errorMessage: tr(i18n, 'contact_error') };
  return [
    text('name', { errorMessage: tr(i18n, 'name_error') }),
    text('address', { ...address, hint: tr(i18n, 'address_hint') }),
    text('contact', { ...contact, hint: tr(i18n, 'contact_hint') }),
    text('outside_eu', { type: 'select', options: yesNo(i18n), hint: tr(i18n, 'outside_eu_hint') }),
    text('eu_person_name', { errorMessage: tr(i18n, 'name_error'), hint: tr(i18n, 'eu_person_hint') }),
    text('eu_person_address', address),
    text('eu_person_contact', contact),
    text('notes', { type: 'textarea', required: false }),
  ];
}

/** @description Columns of the list. */
export function createManufacturerColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: tr(i18n, 'col_id'), type: 'text' },
    { key: 'name', header: tr(i18n, 'field_name'), type: 'text' },
    { key: 'address', header: tr(i18n, 'field_address'), type: 'text' },
    { key: 'contact', header: tr(i18n, 'field_contact'), type: 'text' },
    { key: 'outside_eu', header: tr(i18n, 'field_outside_eu'), type: 'boolean' },
    { key: 'products_count', header: tr(i18n, 'col_products'), type: 'text', width: 'fit' },
    ...authorshipColumns(i18n),
  ];
}

/** @description Columns of the trash. */
export function createManufacturerTrashColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: tr(i18n, 'col_id'), type: 'text' },
    { key: 'name', header: tr(i18n, 'field_name'), type: 'text' },
    { key: 'deleted_at', header: tr(i18n, 'col_deleted'), type: 'date', format: 'short' },
  ];
}

/** @description Fields of the filter builder (ShopManufacturerController::filterFields() of the API). */
export function createManufacturerFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  return [
    { key: 'name', header: tr(i18n, 'field_name'), type: 'text', placeholder: '', canSort: true },
    { key: 'address', header: tr(i18n, 'field_address'), type: 'text', placeholder: '', canSort: true },
    { key: 'contact', header: tr(i18n, 'field_contact'), type: 'text', placeholder: '', canSort: true },
    { key: 'outside_eu', header: tr(i18n, 'field_outside_eu'), type: 'select', options: yesNo(i18n), placeholder: '', canSort: true },
    { key: 'eu_person_name', header: tr(i18n, 'field_eu_person_name'), type: 'text', placeholder: '', canSort: true },
    { key: 'created_at', header: tr(i18n, 'col_created'), type: 'date', placeholder: '', canSort: true },
    { key: 'id', header: tr(i18n, 'col_id'), type: 'number', placeholder: '', canSort: true },
    ...authorshipFilterColumns(i18n),
  ];
}

/** @description Detail of a manufacturer. */
export function createManufacturerDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'id', displayName: tr(i18n, 'col_id'), type: 'text' },
    ...['name', 'address', 'contact'].map(key => ({ key, displayName: tr(i18n, `field_${key}`), type: 'text' as const })),
    { key: 'outside_eu', displayName: tr(i18n, 'field_outside_eu'), type: 'boolean' },
    ...['eu_person_name', 'eu_person_address', 'eu_person_contact', 'notes'].map(key => ({ key, displayName: tr(i18n, `field_${key}`), type: 'text' as const })),
    { key: 'products_count', displayName: tr(i18n, 'col_products'), type: 'text' },
    { key: 'created_at', displayName: tr(i18n, 'col_created'), type: 'date', format: 'medium' },
    { key: 'updated_at', displayName: tr(i18n, 'col_updated'), type: 'date', format: 'medium' },
  ];
}
