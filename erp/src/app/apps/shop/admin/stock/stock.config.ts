/**
 * @file stock.config.ts
 * @path src/app/apps/shop/admin/stock/stock.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of the page Stock: columns, filters, export columns and the actions of the page.
 * @dependencies Core interfaces, AdminLocalizationService (section `shop-stock`)
 */

import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import type { BadgeTones } from '../../../../admin/components/builders/badge-tones';

const SECTION = 'shop-stock';

/** Tones of the state of an item. */
const STATE_TONES: BadgeTones = { sold_out: 'danger', low: 'warning', ok: 'success', inactive: 'neutral' };

/** Text of the section. */
const tr = (i18n: AdminLocalizationService, key: string) => i18n.getValue(`${SECTION}.${key}`);

/** @description Actions of the page: receipt and transfer between warehouses (their permissions), filters, export. */
export function createStockToolbarButtons(i18n: AdminLocalizationService, canUpdate: boolean, canTransfer = false): Core.Button[] {
  return [
    { action: 'toggleFilters', label: tr(i18n, 'toolbar_filters'), icon: '', class: 'btn-filter', isActive: false },
    { action: 'openReceipt', label: tr(i18n, 'toolbar_receipt'), icon: '', class: 'btn-neutral', showIf: canUpdate },
    { action: 'openTransfer', label: tr(i18n, 'toolbar_transfer'), icon: '', class: 'btn-neutral', showIf: canTransfer },
    { action: 'exportActiveTable', label: tr(i18n, 'toolbar_export_data'), icon: '', class: 'btn-export', showIf: true },
  ];
}

/** @description Columns of the overview; the numbers are explained in the window of an item and in the help. */
export function createStockColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'product_name', header: tr(i18n, 'col_product'), type: 'text', primary: true, mobile: 'title' },
    { key: 'variant_name', header: tr(i18n, 'col_variant'), type: 'text', width: 'fit', mobile: 'meta' },
    { key: 'sku', header: tr(i18n, 'col_sku'), type: 'text', width: 'fit' },
    { key: 'available', header: tr(i18n, 'col_available'), type: 'number', mobile: 'meta' },
    { key: 'reserved', header: tr(i18n, 'col_reserved'), type: 'number' },
    { key: 'physical', header: tr(i18n, 'col_physical'), type: 'number' },
    { key: 'on_the_way', header: tr(i18n, 'col_on_the_way'), type: 'number' },
    { key: 'state_label', header: tr(i18n, 'col_state'), type: 'text', tones: STATE_TONES, toneKey: 'state' },
  ];
}

/** @description Fields of the filter builder (ShopStockController::index()). */
export function createStockFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  return [
    { key: 'low_stock', quick: true, header: tr(i18n, 'col_state'), type: 'select', options: [{ value: 'true', label: tr(i18n, 'filter_low_only') }], placeholder: tr(i18n, 'filter_all'), canSort: false },
    { key: 'product_name', header: tr(i18n, 'col_product'), type: 'text', placeholder: '', canSort: true },
    { key: 'available', header: tr(i18n, 'col_available'), type: 'number', placeholder: '', canSort: true },
    { key: 'reserved', header: tr(i18n, 'col_reserved'), type: 'hidden', placeholder: '', canSort: true },
    { key: 'sku', header: tr(i18n, 'col_sku'), type: 'hidden', placeholder: '', canSort: true },
    {
      key: 'is_active', header: tr(i18n, 'filter_is_active'), type: 'select',
      options: [{ value: '1', label: i18n.getValue('shared.yes') }, { value: '0', label: i18n.getValue('shared.no') }], placeholder: '', canSort: false,
    },
  ];
}

/** @description Columns of the export. */
export function createStockDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'product_name', displayName: tr(i18n, 'col_product'), type: 'text' },
    { key: 'variant_name', displayName: tr(i18n, 'col_variant'), type: 'text' },
    { key: 'sku', displayName: tr(i18n, 'col_sku'), type: 'text' },
    { key: 'available', displayName: tr(i18n, 'col_available'), type: 'text' },
    { key: 'reserved', displayName: tr(i18n, 'col_reserved'), type: 'text' },
    { key: 'physical', displayName: tr(i18n, 'col_physical'), type: 'text' },
    { key: 'on_the_way', displayName: tr(i18n, 'col_on_the_way'), type: 'text' },
    { key: 'warning_level', displayName: tr(i18n, 'col_warning_level'), type: 'text' },
  ];
}
