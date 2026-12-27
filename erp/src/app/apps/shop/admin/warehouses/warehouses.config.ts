/**
 * @file warehouses.config.ts
 * @path src/app/apps/shop/admin/warehouses/warehouses.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Toolbar, form, columns and filters of the warehouses and stores.
 */

import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { authorshipColumns } from '../../../../admin/components/record-history/record-history';

/** Translation section of the page. */
export const SECTION = 'shop-warehouses';

const tr = (i18n: AdminLocalizationService, key: string): string => i18n.getValue(`${SECTION}.${key}`);
/** Yes / no choice. */
const yesNo = (i18n: AdminLocalizationService) => [
  { value: '0', label: i18n.getValue('shared.no') },
  { value: '1', label: i18n.getValue('shared.yes') },
];
/** Kinds of the places. */
const types = (i18n: AdminLocalizationService) => ['warehouse', 'store'].map(value => ({ value, label: tr(i18n, `type_${value}`) }));

/** @description Buttons of a row. */
export function createWarehouseButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: tr(i18n, 'btn_details'), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: tr(i18n, 'btn_edit'), isActive: true, type: 'neutral_button', action: 'edit', permission: 'shop-warehouses-update', icon: 'edit' },
    { display_name: '', header_name: tr(i18n, 'btn_delete'), isActive: true, type: 'delete_button', action: 'delete', permission: 'shop-warehouses-update', icon: 'delete', visibleWhen: item => !item.is_main },
  ];
}

/** @description Toolbar of the page. */
export function createWarehouseToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'handleCreateFormOpened', label: tr(i18n, 'toolbar_create_record'), icon: '', class: 'btn-create', showIf: true, permission: 'shop-warehouses-update' },
    { action: 'toggleTable', label: tr(i18n, 'toolbar_show_trash'), icon: '', class: 'btn-trash', permission: 'view-deleted' },
  ];
}

/** @description Form of a place; opening hours, phone and the pickup only for a store (the page leaves them out). */
export function createWarehouseFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  const field = (name: string, extra: Partial<Core.InputDefinition> = {}): Core.InputDefinition => ({
    column_name: name, label: tr(i18n, `field_${name}`), type: 'text', required: false, editable: true, show_in_edit: true, show_in_create: true, ...extra,
  });
  return [
    field('name', { required: true, placeholder: tr(i18n, 'name_placeholder'), errorMessage: tr(i18n, 'name_error') }),
    field('type', { type: 'select', required: true, options: types(i18n), hint: tr(i18n, 'type_hint') }),
    field('address', { placeholder: tr(i18n, 'address_placeholder') }),
    field('pickup', { type: 'select', required: true, options: yesNo(i18n), hint: tr(i18n, 'pickup_hint') }),
    field('opening_hours', { placeholder: tr(i18n, 'opening_hours_placeholder') }),
    field('phone'),
    field('sort_order', { type: 'number', hint: tr(i18n, 'sort_order_hint') }),
    field('user_ids', { type: 'multiselect', options: [], hint: tr(i18n, 'user_ids_hint') }),
    field('notes', { type: 'textarea' }),
  ];
}

/** Fields only a store has. */
export const STORE_FIELDS = ['pickup', 'opening_hours', 'phone'];

/** @description Columns of the list. */
export function createWarehouseColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'name', header: tr(i18n, 'field_name'), type: 'text', primary: true, mobile: 'title' },
    { key: 'type_label', header: tr(i18n, 'field_type'), type: 'text', mobile: 'meta' },
    { key: 'address', header: tr(i18n, 'field_address'), type: 'text' },
    { key: 'pieces', header: tr(i18n, 'col_pieces'), type: 'number', mobile: 'meta' },
    { key: 'pickup', header: tr(i18n, 'field_pickup'), type: 'boolean' },
    { key: 'sort_order', header: tr(i18n, 'field_sort_order'), type: 'number' },
    { key: 'users_text', header: tr(i18n, 'field_user_ids'), type: 'text' },
    ...authorshipColumns(i18n),
  ];
}

/** @description Columns of the trash. */
export function createWarehouseTrashColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: 'ID', type: 'text' },
    { key: 'name', header: tr(i18n, 'field_name'), type: 'text' },
    { key: 'deleted_at', header: tr(i18n, 'col_deleted'), type: 'date', format: 'short' },
  ];
}

/** @description Detail of a place. */
export function createWarehouseDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    ...['name', 'type', 'address'].map(key => ({ key, displayName: tr(i18n, `field_${key}`), type: 'text' as const })),
    { key: 'pickup', displayName: tr(i18n, 'field_pickup'), type: 'boolean' },
    ...['opening_hours', 'phone', 'notes'].map(key => ({ key, displayName: tr(i18n, `field_${key}`), type: 'text' as const, hideEmpty: true })),
    { key: 'users_text', displayName: tr(i18n, 'field_user_ids'), type: 'text', hideEmpty: true },
    { key: 'sort_order', displayName: tr(i18n, 'field_sort_order'), type: 'text' },
    { key: 'created_at', displayName: tr(i18n, 'col_created'), type: 'date', format: 'medium' },
    { key: 'updated_at', displayName: tr(i18n, 'col_updated'), type: 'date', format: 'medium' },
  ];
}
