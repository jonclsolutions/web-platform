/**
 * @file stock-movements.config.ts
 * @path src/app/apps/shop/admin/stock-movements/stock-movements.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of the page Stock movements: columns, filters, detail and the actions of the page.
 * @dependencies Core interfaces, AdminLocalizationService (section `shop-stock-movements`), stock.models.ts,
 *   record-history.ts (who entered the movement)
 */

import * as Core from '../../../../shared/imports/core-providers';
import { ORDER_RECORD } from '../shared/order-record';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { STOCK_REASONS, STOCK_REASON_TONES, reasonLabel } from '../stock/stock.models';

const SECTION = 'shop-stock-movements';

/** Text of the section. */
const tr = (i18n: AdminLocalizationService, key: string) => i18n.getValue(`${SECTION}.${key}`);

/** @description Actions of the page: filters, export. A movement is never created or changed here. */
export function createMovementToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: tr(i18n, 'toolbar_filters'), icon: '', class: 'btn-filter', isActive: false },
    { action: 'exportActiveTable', label: tr(i18n, 'toolbar_export_data'), icon: '', class: 'btn-export', showIf: true },
  ];
}

/** @description Columns of the book. */
export function createMovementColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'created_at', header: tr(i18n, 'col_created_at'), type: 'date', format: 'medium' },
    { key: 'item_name', header: tr(i18n, 'col_product'), type: 'text', primary: true, mobile: 'title' },
    { key: 'reason_label', header: tr(i18n, 'col_reason'), type: 'text', tones: STOCK_REASON_TONES, toneKey: 'reason' },
    { key: 'pieces_label', header: tr(i18n, 'col_pieces'), type: 'text', width: 'fit', mobile: 'meta' },
    { key: 'stock_after', header: tr(i18n, 'col_stock_after'), type: 'number' },
    { key: 'source', header: tr(i18n, 'col_source'), type: 'text' },
    { key: 'created_by_label', header: tr(i18n, 'col_created_by'), type: 'author' },
  ];
}

/** @description Fields of the filter builder (ShopStockController::movements()). */
export function createMovementFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  const reasons = STOCK_REASONS.map(value => ({ value, label: reasonLabel(i18n, value) }));
  return [
    { key: 'reason', header: tr(i18n, 'col_reason'), type: 'select', options: reasons, placeholder: '', canSort: true },
    { key: 'product_name', header: tr(i18n, 'col_product'), type: 'text', placeholder: '', canSort: true },
    { key: 'sku', header: tr(i18n, 'col_sku'), type: 'text', placeholder: '', canSort: true },
    { key: 'pieces', header: tr(i18n, 'col_pieces'), type: 'number', placeholder: '', canSort: true },
    { key: 'order_number', header: tr(i18n, 'col_order_number'), type: 'text', placeholder: '', canSort: false },
    { key: 'document', header: tr(i18n, 'col_document'), type: 'text', placeholder: '', canSort: true },
    { key: 'created_at', header: tr(i18n, 'col_created_at'), type: 'date', placeholder: '', canSort: true },
  ];
}

/** @description Detail of a movement (and the columns of the export). */
export function createMovementDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'created_at', displayName: tr(i18n, 'col_created_at'), type: 'date', format: 'medium' },
    { key: 'item_name', displayName: tr(i18n, 'col_product'), type: 'text' },
    { key: 'sku', displayName: tr(i18n, 'col_sku'), type: 'text', hideEmpty: true },
    { key: 'reason_label', displayName: tr(i18n, 'col_reason'), type: 'text' },
    { key: 'pieces_label', displayName: tr(i18n, 'col_pieces'), type: 'text' },
    { key: 'stock_after', displayName: tr(i18n, 'col_stock_after'), type: 'text' },
    { key: 'order_number', displayName: tr(i18n, 'col_order_number'), type: 'text', hideEmpty: true, record: ORDER_RECORD },
    { key: 'document', displayName: tr(i18n, 'col_document'), type: 'text', hideEmpty: true },
    { key: 'unit_cost', displayName: tr(i18n, 'col_unit_cost'), type: 'text', hideEmpty: true },
    { key: 'note', displayName: tr(i18n, 'col_note'), type: 'lines', hideEmpty: true },
  ];
}
