/**
 * @file categories.config.ts
 * @path src/app/apps/shop/admin/categories/categories.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Static-turned-dynamic configuration for shop category tree buttons.
 */
import { Button } from '../../../../shared/interfaces/button';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';

const SECTION = 'shop-categories';

export function createCategoryToolbarButtons(i18n: AdminLocalizationService): Button[] {
  return [
    {
      action: 'expandAll',
      label: i18n.getValue(`${SECTION}.toolbar_expand_all`),
      icon: 'folder-open',
      class: 'btn-filter'
    },
    {
      action: 'collapseAll',
      label: i18n.getValue(`${SECTION}.toolbar_collapse_all`),
      icon: 'folder',
      class: 'btn-filter'
    },
    {
      action: 'addMain',
      label: i18n.getValue(`${SECTION}.toolbar_add_main`),
      icon: 'sparkles',
      class: 'btn-create',
      permission: 'shop-categories-create'
    }
  ];
}

/**
 * @description The `toggleStatus` label / class is overridden in
 * `CategoriesComponent.getRowButtons()` (dynamic by `node.is_active`) - the values here are
 * only the default / fallback.
 */
export function createCategoryRowButtons(i18n: AdminLocalizationService): Button[] {
  return [
    { action: 'addChild', label: i18n.getValue(`${SECTION}.row_btn_add_child`), icon: 'plus', class: 'btn-create', permission: 'shop-categories-create' },
    { action: 'edit', label: i18n.getValue(`${SECTION}.row_btn_edit`), icon: 'edit', class: 'btn-export', permission: 'shop-categories-update' },
    { action: 'toggleStatus', label: i18n.getValue(`${SECTION}.row_btn_active`), icon: 'circle', class: 'btn-filter', permission: 'shop-categories-update' },
    // who created / changed the category and its history (issue #82, audit 2026-12-03 #17)
    { action: 'history', label: i18n.getValue('record-history.button'), icon: 'clock', class: 'btn-filter', permission: 'shop-categories-view' },
    { action: 'delete', label: i18n.getValue(`${SECTION}.row_btn_delete`), icon: 'delete', class: 'btn-trash', permission: 'shop-categories-delete' }
  ];
}
