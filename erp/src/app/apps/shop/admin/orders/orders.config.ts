/**
 * @file orders.config.ts
 * @path src/app/apps/shop/admin/orders/orders.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Static-turned-dynamic configuration for shop order management.
 */
import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { mapLabeledOptions } from '../../../../admin/components/builders/labeled-options';
import { RowButton } from '../../../../admin/components/builders/row-button-builder/row-button';
import { BadgeTones } from '../../../../admin/components/builders/badge-tones';
import { authorshipColumns, authorshipFilterColumns } from '../../../../admin/components/record-history/record-history';
import { SHOP_CURRENCIES } from '../shared/currency-prices';

const SECTION = 'shop-orders';

export const STATUS_VALUES: string[] = ['pending', 'confirmed', 'processing', 'shipped', 'delivered', 'canceled', 'returned'];

export const PAYMENT_STATUS_VALUES: string[] = ['pending', 'paid', 'failed', 'refunded', 'cod', 'unpaid'];

/** Tones of the order statuses (coloured labels of the table, badge-tones.ts). */
export const ORDER_STATUS_TONES: BadgeTones = {
  pending: 'warning',
  confirmed: 'info',
  processing: 'info',
  shipped: 'info',
  delivered: 'success',
  canceled: 'neutral',
  returned: 'neutral',
};

/** Tones of the payment statuses: waiting = warning, paid = success, failed / unpaid = danger; `due` = paid with a difference to settle. */
export const PAYMENT_STATUS_TONES: BadgeTones = {
  pending: 'warning',
  paid: 'success',
  failed: 'danger',
  refunded: 'neutral',
  cod: 'info',
  unpaid: 'danger',
  due: 'warning',
};

/** Tones of the states of an online payment. */
export const ONLINE_PAYMENT_TONES: BadgeTones = {
  open: 'warning',
  processing: 'info',
  paid: 'success',
  expired: 'neutral',
  failed: 'danger',
};

const STATUS_LABEL_KEYS: Record<string, string> = {
  pending: 'status_pending',
  confirmed: 'status_confirmed',
  processing: 'status_processing',
  shipped: 'status_shipped',
  delivered: 'status_delivered',
  canceled: 'status_canceled',
  returned: 'status_returned',
};

const PAYMENT_STATUS_LABEL_KEYS: Record<string, string> = {
  pending: 'payment_status_pending',
  paid: 'payment_status_paid',
  failed: 'payment_status_failed',
  refunded: 'payment_status_refunded',
  cod: 'payment_status_cod',
  unpaid: 'payment_status_unpaid',
};

export function createStatusOptions(i18n: AdminLocalizationService) {
  return mapLabeledOptions(SECTION, STATUS_VALUES, STATUS_LABEL_KEYS, i18n);
}

export function createPaymentStatusOptions(i18n: AdminLocalizationService) {
  return mapLabeledOptions(SECTION, PAYMENT_STATUS_VALUES, PAYMENT_STATUS_LABEL_KEYS, i18n);
}

export function createToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: i18n.getValue(`${SECTION}.toolbar_filters`), icon: '', class: 'btn-filter', isActive: false },
    { action: 'handleCreateFormOpened', label: i18n.getValue(`${SECTION}.toolbar_create_record`), icon: '', class: 'btn-create', showIf: true, permission: 'shop-orders-create' },
    { action: 'openEmailTemplateEditor', label: i18n.getValue(`${SECTION}.toolbar_edit_email_template`), icon: '', class: 'btn-neutral', showIf: true, permission: 'shop-orders-update' },
    { action: 'openUnpaidSettings', label: i18n.getValue(`${SECTION}.toolbar_unpaid_orders`), icon: '', class: 'btn-neutral', showIf: true, permission: 'shop-orders-update' },
    { action: 'openGraphBuilder', label: i18n.getValue(`${SECTION}.toolbar_generate_reports`), icon: '', class: 'btn-neutral', showIf: true, permission: 'shop-view-reports' },
    { action: 'exportActiveTable', label: i18n.getValue(`${SECTION}.toolbar_export_data`), icon: '', class: 'btn-export', showIf: true },
  ];
}

export function createOrderButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_details`), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_edit`), isActive: true, type: 'neutral_button', action: 'edit', permission: 'shop-orders-update', icon: 'edit' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_delete`), isActive: true, type: 'delete_button', action: 'delete', permission: 'shop-orders-delete', icon: 'delete' },
  ];
}

export function createOrderColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    { key: 'order_number', header: i18n.getValue(`${SECTION}.col_order_number`), type: 'text', width: 'fit' },
    { key: 'contact.full_name', header: i18n.getValue(`${SECTION}.col_customer`), type: 'text', width: 'fit', mobile: 'meta' },
    { key: 'status_label', header: i18n.getValue(`${SECTION}.col_status`), type: 'text', tones: ORDER_STATUS_TONES, toneKey: 'status' },
    { key: 'payment_status_label', header: i18n.getValue(`${SECTION}.col_payment`), type: 'text', tones: PAYMENT_STATUS_TONES, toneKey: 'payment_tone' },
    { key: 'shipping_method.name', header: i18n.getValue(`${SECTION}.details_shipping`), type: 'text' },
    { key: 'final_amount', header: i18n.getValue(`${SECTION}.col_total`), type: 'currency', currencyKey: 'currency', mobile: 'meta' },
    { key: 'created_at', header: i18n.getValue(`${SECTION}.col_created`), type: 'date', format: 'short' },
    // who created / changed the record last (issue #82)
    ...authorshipColumns(i18n),
  ];
}

export function createTrashOrderColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    { key: 'order_number', header: i18n.getValue(`${SECTION}.col_order_number`), type: 'text', width: 'fit' },
    { key: 'contact.full_name', header: i18n.getValue(`${SECTION}.col_customer`), type: 'text', width: 'fit' },
    { key: 'deleted_at', header: i18n.getValue(`${SECTION}.col_deleted`), type: 'date', format: 'short' },
  ];
}

export function createFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  // Fields of the filter builder (ShopOrderController::filterFields() of the API); the full-text
  // search is the builder's own field. The total and the day are one field each (= > ≥ < ≤) -
  // the old pairs od / do and the fields the API ignored are gone (filter audit A-01).
  return [
    { key: 'status', header: i18n.getValue(`${SECTION}.filter_order_status_label`), type: 'select', options: createStatusOptions(i18n), placeholder: i18n.getValue(`${SECTION}.filter_order_status_placeholder`), canSort: true },
    { key: 'payment_status', header: i18n.getValue(`${SECTION}.filter_payment_status_label`), type: 'select', options: createPaymentStatusOptions(i18n), placeholder: i18n.getValue(`${SECTION}.filter_payment_status_placeholder`), canSort: true },
    // The options come with the choices of the form (OrdersComponent.offerMethodsInFilter()).
    { key: 'shipping_method_id', header: i18n.getValue(`${SECTION}.label_shipping_method`), type: 'select', options: [], placeholder: '', canSort: false },
    { key: 'payment_method_id', header: i18n.getValue(`${SECTION}.label_payment_method`), type: 'select', options: [], placeholder: '', canSort: false },
    { key: 'currency', header: i18n.getValue(`${SECTION}.label_currency`), type: 'select', options: SHOP_CURRENCIES.map(code => ({ value: code, label: code })), placeholder: '', canSort: true },
    { key: 'final_amount', header: i18n.getValue(`${SECTION}.filter_final_amount_label`), type: 'number', canSort: true, placeholder: i18n.getValue(`${SECTION}.filter_final_amount_placeholder`) },
    { key: 'created_at', header: i18n.getValue(`${SECTION}.filter_created_at_label`), type: 'date', canSort: true, placeholder: '' },
    { key: 'paid_at', header: i18n.getValue(`${SECTION}.details_paid_at`), type: 'date', canSort: true, placeholder: '' },
    { key: 'order_number', header: i18n.getValue(`${SECTION}.col_order_number`), type: 'text', canSort: true, placeholder: i18n.getValue(`${SECTION}.filter_order_number_placeholder`) },
    { key: 'customer_email', header: i18n.getValue(`${SECTION}.details_email`), type: 'text', canSort: true, placeholder: '' },
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'number', canSort: true, placeholder: i18n.getValue(`${SECTION}.filter_id_placeholder`) },
    // who created / changed the record last (issue #82)
    ...authorshipFilterColumns(i18n),
  ];
}

export function createOrderDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'id', displayName: i18n.getValue(`${SECTION}.details_id`), type: 'text' },
    { key: 'order_number', displayName: i18n.getValue(`${SECTION}.col_order_number`), type: 'text' },
    { key: 'contact.full_name', displayName: i18n.getValue(`${SECTION}.col_customer`), type: 'text' },
    { key: 'contact.email', displayName: i18n.getValue(`${SECTION}.details_email`), type: 'text' },
    { key: 'contact.phone', displayName: i18n.getValue(`${SECTION}.details_phone`), type: 'text' },
    { key: 'status', displayName: i18n.getValue(`${SECTION}.filter_order_status_label`), type: 'text', chartable: true, chartPossibleValues: STATUS_VALUES },
    { key: 'payment_status', displayName: i18n.getValue(`${SECTION}.filter_payment_status_label`), type: 'text', chartable: true, chartPossibleValues: PAYMENT_STATUS_VALUES },
    { key: 'total_amount', displayName: i18n.getValue(`${SECTION}.details_goods_amount`), type: 'text' },
    { key: 'shipping_amount', displayName: i18n.getValue(`${SECTION}.details_shipping`), type: 'text' },
    { key: 'discount_amount', displayName: i18n.getValue(`${SECTION}.details_discount`), type: 'text' },
    { key: 'final_amount', displayName: i18n.getValue(`${SECTION}.col_total`), type: 'text' },
    { key: 'currency', displayName: i18n.getValue(`${SECTION}.label_currency`), type: 'text', chartable: true, chartPossibleValues: SHOP_CURRENCIES },
    { key: 'created_at', displayName: i18n.getValue(`${SECTION}.details_created`), type: 'date', format: 'medium' },
    { key: 'paid_at', displayName: i18n.getValue(`${SECTION}.details_paid_at`), type: 'date', format: 'medium' },
    { key: 'shipped_at', displayName: i18n.getValue(`${SECTION}.details_shipped_at`), type: 'date', format: 'medium' },
  ];
}

/** @description Tab of the order table with the permission it needs (none = everyone). */
export type OrderTab = RowButton & { permission?: string };

/**
 * @description Tabs of the order table (row button builder): all, pending tasks, trash.
 * @param i18n Texts of the section.
 * @returns Tabs; the trash needs `view-deleted`.
 */
export function createOrderTabButtons(i18n: AdminLocalizationService): OrderTab[] {
  return [
    { value: 'all', label: i18n.getValue(`${SECTION}.tab_all`), icon: 'box' },
    { value: 'pending_tasks', label: i18n.getValue(`${SECTION}.tab_pending_tasks`), icon: 'clock' },
    { value: 'trash', label: i18n.getValue(`${SECTION}.tab_trash`), icon: 'trash', tone: 'danger', permission: 'view-deleted' },
  ];
}
