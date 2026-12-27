/**
 * @file reviews.config.ts
 * @path src/app/apps/shop/admin/reviews/reviews.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Buttons, columns and filters of the page of the reviews.
 * @dependencies AdminLocalizationService (section shop-reviews)
 */

import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import * as Core from '../../../../shared/imports/core-providers';
import { ORDER_RECORD } from '../shared/order-record';

/** Section of the translations. */
export const SECTION = 'shop-reviews';

const tr = (i18n: AdminLocalizationService, key: string) => i18n.getValue(`${SECTION}.${key}`);

/** @description Row buttons: detail and deleting. A review is never changed - it is the opinion of the buyer. */
export function createReviewButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: tr(i18n, 'btn_details'), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: tr(i18n, 'btn_delete'), isActive: true, type: 'delete_button', action: 'delete', permission: 'shop-reviews-delete', icon: 'delete' },
  ];
}

/** @description Actions of the page. */
export function createReviewToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: tr(i18n, 'toolbar_filters'), icon: '', class: 'btn-filter', isActive: false },
    { action: 'exportActiveTable', label: tr(i18n, 'toolbar_export_data'), icon: '', class: 'btn-export', showIf: true },
  ];
}

/** @description Columns of the list. */
export function createReviewColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'product_name', header: tr(i18n, 'col_product'), type: 'text' },
    { key: 'rating_text', header: tr(i18n, 'col_rating'), type: 'text', width: 'fit' },
    { key: 'content', header: tr(i18n, 'col_content'), type: 'text' },
    { key: 'author', header: tr(i18n, 'col_author'), type: 'text' },
    { key: 'created_at', header: tr(i18n, 'col_created_at'), type: 'date', format: 'short', mobile: 'meta' },
  ];
}

/** @description Fields of the filter builder (ShopReviewController::filterFields()). */
export function createReviewFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  const stars = ['5', '4', '3', '2', '1'].map(value => ({ value, label: `${value} / 5` }));
  return [
    { key: 'rating', header: tr(i18n, 'col_rating'), type: 'select', options: stars, placeholder: '', canSort: true },
    { key: 'content', header: tr(i18n, 'col_content'), type: 'text', placeholder: '', canSort: false },
    { key: 'author', header: tr(i18n, 'col_author'), type: 'text', placeholder: '', canSort: true },
    { key: 'created_at', header: tr(i18n, 'col_created_at'), type: 'date', placeholder: '', canSort: true },
  ];
}

/** @description Detail of a review. */
export function createReviewDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'product_name', displayName: tr(i18n, 'col_product'), type: 'text' },
    { key: 'rating_text', displayName: tr(i18n, 'col_rating'), type: 'text' },
    { key: 'content', displayName: tr(i18n, 'col_content'), type: 'text', hideEmpty: true },
    { key: 'author', displayName: tr(i18n, 'col_author'), type: 'text', hideEmpty: true },
    { key: 'order_number', displayName: tr(i18n, 'col_order'), type: 'text', record: ORDER_RECORD },
    { key: 'created_at', displayName: tr(i18n, 'col_created_at'), type: 'date', format: 'medium' },
    { key: 'updated_at', displayName: tr(i18n, 'col_updated_at'), type: 'date', format: 'medium' },
  ];
}
