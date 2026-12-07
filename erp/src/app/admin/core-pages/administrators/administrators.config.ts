/**
 * @file administrators.config.ts
 * @path src/app/admin/core-pages/administrators/administrators.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Static-turned-dynamic configuration (buttons, form fields, table/filter/
 * detail columns) for the Administrators (core user account) management page.
 * @note Accounts audit 2026-11-29: an account the signed-in user may not manage (`can_manage`
 *   false - it has a permission they do not have) shows no edit / delete / e-mail buttons, its row
 *   opens the read-only detail. The "Stav" column (active / waiting for the activation / blocked)
 *   with a coloured label, a 2FA column, a status filter; the own password stays a row button of
 *   the own row, for the others there is "Odkaz na heslo" (the owner chooses the new password).
 * @dependencies badge-tones (labels of the state), password-policy (own password form).
 */
import * as Core from '../../../shared/imports/core-providers';
import { BadgeTones } from '../../components/builders/badge-tones';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { PASSWORD_MAX_LENGTH, PASSWORD_MIN_LENGTH, getPasswordErrorMessage } from '../../../shared/constants/password-policy';
import { authorshipColumns, authorshipFilterColumns } from '../../components/record-history/record-history';

const SECTION = 'administrators';

/** Most characters of the internal note - the same limit as the API (StoreUserRequest). */
export const INTERNAL_NOTE_MAX = 2000;

/** Tones of the state labels: active = fine, waiting for the activation = waiting, blocked = act. */
export const ACCOUNT_STATUS_TONES: BadgeTones = {
  active: 'success',
  pending: 'warning',
  blocked: 'danger',
};

/** States of an account in the order of the filter. */
export const ACCOUNT_STATUSES = ['active', 'pending', 'blocked'] as const;

/** Whether the signed-in user may manage the account (an older API without the field = yes). */
export const mayManage = (item: any): boolean => item?.can_manage !== false;

export function createTableButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_details`), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_edit`), isActive: true, type: 'neutral_button', action: 'edit', permission: 'core-administrators-update', icon: 'edit', visibleWhen: mayManage },
    // Own password (the own row only - the component adds the rule).
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_password`), isActive: true, type: 'neutral_button', action: 'password_reset', permission: 'core-administrators-update', icon: 'key' },
    // Another active account: a link to set a new password itself (the component adds "not own").
    {
      display_name: '', header_name: i18n.getValue(`${SECTION}.btn_password_link`), isActive: true, type: 'neutral_button',
      action: 'password_link', permission: 'core-administrators-update', icon: 'link',
      visibleWhen: (item: any) => mayManage(item) && item.status === 'active',
    },
    {
      display_name: '', header_name: i18n.getValue(`${SECTION}.btn_activate`), isActive: true, type: 'neutral_button',
      action: 'resend_activation', permission: 'core-administrators-update', icon: 'mail',
      visibleWhen: (item: any) => !item.activated_at && mayManage(item),
    },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_delete`), isActive: true, type: 'delete_button', action: 'delete', permission: 'core-administrators-delete', icon: 'delete', visibleWhen: mayManage },
  ];
}

export function createToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: i18n.getValue(`${SECTION}.toolbar_filters`), icon: '', class: 'btn-filter', isActive: false },
    { action: 'handleCreateFormOpened', label: i18n.getValue(`${SECTION}.toolbar_create_record`), icon: '', class: 'btn-create', showIf: true, permission: 'core-administrators-create' },
    { action: 'exportActiveTable', label: i18n.getValue(`${SECTION}.toolbar_export_data`), icon: '', class: 'btn-export', showIf: true },
    // Sysadmin-only (visibility gated in the component via `this.isSysadmin`).
    { action: 'openEmailAccessPolicy', label: i18n.getValue(`${SECTION}.toolbar_email_domains`), icon: '', class: 'btn-neutral', showIf: true },
    { action: 'openGraphBuilder', label: i18n.getValue(`${SECTION}.toolbar_reports`), icon: '', class: 'btn-neutral', showIf: true, permission: 'core-administrators-view' },
    { action: 'toggleTable', label: i18n.getValue(`${SECTION}.toolbar_show_trash`), icon: '', class: 'btn-trash', permission: 'view-deleted' },
  ];
}

export function createResetPasswordFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  return [
    {
      column_name: 'old_password',
      label: i18n.getValue(`${SECTION}.reset_old_password_label`),
      placeholder: i18n.getValue(`${SECTION}.reset_old_password_placeholder`),
      type: 'password', required: true,
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'new_password',
      label: i18n.getValue(`${SECTION}.reset_new_password_label`),
      placeholder: `${PASSWORD_MIN_LENGTH}-${PASSWORD_MAX_LENGTH} ${i18n.getValue(`${SECTION}.reset_new_password_chars_suffix`)}`,
      type: 'confirm-password',
      required: true,
      passwordPolicy: true,  // Unicode rules of the API (finding #37), was the ASCII PASSWORD_PATTERN
      errorMessage: getPasswordErrorMessage(path => i18n.getValue(path)),
      editable: true, show_in_edit: true, show_in_create: true,
    },
  ];
}

/**
 * @description `role_id` / `permission_ids` have `options: []` - the component fills them after
 * the async data load (see `rebuildFormFields()` in `.component.ts`).
 */
export function createFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  return [
    // Profile photo - edit only, saved at once by its own endpoint (never part of the PUT).
    {
      column_name: 'avatar_url', label: i18n.getValue(`${SECTION}.field_avatar_label`),
      type: 'avatar', required: false,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'user_email',
      label: i18n.getValue(`${SECTION}.field_email_label`),
      placeholder: i18n.getValue(`${SECTION}.field_email_placeholder`),
      type: 'email', required: true,
      pattern: '[^@]+@[^@]+\\.[^@]+',
      errorMessage: i18n.getValue(`${SECTION}.field_email_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'full_name',
      label: i18n.getValue(`${SECTION}.field_full_name_label`),
      placeholder: i18n.getValue(`${SECTION}.field_full_name_placeholder`),
      type: 'text', required: true,
      errorMessage: i18n.getValue(`${SECTION}.field_full_name_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'role_id', label: i18n.getValue(`${SECTION}.field_role_label`),
      type: 'select', options: [], required: true,
      errorMessage: i18n.getValue(`${SECTION}.field_role_error`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'permission_ids',
      label: i18n.getValue(`${SECTION}.field_permissions_label`),
      type: 'multiselect', options: [], required: false,
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'enable_2fa', label: i18n.getValue(`${SECTION}.field_enable_2fa_label`),
      type: 'checkbox', required: false,
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'two_fa_forced_by_admin', label: i18n.getValue(`${SECTION}.field_force_2fa_label`),
      type: 'checkbox', required: false,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'is_blocked', label: i18n.getValue(`${SECTION}.field_is_blocked_label`),
      type: 'checkbox', required: false,
      editable: true, show_in_edit: true, show_in_create: false,
    },
    {
      column_name: 'internal_note', label: i18n.getValue(`${SECTION}.field_internal_note_label`),
      type: 'textarea', required: false, max: INTERNAL_NOTE_MAX,
      hint: i18n.getValue(`${SECTION}.field_internal_note_hint`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
  ];
}

export function createTableColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    { key: 'avatar_url', header: i18n.getValue(`${SECTION}.col_avatar`), type: 'avatar' },
    { key: 'full_name', header: i18n.getValue(`${SECTION}.col_name`), type: 'text', primary: true },
    { key: 'user_email', header: i18n.getValue(`${SECTION}.col_email`), type: 'text' },
    { key: 'roles.0.role_name', header: i18n.getValue(`${SECTION}.col_role`), type: 'text' },
    // Label of the state (component: mapListRow) coloured by the raw `status`.
    { key: 'status_label', header: i18n.getValue(`${SECTION}.col_status`), type: 'text', tones: ACCOUNT_STATUS_TONES, toneKey: 'status' },
    { key: 'enable_2fa', header: i18n.getValue(`${SECTION}.col_2fa`), type: 'boolean' },
    { key: 'last_login_at', header: i18n.getValue(`${SECTION}.col_last_login`), type: 'date', format: 'short' },
    // who created / changed the record last (issue #82)
    ...authorshipColumns(i18n),
  ];
}

export function createTrashTableColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'text' },
    { key: 'full_name', header: i18n.getValue(`${SECTION}.col_name`), type: 'text' },
    { key: 'user_email', header: i18n.getValue(`${SECTION}.col_email`), type: 'text' },
    { key: 'deleted_at', header: i18n.getValue(`${SECTION}.col_deleted`), type: 'date', format: 'short' },
  ];
}

/** @description `role_id` has `options: []` - the component fills them after `loadRoleOptions()` (see `rebuildFormFields()`).
 */
export function createFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  return [
    { key: 'id', header: i18n.getValue(`${SECTION}.col_id`), type: 'number', placeholder: i18n.getValue(`${SECTION}.filter_id_placeholder`), canSort: true },
    { key: 'full_name', header: i18n.getValue(`${SECTION}.col_name`), type: 'text', placeholder: i18n.getValue(`${SECTION}.filter_name_placeholder`), canSort: true },
    { key: 'user_email', header: i18n.getValue(`${SECTION}.col_email`), type: 'text', placeholder: i18n.getValue(`${SECTION}.filter_email_placeholder`), canSort: true },
    { key: 'role_id', header: i18n.getValue(`${SECTION}.col_role`), type: 'select', placeholder: i18n.getValue(`${SECTION}.filter_role_placeholder`), canSort: true, options: [] },
    {
      key: 'status', header: i18n.getValue(`${SECTION}.col_status`), type: 'select',
      options: ACCOUNT_STATUSES.map(status => ({ value: status, label: i18n.getValue(`${SECTION}.status_${status}`) })),
      placeholder: i18n.getValue(`${SECTION}.filter_status_placeholder`), canSort: false,
    },
    // who created / changed the record last (issue #82)
    ...authorshipFilterColumns(i18n),
  ];
}

export function createDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  return [
    { key: 'id', displayName: i18n.getValue(`${SECTION}.details_id`), type: 'text' },
    { key: 'avatar_url', displayName: i18n.getValue(`${SECTION}.details_avatar`), type: 'avatar' },
    { key: 'full_name', displayName: i18n.getValue(`${SECTION}.details_full_name`), type: 'text' },
    { key: 'user_email', displayName: i18n.getValue(`${SECTION}.details_email`), type: 'text' },
    { key: 'roles.0.role_name', displayName: i18n.getValue(`${SECTION}.details_role`), type: 'text' },
    { key: 'status_label', displayName: i18n.getValue(`${SECTION}.details_status`), type: 'text' },
    // Translated names of the extra permissions (component: withLabels).
    { key: 'extra_permissions_label', displayName: i18n.getValue(`${SECTION}.details_extra_permissions`), type: 'text' },
    { key: 'is_blocked', displayName: i18n.getValue(`${SECTION}.details_blocked`), type: 'boolean', chartable: true, chartPossibleValues: ['1', '0'] },
    { key: 'activated_at', displayName: i18n.getValue(`${SECTION}.details_activated`), type: 'date', format: 'medium' },
    { key: 'activation_expires_at', displayName: i18n.getValue(`${SECTION}.details_activation_expires`), type: 'date', format: 'medium' },
    { key: 'enable_2fa', displayName: i18n.getValue(`${SECTION}.details_2fa_own`), type: 'boolean', chartable: true, chartPossibleValues: ['1', '0'] },
    { key: 'two_fa_forced_by_admin', displayName: i18n.getValue(`${SECTION}.details_2fa_forced`), type: 'boolean', chartable: true, chartPossibleValues: ['1', '0'] },
    { key: 'internal_note', displayName: i18n.getValue(`${SECTION}.details_note`), type: 'text' },
    { key: 'created_at', displayName: i18n.getValue(`${SECTION}.details_created`), type: 'date', format: 'medium' },
    { key: 'updated_at', displayName: i18n.getValue(`${SECTION}.details_updated`), type: 'date', format: 'medium' },
  ];
}
