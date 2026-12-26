/**
 * @file complaints.config.ts
 * @path src/app/apps/shop/admin/complaints/complaints.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Actions, columns and filters of the page of the complaints (texts of the section `shop-complaints`).
 * @dependencies Core interfaces, AdminLocalizationService, complaints.models.ts
 */

import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { COMPLAINT_TONES, RESOLUTIONS } from './complaints.models';

const SECTION = 'shop-complaints';

/** Text of the section. */
const tr = (i18n: AdminLocalizationService, key: string) => i18n.getValue(`${SECTION}.${key}`);

/** @description Actions of the page: a new complaint (its permission), filters, export. */
export function createComplaintToolbarButtons(i18n: AdminLocalizationService, canUpdate: boolean): Core.Button[] {
  return [
    { action: 'toggleFilters', label: tr(i18n, 'toolbar_filters'), icon: '', class: 'btn-filter', isActive: false },
    { action: 'handleCreateFormOpened', label: tr(i18n, 'toolbar_new'), icon: '', class: 'btn-create', showIf: canUpdate },
    { action: 'exportActiveTable', label: tr(i18n, 'toolbar_export_data'), icon: '', class: 'btn-export', showIf: true },
  ];
}

/** @description Columns of the list. */
export function createComplaintColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'number', header: tr(i18n, 'col_number'), type: 'text', width: 'fit', primary: true, mobile: 'title' },
    { key: 'product_name', header: tr(i18n, 'col_goods'), type: 'text', mobile: 'meta' },
    { key: 'name', header: tr(i18n, 'col_name'), type: 'text' },
    { key: 'order_number', header: tr(i18n, 'label_order'), type: 'text', width: 'fit' },
    { key: 'received_label', header: tr(i18n, 'col_received_on'), type: 'text', width: 'fit' },
    { key: 'due_label', header: tr(i18n, 'col_due_on'), type: 'text', width: 'fit', mobile: 'meta' },
    { key: 'state_label', header: tr(i18n, 'col_status'), type: 'text', tones: COMPLAINT_TONES, toneKey: 'state' },
  ];
}

/** @description Fields of the filter builder (ShopComplaintController::filterFields()). */
export function createComplaintFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  return [
    { key: 'status', header: tr(i18n, 'col_status'), type: 'select', options: ['open', 'resolved'].map(value => ({ value, label: tr(i18n, `state_${value}`) })), placeholder: '', canSort: true },
    { key: 'resolution', header: tr(i18n, 'label_resolution'), type: 'select', options: RESOLUTIONS.map(value => ({ value, label: tr(i18n, `demand_${value}`) })), placeholder: '', canSort: true },
    { key: 'number', header: tr(i18n, 'col_number'), type: 'text', placeholder: '', canSort: true },
    { key: 'order_number', header: tr(i18n, 'label_order'), type: 'text', placeholder: '', canSort: true },
    { key: 'name', header: tr(i18n, 'col_name'), type: 'text', placeholder: '', canSort: true },
    { key: 'email', header: tr(i18n, 'label_email'), type: 'text', placeholder: '', canSort: true },
    { key: 'product_name', header: tr(i18n, 'col_goods'), type: 'text', placeholder: '', canSort: true },
    { key: 'received_on', header: tr(i18n, 'col_received_on'), type: 'date', placeholder: '', canSort: true },
    { key: 'due_on', header: tr(i18n, 'col_due_on'), type: 'date', placeholder: '', canSort: true },
  ];
}

/** @description Columns of the export. */
export function createComplaintDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  const text = (key: string, label: string): Core.ItemDetailsColumns => ({ key, displayName: tr(i18n, label), type: 'text' });
  return [
    text('number', 'col_number'), text('order_number', 'label_order'), text('product_name', 'col_goods'), text('quantity', 'label_quantity'), text('name', 'col_name'),
    text('email', 'label_email'), text('phone', 'label_phone'), text('description', 'label_description'), text('demand_label', 'label_demand'), text('received_on', 'col_received_on'),
    text('due_on', 'col_due_on'), text('state_label', 'col_status'), text('resolution_label', 'label_resolution'), text('statement', 'label_statement'),
    { key: 'resolved_at', displayName: tr(i18n, 'label_resolved_at'), type: 'date', format: 'medium' }, text('note', 'label_note'),
  ];
}
