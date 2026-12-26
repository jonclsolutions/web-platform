/**
 * @file attributes.config.ts
 * @path src/app/apps/shop/admin/attributes/attributes.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Toolbar, columns and filters of the list of attributes.
 * @dependencies core-providers, record-history
 */

import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { authorshipColumns, authorshipFilterColumns } from '../../../../admin/components/record-history/record-history';

const SECTION = 'shop-attributes';
/** Text of the section. */
const tr = (i18n: AdminLocalizationService, key: string) => i18n.getValue(`${SECTION}.${key}`);

/** @description Actions of the page. */
export function createAttributeToolbarButtons(i18n: AdminLocalizationService, canCreate: boolean): Core.Button[] {
  return [
    { action: 'toggleFilters', label: tr(i18n, 'toolbar_filters'), icon: '', class: 'btn-filter', isActive: false },
    { action: 'handleCreateFormOpened', label: tr(i18n, 'toolbar_new'), icon: '', class: 'btn-create', showIf: canCreate },
    { action: 'exportActiveTable', label: tr(i18n, 'toolbar_export_data'), icon: '', class: 'btn-export', showIf: true },
  ];
}

/** @description Columns of the list. */
export function createAttributeColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'name', header: tr(i18n, 'label_name'), type: 'text', width: 'fit', primary: true, mobile: 'title' },
    { key: 'values_label', header: tr(i18n, 'legend_values'), type: 'text', mobile: 'meta' },
    ...authorshipColumns(i18n),
  ];
}

/** @description Fields of the filter builder (ShopAttributeController::index()). */
export function createAttributeFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  return [
    { key: 'name', header: tr(i18n, 'label_name'), type: 'text', placeholder: '', canSort: true },
    { key: 'created_at', header: tr(i18n, 'col_created'), type: 'date', placeholder: '', canSort: true },
    { key: 'id', header: 'ID', type: 'number', placeholder: '', canSort: true },
    ...authorshipFilterColumns(i18n),
  ];
}

/** @description Columns of the export. */
export function createAttributeDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'id', displayName: 'ID', type: 'text' },
    { key: 'name', displayName: tr(i18n, 'label_name'), type: 'text' },
    { key: 'values_label', displayName: tr(i18n, 'legend_values'), type: 'text' },
    { key: 'created_at', displayName: tr(i18n, 'col_created'), type: 'date', format: 'medium' },
  ];
}
