/**
 * @file purchase-orders.config.ts
 * @path src/app/apps/shop/admin/purchase-orders/purchase-orders.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Actions, columns and filters of the page of the orders at the suppliers (texts of the section `shop-purchase-orders`).
 * @dependencies Core interfaces, AdminLocalizationService, purchase-orders.models.ts
 */

import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { PURCHASE_STATUSES, PURCHASE_TONES } from './purchase-orders.models';

const SECTION = 'shop-purchase-orders';

/** Text of the section. */
const tr = (i18n: AdminLocalizationService, key: string) => i18n.getValue(`${SECTION}.${key}`);

/** @description Actions of the page: a new order (its permission), filters, export. */
export function createPurchaseToolbarButtons(i18n: AdminLocalizationService, canUpdate: boolean): Core.Button[] {
  return [
    { action: 'toggleFilters', label: tr(i18n, 'toolbar_filters'), icon: '', class: 'btn-filter', isActive: false },
    { action: 'handleCreateFormOpened', label: tr(i18n, 'toolbar_new'), icon: '', class: 'btn-create', showIf: canUpdate },
    { action: 'exportActiveTable', label: tr(i18n, 'toolbar_export_data'), icon: '', class: 'btn-export', showIf: true },
  ];
}

/** @description Columns of the list. */
export function createPurchaseColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'number', header: tr(i18n, 'col_number'), type: 'text', width: 'fit', primary: true, mobile: 'title' },
    { key: 'supplier_name', header: tr(i18n, 'col_supplier'), type: 'text', mobile: 'meta' },
    { key: 'status_label', header: tr(i18n, 'col_status'), type: 'text', tones: PURCHASE_TONES, toneKey: 'status' },
    { key: 'progress', header: tr(i18n, 'col_progress'), type: 'text', width: 'fit' },
    { key: 'expected_label', header: tr(i18n, 'col_expected_on'), type: 'text', width: 'fit', mobile: 'meta' },
    { key: 'cost_label', header: tr(i18n, 'total'), type: 'text', width: 'fit' },
    { key: 'created_at', header: tr(i18n, 'col_created_at'), type: 'date', format: 'mediumDate' },
    { key: 'created_by_label', header: tr(i18n, 'col_created_by'), type: 'author', mobile: false },
  ];
}

/** @description Fields of the filter builder (ShopPurchaseOrderController::filterFields()). */
export function createPurchaseFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  return [
    { key: 'status', header: tr(i18n, 'col_status'), type: 'select', options: PURCHASE_STATUSES.map(value => ({ value, label: tr(i18n, `status_${value}`) })), placeholder: '', canSort: true },
    { key: 'supplier_name', header: tr(i18n, 'col_supplier'), type: 'text', placeholder: '', canSort: true },
    { key: 'number', header: tr(i18n, 'col_number'), type: 'text', placeholder: '', canSort: true },
    { key: 'expected_on', header: tr(i18n, 'col_expected_on'), type: 'date', placeholder: '', canSort: true },
    { key: 'created_at', header: tr(i18n, 'col_created_at'), type: 'date', placeholder: '', canSort: true },
  ];
}

/** @description Columns of the export. */
export function createPurchaseDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'number', displayName: tr(i18n, 'col_number'), type: 'text' },
    { key: 'supplier_name', displayName: tr(i18n, 'col_supplier'), type: 'text' },
    { key: 'status_label', displayName: tr(i18n, 'col_status'), type: 'text' },
    { key: 'pieces', displayName: tr(i18n, 'label_quantity'), type: 'text' },
    { key: 'received_pieces', displayName: tr(i18n, 'label_came'), type: 'text' },
    { key: 'total_cost', displayName: tr(i18n, 'total'), type: 'text' },
    { key: 'expected_on', displayName: tr(i18n, 'col_expected_on'), type: 'text' },
    { key: 'ordered_at', displayName: tr(i18n, 'col_ordered_at'), type: 'date', format: 'medium' },
    { key: 'closed_at', displayName: tr(i18n, 'col_closed_at'), type: 'date', format: 'medium' },
    { key: 'note', displayName: tr(i18n, 'label_note'), type: 'text' },
  ];
}
