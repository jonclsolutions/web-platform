/**
 * @file stocktakes.config.ts
 * @path src/app/apps/shop/admin/stocktakes/stocktakes.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of the page Stock-taking: columns, filters, export columns and the actions of the page.
 * @dependencies Core interfaces, AdminLocalizationService (section `shop-stocktakes`), stocktakes.models.ts
 */

import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { STOCKTAKE_STATUSES, STOCKTAKE_TONES } from './stocktakes.models';

const SECTION = 'shop-stocktakes';

/** Text of the section. */
const tr = (i18n: AdminLocalizationService, key: string) => i18n.getValue(`${SECTION}.${key}`);

/** @description Actions of the page: a new stock-taking (its permission), filters, export. */
export function createStocktakeToolbarButtons(i18n: AdminLocalizationService, canUpdate: boolean): Core.Button[] {
  return [
    { action: 'toggleFilters', label: tr(i18n, 'toolbar_filters'), icon: '', class: 'btn-filter', isActive: false },
    { action: 'handleCreateFormOpened', label: tr(i18n, 'toolbar_start'), icon: '', class: 'btn-create', showIf: canUpdate },
    { action: 'exportActiveTable', label: tr(i18n, 'toolbar_export_data'), icon: '', class: 'btn-export', showIf: true },
  ];
}

/** @description Columns of the list. */
export function createStocktakeColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'name', header: tr(i18n, 'col_name'), type: 'text', primary: true, mobile: 'title' },
    { key: 'status_label', header: tr(i18n, 'col_status'), type: 'text', tones: STOCKTAKE_TONES, toneKey: 'status' },
    { key: 'progress', header: tr(i18n, 'col_progress'), type: 'text', width: 'fit', mobile: 'meta' },
    { key: 'difference_count', header: tr(i18n, 'col_differences'), type: 'number' },
    { key: 'created_at', header: tr(i18n, 'col_created_at'), type: 'date', format: 'medium' },
    { key: 'closed_at', header: tr(i18n, 'col_closed_at'), type: 'date', format: 'medium' },
    { key: 'created_by_label', header: tr(i18n, 'col_created_by'), type: 'author', mobile: false },
  ];
}

/** @description Fields of the filter builder (ShopStocktakeController::index()). */
export function createStocktakeFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  return [
    { key: 'status', header: tr(i18n, 'col_status'), type: 'select', options: STOCKTAKE_STATUSES.map(value => ({ value, label: tr(i18n, `status_${value}`) })), placeholder: '', canSort: true },
    { key: 'name', header: tr(i18n, 'col_name'), type: 'text', placeholder: '', canSort: true },
    { key: 'created_at', header: tr(i18n, 'col_created_at'), type: 'date', placeholder: '', canSort: true },
  ];
}

/** @description Columns of the export. */
export function createStocktakeDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'name', displayName: tr(i18n, 'col_name'), type: 'text' },
    { key: 'status_label', displayName: tr(i18n, 'col_status'), type: 'text' },
    { key: 'progress', displayName: tr(i18n, 'col_progress'), type: 'text' },
    { key: 'difference_count', displayName: tr(i18n, 'col_differences'), type: 'text' },
    { key: 'created_at', displayName: tr(i18n, 'col_created_at'), type: 'date', format: 'medium' },
    { key: 'closed_at', displayName: tr(i18n, 'col_closed_at'), type: 'date', format: 'medium' },
    { key: 'note', displayName: tr(i18n, 'label_note'), type: 'text' },
  ];
}
