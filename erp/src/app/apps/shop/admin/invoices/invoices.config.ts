/**
 * @file invoices.config.ts
 * @path src/app/apps/shop/admin/invoices/invoices.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Columns, filters, detail and buttons of the page of the invoices.
 * @dependencies AdminLocalizationService (section shop-invoices)
 */

import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import * as Core from '../../../../shared/imports/core-providers';
import { ORDER_RECORD } from '../shared/order-record';

/** Section of the translations. */
export const SECTION = 'shop-invoices';

const tr = (i18n: AdminLocalizationService, key: string) => i18n.getValue(`${SECTION}.${key}`);

/** @description Row buttons: detail, PDF, sending. An issued document cannot be changed or deleted. */
export function createInvoiceButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: tr(i18n, 'btn_details'), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: tr(i18n, 'btn_pdf'), isActive: true, type: 'neutral_button', action: 'invoice_pdf', icon: 'export' },
    { display_name: '', header_name: tr(i18n, 'btn_send'), isActive: true, type: 'neutral_button', action: 'invoice_send', permission: 'shop-invoices-update', icon: 'mail' },
  ];
}

/** @description Actions of the page. */
export function createInvoiceToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: tr(i18n, 'toolbar_filters'), icon: '', class: 'btn-filter', isActive: false },
    { action: 'openSettings', label: tr(i18n, 'toolbar_settings'), icon: 'settings', class: 'btn-export', showIf: true },
    { action: 'openExport', label: tr(i18n, 'toolbar_accounting_export'), icon: 'export', class: 'btn-export', showIf: true },
    { action: 'exportActiveTable', label: tr(i18n, 'toolbar_export_data'), icon: '', class: 'btn-export', showIf: true },
  ];
}

/** @description Columns of the list. */
export function createInvoiceColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'number', header: tr(i18n, 'col_number'), type: 'text', width: 'fit' },
    { key: 'kind_label', header: tr(i18n, 'col_kind'), type: 'text', mobile: 'meta' },
    { key: 'issued_on', header: tr(i18n, 'col_issued_on'), type: 'date', format: 'mediumDate' },
    { key: 'order_number', header: tr(i18n, 'col_order'), type: 'text', width: 'fit' },
    { key: 'customer', header: tr(i18n, 'col_customer'), type: 'text', mobile: 'meta' },
    { key: 'total_text', header: tr(i18n, 'col_total'), type: 'text', width: 'fit', mobile: 'meta' },
    { key: 'sent_at', header: tr(i18n, 'col_sent_at'), type: 'date', format: 'short' },
  ];
}

/** @description Fields of the filter builder (ShopInvoiceController::filterFields()). */
export function createInvoiceFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  const kinds = ['invoice', 'payment', 'credit'].map(value => ({ value, label: tr(i18n, `kind_${value}`) }));
  return [
    { key: 'kind', header: tr(i18n, 'col_kind'), type: 'select', options: kinds, placeholder: '', canSort: true },
    { key: 'number', header: tr(i18n, 'col_number'), type: 'text', placeholder: '', canSort: true },
    { key: 'order_number', header: tr(i18n, 'col_order'), type: 'text', placeholder: '', canSort: true },
    { key: 'customer', header: tr(i18n, 'col_customer'), type: 'text', placeholder: '', canSort: true },
    { key: 'issued_on', header: tr(i18n, 'col_issued_on'), type: 'date', placeholder: '', canSort: true },
    { key: 'total', header: tr(i18n, 'col_total'), type: 'number', placeholder: '', canSort: true },
    { key: 'currency', header: tr(i18n, 'col_currency'), type: 'text', placeholder: '', canSort: true },
  ];
}

/** @description Detail of a document. */
export function createInvoiceDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'number', displayName: tr(i18n, 'col_number'), type: 'text' },
    { key: 'kind_label', displayName: tr(i18n, 'col_kind'), type: 'text' },
    { key: 'order_number', displayName: tr(i18n, 'col_order'), type: 'text', record: ORDER_RECORD },
    { key: 'customer', displayName: tr(i18n, 'col_customer'), type: 'text' },
    { key: 'issued_on', displayName: tr(i18n, 'col_issued_on'), type: 'date', format: 'mediumDate' },
    { key: 'supplied_on', displayName: tr(i18n, 'details_supplied_on'), type: 'date', format: 'mediumDate' },
    { key: 'due_on', displayName: tr(i18n, 'details_due_on'), type: 'date', format: 'mediumDate', hideEmpty: true },
    { key: 'total_text', displayName: tr(i18n, 'col_total'), type: 'text' },
    { key: 'vat_text', displayName: tr(i18n, 'details_vat'), type: 'text', hideEmpty: true },
    { key: 'sent_at', displayName: tr(i18n, 'col_sent_at'), type: 'date', format: 'medium' },
  ];
}
