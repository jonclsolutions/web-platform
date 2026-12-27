/**
 * @file withdrawals.config.ts
 * @path src/app/apps/shop/admin/withdrawals/withdrawals.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Buttons, columns, filters and the form of the page of the withdrawals from the contract
 *   (texts of the section `shop-withdrawals`). Editable are only the state and the internal note -
 *   what the consumer sent never changes.
 * @dependencies AdminLocalizationService, core-providers (types of the builders)
 */

import * as Core from '../../../../shared/imports/core-providers';
import type { BadgeTones } from '../../../../admin/components/builders/badge-tones';
import { ORDER_RECORD } from '../shared/order-record';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';

const SECTION = 'shop-withdrawals';

/** States of a withdrawal stored by the API (ShopWithdrawal::STATUSES). */
export const WITHDRAWAL_STATUSES = ['new', 'resolved'];

/** Colours of the states. */
const STATUS_TONES: BadgeTones = { new: 'warning', resolved: 'success' };

/** Text of the section. */
const tr = (i18n: AdminLocalizationService, key: string) => i18n.getValue(`${SECTION}.${key}`);

/** @description Options of the state with their translated names. */
export function statusOptions(i18n: AdminLocalizationService): { value: string; label: string }[] {
  return WITHDRAWAL_STATUSES.map(value => ({ value, label: tr(i18n, `status_${value}`) }));
}

/** @description Row buttons: detail, edit (state and note). */
export function createWithdrawalButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: tr(i18n, 'btn_details'), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: tr(i18n, 'btn_edit'), isActive: true, type: 'neutral_button', action: 'edit', permission: 'shop-orders-update', icon: 'edit' },
  ];
}

/** @description Actions of the page: filters, export. */
export function createWithdrawalToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: tr(i18n, 'toolbar_filters'), icon: '', class: 'btn-filter', isActive: false },
    { action: 'exportActiveTable', label: tr(i18n, 'toolbar_export_data'), icon: '', class: 'btn-export', showIf: true },
  ];
}

/** @description Form of a withdrawal: state, the order it belongs to and internal note. */
export function createWithdrawalFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  return [
    { column_name: 'status', label: tr(i18n, 'field_status'), type: 'select', options: statusOptions(i18n), required: true, editable: true, show_in_edit: true, show_in_create: false },
    { column_name: 'linked_order', label: tr(i18n, 'field_linked_order'), placeholder: tr(i18n, 'field_linked_order_placeholder'), type: 'text', required: false, editable: true, show_in_edit: true, show_in_create: false },
    { column_name: 'note', label: tr(i18n, 'field_note'), placeholder: tr(i18n, 'field_note_placeholder'), type: 'textarea', required: false, editable: true, show_in_edit: true, show_in_create: false },
  ];
}

/** @description Columns of the list; the state by its translated name (mapListRow()). */
export function createWithdrawalColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: tr(i18n, 'col_id'), type: 'text' },
    { key: 'created_at', header: tr(i18n, 'col_created_at'), type: 'date', format: 'medium' },
    { key: 'order_number', header: tr(i18n, 'col_order_number'), type: 'text', width: 'fit', primary: true },
    { key: 'name', header: tr(i18n, 'col_name'), type: 'text', mobile: 'meta' },
    { key: 'matched', header: tr(i18n, 'col_matched'), type: 'boolean' },
    { key: 'refund_by', header: tr(i18n, 'col_refund_by'), type: 'date', format: 'mediumDate', mobile: 'meta' },
    { key: 'status_label', header: tr(i18n, 'field_status'), type: 'text', tones: STATUS_TONES, toneKey: 'status' },
  ];
}

/** @description Fields of the filter builder (ShopWithdrawalController::filterFields()). */
export function createWithdrawalFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  return [
    { key: 'status', header: tr(i18n, 'field_status'), type: 'select', options: statusOptions(i18n), placeholder: '', canSort: true },
    { key: 'order_number', header: tr(i18n, 'col_order_number'), type: 'text', placeholder: '', canSort: true },
    { key: 'name', header: tr(i18n, 'col_name'), type: 'text', placeholder: '', canSort: true },
    { key: 'email', header: tr(i18n, 'details_email'), type: 'text', placeholder: '', canSort: true },
    { key: 'created_at', header: tr(i18n, 'col_created_at'), type: 'date', placeholder: '', canSort: true },
    { key: 'id', header: tr(i18n, 'col_id'), type: 'number', placeholder: '', canSort: true },
  ];
}

/** @description Detail of a withdrawal. */
export function createWithdrawalDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'created_at', displayName: tr(i18n, 'col_created_at'), type: 'date', format: 'medium' },
    { key: 'order_number', displayName: tr(i18n, 'col_order_number'), type: 'text', record: ORDER_RECORD },
    { key: 'matched', displayName: tr(i18n, 'details_matched'), type: 'boolean' },
    { key: 'linked_order', displayName: tr(i18n, 'field_linked_order'), type: 'text' },
    { key: 'suggested', displayName: tr(i18n, 'details_suggested'), type: 'text', hideEmpty: true },
    { key: 'name', displayName: tr(i18n, 'col_name'), type: 'text' },
    { key: 'email', displayName: tr(i18n, 'details_email'), type: 'text' },
    { key: 'scope', displayName: tr(i18n, 'details_scope'), type: 'text' },
    { key: 'refund_by', displayName: tr(i18n, 'col_refund_by'), type: 'date', format: 'mediumDate' },
    { key: 'status', displayName: tr(i18n, 'field_status'), type: 'text' },
    { key: 'resolved_at', displayName: tr(i18n, 'details_resolved_at'), type: 'date', format: 'medium' },
  ];
}
