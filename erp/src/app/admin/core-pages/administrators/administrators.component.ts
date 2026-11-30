/**
 * @file administrators.component.ts
 * @path src/app/admin/core-pages/administrators/administrators.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Manages administrative user accounts, including CRUD operations, password resets, and audit trail viewing.
 * @dependencies
 * - BaseDataComponent: Provides the base logic for API interactions, pagination, and state management.
 * - TableBuilderComponent: Used for rendering the administrators data grid.
 * - RoleOptionsService: TTL-cached source of `core/roles` for `role_id` select options.
 * - ResourceCacheService: the e-mail access policy is kept 3 min (dropped after each change of it).
 * - PermissionOptionsService: TTL-cached source of `core/permissions` for the
 *   `permission_ids` multiselect (explicit extra permissions).
 * - SHARED_UI_BUILDERS: Centralized collection of UI components for the dashboard.
 * - AdminModalComponent: the frame of the e-mail access policy popup (it also locks the page scroll).
 * - ConfirmDialogService: asks before a link to a new password and before an e-mail policy change
 *   that takes the access from accounts (names the accounts - `core/email-access-policy/impact`).
 * @note Accounts audit 2026-11-29: an account with a permission the signed-in user does not have
 *   (`can_manage` false) opens read-only, without a password prompt and without edit / delete;
 *   the extra permissions are grouped by module with their translated names (the role's own are
 *   not listed, a hint names their count); a role change says before saving that the extra
 *   permissions go; 2FA of another account is locked on for a non-sysadmin; the state of the
 *   account is a coloured label; the record popup has the name of the account as its heading.
 */

import { Component, ChangeDetectionStrategy, OnInit, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { firstValueFrom } from 'rxjs';
import * as Core from '../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../shared/imports/shared-ui-builders';
import { ActionMenuBuilderComponent } from '../../components/builders/action-menu-builder/action-menu-builder.component';
import { BaseDataComponent } from '../../components/base-data/base-data.component';
import { RoleOptionsService } from '../../../core/services/role-options.service';
import { PermissionOptionsService, CorePermissionOption } from '../../../core/services/permission-options.service';
import { InputDefinition } from '../../../shared/interfaces/input-definiton';
import * as Config from './administrators.config';
import { GraphBuilderComponent } from '../../components/builders/graph-builder/graph-builder.component';
import { GraphColumnOption, graphColumnsOf } from '../../../shared/interfaces/graph-format';
import { PasswordConfirmationService } from '../../../core/services/password-confirmation.service';
import { PageHeaderComponent } from '../../components/page-header/page-header.component';
import { AdminModalComponent } from '../../components/admin-modal/admin-modal.component';
import { ResourceCacheService } from '../../../core/services/resource-cache.service';
import { ConfirmDialogService } from '../../../core/services/confirm-dialog.service';

/** Key of the cached e-mail access policy (ResourceCacheService). */
export const EMAIL_ACCESS_POLICY_CACHE_KEY = 'core:email-access-policy';

/**
 * Name of the role with unrestricted access. Only a sysadmin may assign it; the API refuses it
 * from anyone else as well.
 */
const SYSADMIN_ROLE_NAME = 'sysadmin';

/**
 * Roles with 2FA hardcoded ON - must match backend `User::FORCED_2FA_ROLE_NAMES`.
 */
const HARDCODED_FORCED_ROLE_NAMES = ['sysadmin'];

/**
 * Roles whose accounts can NEVER be blocked - must match backend
 * `UserController::NEVER_BLOCK_ROLE_NAMES`.
 */
const NEVER_BLOCKABLE_ROLE_NAMES = ['sysadmin'];

interface RoleMeta {
  role_name: string;
  forces_2fa: boolean;
  permissionKeys: string[];
}

/** One whitelist entry - see CoreEmailAccessRule on the backend. */
interface EmailAccessRule {
  id: number;
  type: 'domain' | 'email';
  value: string;
}

@Component({
  selector: 'app-administrators',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, GraphBuilderComponent, PageHeaderComponent, AdminModalComponent],
  templateUrl: './administrators.component.html',
  styleUrls: ['../../shared-styles/page.css', '../../shared-styles/modal.css', './email-access-policy-modal.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class AdministratorsComponent extends BaseDataComponent<any> implements OnInit {
  protected override translationSection: string = 'administrators';

  public override t(key: string): string {
    return this.i18n.getValue(`administrators.${key}`);
  }
  private passwordConfirmation = inject(PasswordConfirmationService);

  get tableCaption(): string { return this.t('table_header_accounts'); }

  override apiEndpoint: string = 'core/users';

  /** Baseline definition - role_id/permission_ids options land here from loadRoleOptions()/loadPermissionOptions() via rebuildFormFields(). */
  override formFields: InputDefinition[] = [];
  /** What is ACTUALLY rendered in the form - see computeFieldsForTarget(). */
  visibleFormFields: InputDefinition[] = [];
  formFieldOverrides: Record<string, any> | null = null;

  tableColumns: Core.ColumnDefinition[] = [];
  trashTableColumns: Core.ColumnDefinition[] = [];
  resetPasswordFormFields: Core.InputDefinition[] = [];

  showResetPasswordForm: boolean = false;
  get resetPasswordTitle(): string { return this._resetPasswordTitle; }
  private _resetPasswordTitle: string = '';

  roleOptions: { value: string; label: string }[] = [];
  /** Full permission catalogue, for the `permission_ids` multiselect. */
  permissionOptions: { value: string; label: string }[] = [];
  private permissionsCatalog: CorePermissionOption[] = [];

  /** Map role_id -> {role_name, forces_2fa, permissionKeys}, for dynamic field disable/hide. */
  private rolesMeta = new Map<number, RoleMeta>();

  // ── Email access policy modal ──────────────────────────────────────────
  showEmailAccessPolicyModal = false;
  emailAccessPolicyLoading = false;
  emailAccessPolicySaving = false;
  primaryEmailDomain: string | null = null;
  /**
   * Primary domain as SAVED on the server. `primaryEmailDomain` is bound to the modal input and
   * may hold a typed-but-unsaved value, so the e-mail check of the create form reads this one.
   */
  private savedPrimaryEmailDomain: string | null = null;
  emailAccessRules: EmailAccessRule[] = [];
  newRuleType: 'domain' | 'email' = 'domain';
  newRuleValue = '';

  graphColumns: GraphColumnOption[] = [];

  /** Heading of the record popup / detail: the name of the account (empty = the general title). */
  recordHeading = '';

  private readonly resourceCache = inject(ResourceCacheService);
  private readonly confirmDialog = inject(ConfirmDialogService);

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private roleOptionsService: RoleOptionsService,
    private permissionOptionsService: PermissionOptionsService,
    public override authService: Core.AuthService,
    private router: Core.Router
  ) {
    super(dataHandler, cd, genericTableService);

    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.buttons = Config.createTableButtons(this.i18n).map(button => this.restrictRowButton(button));
      this.resetPasswordFormFields = Config.createResetPasswordFormFields(this.i18n);
      this.tableColumns = Config.createTableColumns(this.i18n);
      this.trashTableColumns = Config.createTrashTableColumns(this.i18n);
      this.detailsColumns = Config.createDetailsColumns(this.i18n);
      this.graphColumns = graphColumnsOf(this.detailsColumns, this.formFields, this.filterColumns);
      this.rebuildFormFields();
      this.cd.markForCheck();
    });
  }

  /** @description UX only - the real authority check happens on the backend. */
  get isSysadmin(): boolean {
    return this.authService.getUserRole() === SYSADMIN_ROLE_NAME;
  }

  /**
   * @description Tells whether a table row / edited record is the signed-in user's own account.
   * @param account Row or record with an `id`; null for a new account.
   * @returns False for a new account.
   */
  private isOwnAccount(account: { id?: number | string } | null | undefined): boolean {
    return account?.id !== undefined && account?.id !== null
      && String(account.id) === String(this.authService.getUserId());
  }

  /**
   * @description Adds the rules of the own row to the row buttons: the own password is changed on
   * the own row only (nobody sets another account's password - AC-06), a link to a new password is
   * sent to the others only.
   * @param button Row button from the config.
   * @returns The same button, with a per-row visibility rule where needed.
   * @note UX only - `UserController::changePassword()` / `sendPasswordReset()` decide.
   */
  private restrictRowButton(button: Core.TableButtons): Core.TableButtons {
    if (button.action === 'password_reset') {
      return { ...button, visibleWhen: (item: any) => this.isOwnAccount(item) };
    }
    if (button.action === 'password_link') {
      const rule = button.visibleWhen;
      return { ...button, visibleWhen: (item: any) => !this.isOwnAccount(item) && (!rule || rule(item)) };
    }
    return button;
  }

  /**
   * @description Table rows get the label of their state (`status_label`, coloured by `status`).
   * @param row Account as returned by the API.
   * @returns The row with the label in the admin language.
   */
  protected override mapListRow(row: any): any {
    return this.withLabels(row);
  }

  /**
   * @description Adds the texts of an account in the admin language: its state and the names of
   *   its extra permissions (for the detail).
   * @param account Account of the API.
   * @returns A copy with `status_label` and `extra_permissions_label`.
   */
  private withLabels(account: any): any {
    if (!account) return account;
    const status = account.status ?? (account.is_blocked ? 'blocked' : (account.activated_at ? 'active' : 'pending'));
    const extra: string[] = Array.isArray(account.user_permissions) ? account.user_permissions : [];
    return {
      ...account,
      status,
      status_label: this.t(`status_${status}`),
      extra_permissions_label: extra.map(key => this.permissionName(key)).join(', '),
    };
  }

  /**
   * @description Name of a permission in the admin language: the translation of the
   *   `permission-descriptions` section (as on the Roles page), else the stored description, else the key.
   * @param key Key of the permission.
   */
  private permissionName(key: string): string {
    const translated = this.i18n.getMergedSection('permission-descriptions')?.[key];
    if (typeof translated === 'string' && translated) return translated;
    return this.permissionsCatalog.find(p => p.permission_key === key)?.description || key;
  }

  /**
   * @description Name of a module (core or an application) - the labels of the Roles page.
   * @param module `module` of a permission.
   */
  private moduleName(module: string): string {
    const translated = this.i18n.getMergedSection('edit-roles')?.[`module_${module || 'core'}`];
    return typeof translated === 'string' && translated ? translated : (module || 'core');
  }

  get toolbarButtons(): Core.Button[] {
    return Config.createToolbarButtons(this.i18n).map(btn => {
      let updatedBtn = { ...btn };

      if (updatedBtn.permission && !this.permissionService.hasPermission(updatedBtn.permission)) {
        updatedBtn.showIf = false;
      }

      switch (btn.action) {
        case 'toggleFilters':
          updatedBtn.label = this.isFilterVisible ? this.t('toolbar_hide_filters') : this.t('toolbar_filters');
          updatedBtn.isActive = this.isFilterVisible;
          break;
        case 'handleCreateFormOpened':
        case 'exportActiveTable':
        case 'triggerImport':
          if (updatedBtn.showIf !== false) {
            updatedBtn.showIf = !this.showTrashTable;
          }
          break;
        case 'openEmailAccessPolicy':
          updatedBtn.showIf = this.isSysadmin;
          break;
        case 'toggleTable':
          updatedBtn.label = this.showTrashTable ? this.t('toolbar_show_active') : this.t('toolbar_show_trash');
          updatedBtn.isActive = this.showTrashTable;
          break;
      }

      return updatedBtn;
    });
  }

  override handleToolbarAction(action: string): void {
    const actions: { [key: string]: () => void } = {
      toggleFilters: () => this.toggleFilters(),
      handleCreateFormOpened: () => this.handleCreateFormOpened(),
      exportActiveTable: () => this.exportActiveTable(),
      openGraphBuilder: () => this.openGraphBuilder(),
      openEmailAccessPolicy: () => this.openEmailAccessPolicyModal(),
      toggleTable: () => this.toggleTable()
    };
    if (actions[action]) actions[action]();
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this._resetPasswordTitle = this.t('reset_password_title_default');
    this.initWithAuthCheck(this.router);
    this.loadRoleOptions();
    this.loadRolesForces2fa();
    this.loadPermissionOptions();
    // Needed up front for the live e-mail check in the create form. The endpoint is sysadmin-only,
    // so nobody else may even request it (it would only produce a 403 dialog).
    if (this.isSysadmin) this.loadEmailAccessPolicy();
    // Clickable rows: the record popup, also `?record=ID` of a link or a reload.
    this.watchRecordParam();
  }

  /**
   * @description The only place where `formFields` / `filterColumns` are composed from TWO
   * independent sources - the translated text (`Config.createFormFields(i18n)`) and the dynamic
   * role / permission data (`this.roleOptions` / `this.permissionOptions`, NEVER translated).
   * Called from the constructor (i18n subscribe) and from the `loadRoleOptions()` /
   * `loadPermissionOptions()` callbacks, so `formFields` is always the current combination of
   * both. When the form is open, `visibleFormFields` is recomputed too with the kept context
   * (currently chosen role) - switching the language with an open form never shows stale text.
   */
  private rebuildFormFields(): void {
    if (this.permissionsCatalog.length) this.permissionOptions = this.buildPermissionOptions();
    this.formFields = Config.createFormFields(this.i18n).map(field => {
      if (field.column_name === 'role_id') return { ...field, options: this.roleOptions };
      if (field.column_name === 'permission_ids') return { ...field, options: this.permissionOptions };
      return field;
    });

    this.filterColumns = Config.createFilterColumns(this.i18n).map(col =>
      col.key === 'role_id' ? { ...col, options: this.roleOptions } : col
    );

    if (this.showCreateForm) {
      const roleId = this.selectedItemForEdit?.role_id ?? null;
      this.visibleFormFields = this.computeFieldsForTarget(
        roleId,
        !!this.selectedItemForEdit?.two_fa_forced_by_admin,
        !this.selectedItemForEdit,
        this.isEmailLocked(this.selectedItemForEdit),
        this.isOwnAccount(this.selectedItemForEdit)
      );
    } else {
      this.visibleFormFields = this.formFields;
    }
  }

  private loadRoleOptions(): void {
    this.roleOptionsService.getRoles().subscribe({
      next: (roles) => {
        this.roleOptions = (roles || [])
          .filter((r): r is { id: number; role_name: string } => !!r)
          .map(r => ({ value: String(r.id), label: r.role_name }));

        this.rebuildFormFields();
        this.cd.markForCheck();
      }
    });
  }

  /**
   * @description Loads the full permission catalogue for the `permission_ids`
   * multiselect. Non-blocking on error - in the worst case the multiselect is
   * simply empty until a retry.
   */
  private loadPermissionOptions(): void {
    this.permissionOptionsService.getPermissions().subscribe({
      next: (permissions) => {
        this.permissionsCatalog = permissions || [];
        this.permissionOptions = this.buildPermissionOptions();

        this.rebuildFormFields();
        this.cd.markForCheck();
      }
    });
  }

  /**
   * @description Options of the extra permissions: the translated name, the key as a small second
   *   line, grouped by module (core first, then the applications, by name).
   * @returns Options of the multiselect.
   */
  private buildPermissionOptions(): { value: string; label: string; group: string; detail: string }[] {
    return this.permissionsCatalog
      .map(p => ({ value: String(p.id), label: this.permissionName(p.permission_key), group: this.moduleName(p.module), detail: p.permission_key, core: (p.module || 'core') === 'core' }))
      .sort((a, b) => Number(b.core) - Number(a.core) || a.group.localeCompare(b.group, 'cs') || a.label.localeCompare(b.label, 'cs'))
      .map(({ core, ...option }) => option);
  }

  private loadRolesForces2fa(): void {
    this.dataHandler.get<any[]>('core/roles?no_pagination=true').subscribe({
      next: (roles) => {
        this.rolesMeta.clear();
        (roles || []).forEach((r: any) => {
          if (r?.id !== undefined) {
            this.rolesMeta.set(Number(r.id), {
              role_name: r.role_name,
              forces_2fa: !!r.forces_2fa,
              permissionKeys: Array.isArray(r.permissions) ? r.permissions : [],
            });
          }
        });
      },
      error: () => {
        // Non-blocking - worst case the frontend just won't pre-disable fields.
      }
    });
  }

  private isRoleForced(roleId: number | string | undefined | null): boolean {
    if (roleId === undefined || roleId === null || roleId === '') return false;
    const meta = this.rolesMeta.get(Number(roleId));
    if (!meta) return false;
    return HARDCODED_FORCED_ROLE_NAMES.includes(meta.role_name) || meta.forces_2fa;
  }

  private isNeverBlockableRole(roleId: number | string | undefined | null): boolean {
    if (roleId === undefined || roleId === null || roleId === '') return false;
    const meta = this.rolesMeta.get(Number(roleId));
    return !!meta && NEVER_BLOCKABLE_ROLE_NAMES.includes(meta.role_name);
  }

  private rolePermissionOptionIds(roleId: number | string | undefined | null): string[] {
    if (roleId === undefined || roleId === null || roleId === '') return [];
    const meta = this.rolesMeta.get(Number(roleId));
    if (!meta || meta.permissionKeys.length === 0) return [];

    const keySet = new Set(meta.permissionKeys);
    return this.permissionsCatalog
      .filter(p => keySet.has(p.permission_key))
      .map(p => String(p.id));
  }

  /**
   * @description Lists the permissions the signed-in user must not grant to anyone as an extra
   * permission, i.e. those they do not hold themselves (no privilege escalation through the
   * `permission_ids` multiselect). They are not offered in the form at all.
   * @returns Option values (stringified permission IDs); empty for a sysadmin.
   * @note UX only - `UserController::applyExplicitPermissions()` decides what is really saved
   * and leaves grants outside the caller's authority untouched.
   */
  private ungrantablePermissionOptionIds(): string[] {
    if (this.isSysadmin) return [];
    return this.permissionsCatalog
      .filter(p => !this.permissionService.hasPermission(p.permission_key))
      .map(p => String(p.id));
  }

  /**
   * @description Tells whether the login e-mail must be read-only in the form: a non-sysadmin
   * may change the e-mail of their own account only (whoever controls the e-mail controls the
   * account - password reset and 2FA codes are sent there).
   * @param account Record being edited; null for a new account.
   * @returns False for a sysadmin, for a new account and for the user's own account.
   * @note UX only - `UserController::update()` refuses the change as well.
   */
  private isEmailLocked(account: { id?: number | string } | null | undefined): boolean {
    return !!account && !this.isSysadmin && !this.isOwnAccount(account);
  }

  private isRoleAssignable(roleId: number | string | undefined | null): boolean {
    if (this.isSysadmin) return true;
    if (roleId === undefined || roleId === null || roleId === '') return false;

    const meta = this.rolesMeta.get(Number(roleId));
    if (!meta) return false;
    // Never offered to a non-sysadmin, not even to a user who holds every single permission.
    if (meta.role_name === SYSADMIN_ROLE_NAME) return false;

    return meta.permissionKeys.every(key => this.permissionService.hasPermission(key));
  }

  /**
   * @description Derives the form definition for the account being created / edited.
   * @param roleId Role currently selected in the form.
   * @param adminForced True when a sysadmin forced 2FA on this particular account.
   * @param isNewAccount True for the create form. Only then is the login e-mail checked against
   *   the e-mail access policy (the backend does the same on create only).
   * @param emailLocked True when the login e-mail must be read-only, see `isEmailLocked()`.
   * @param roleLocked True when the role must be read-only - the signed-in user's own account,
   *   whose role nobody may change by themselves (sysadmin included).
   * @returns Form fields with the role-driven restrictions and the e-mail check applied. For a
   *   non-sysadmin the block switch and the "force 2FA" field are removed, and only the
   *   permissions they hold themselves (plus the ones the role grants) are offered. When 2FA is
   *   enforced, or the role is locked, the field is locked with a note saying why.
   */
  private computeFieldsForTarget(
    roleId: number | string | undefined | null,
    adminForced: boolean = false,
    isNewAccount: boolean = false,
    emailLocked: boolean = false,
    roleLocked: boolean = false
  ): InputDefinition[] {
    const forcedByRole = this.isRoleForced(roleId);
    const forced = forcedByRole || adminForced;
    const neverBlockable = this.isNeverBlockableRole(roleId);
    const rolePermissionIds = this.rolePermissionOptionIds(roleId);
    const target = this.selectedItemForEdit;
    // 2FA of another account is switched off only by a sysadmin (AC-03): on stays on for the others.
    const twoFactorLocked = !!target && !this.isSysadmin && !roleLocked && target.enable_2fa === true;
    // A new role in the edit form: the extra permissions go when saved - said before saving (AC-14).
    const roleChanges = !!target && !roleLocked && target.role_id !== undefined && target.role_id !== null
      && roleId !== null && roleId !== undefined && String(roleId) !== String(target.role_id);
    // Not offered at all: permissions the signed-in user does not hold. The ones the role grants
    // stay listed (locked, marked "from role") even then, because they describe the account.
    const roleGranted = new Set(rolePermissionIds);
    const hiddenPermissionIds = new Set(this.ungrantablePermissionOptionIds().filter(id => !roleGranted.has(id)));
    const emailPattern = isNewAccount ? this.allowedEmailPattern() : null;

    let fields = this.formFields.map(f => {
      if (f.column_name === 'user_email' && emailLocked) {
        return { ...f, editable: false };
      }
      if (f.column_name === 'user_email' && emailPattern) {
        return { ...f, pattern: emailPattern, errorMessage: this.t('field_email_domain_error') };
      }
      if (f.column_name === 'enable_2fa' && forced) {
        // The role wins when both apply: changing the role is the only way to lift it.
        const hintKey = forcedByRole ? 'field_enable_2fa_forced_by_role_hint' : 'field_enable_2fa_forced_by_admin_hint';
        return { ...f, editable: false, hint: this.t(hintKey) };
      }
      if (f.column_name === 'enable_2fa' && twoFactorLocked) {
        return { ...f, editable: false, hint: this.t('field_enable_2fa_off_sysadmin_hint') };
      }
      if (f.column_name === 'is_blocked' && neverBlockable) {
        return { ...f, editable: false };
      }
      if (f.column_name === 'permission_ids') {
        // Only what can be given on top of the role: the role's own permissions are not listed
        // (the hint gives their count), nor those the signed-in user does not hold.
        const offeredOptions = (f.options ?? []).filter(opt => !hiddenPermissionIds.has(String(opt.value)) && !roleGranted.has(String(opt.value)));
        const roleName = roleId !== null && roleId !== undefined ? this.rolesMeta.get(Number(roleId))?.role_name : undefined;
        const hint = roleName
          ? this.t('field_permissions_role_hint').replace('{role}', roleName).replace('{count}', String(rolePermissionIds.length))
          : undefined;
        return { ...f, options: offeredOptions, disabledOptionValues: [], hint } as InputDefinition;
      }
      if (f.column_name === 'role_id' && roleLocked) {
        // Own account: the current role stays visible but cannot be changed (the API ignores it).
        return { ...f, editable: false, hint: this.t('field_role_own_account_hint') };
      }
      if (f.column_name === 'role_id') {
        const options = this.isSysadmin ? f.options : this.roleOptions.filter(opt =>
          String(opt.value) === String(roleId) || String(opt.value) === String(target?.role_id ?? '') || this.isRoleAssignable(opt.value)
        );
        return { ...f, options, hint: roleChanges ? this.t('field_role_change_resets_hint') : undefined };
      }
      return f;
    });

    const showOverrideField = this.isSysadmin && !forcedByRole;
    if (!showOverrideField) {
      fields = fields.filter(f => f.column_name !== 'two_fa_forced_by_admin');
    }

    // Blocking and unblocking is sysadmin-only (the API refuses it from anyone else). A hidden
    // field is also never sent, see handleFormSubmitted().
    if (!this.isSysadmin) {
      fields = fields.filter(f => f.column_name !== 'is_blocked');
    }

    // The photo of a sysadmin account may change only a sysadmin or the account itself
    // (UserAvatarController) - for anyone else it is only shown.
    if (target && !this.isSysadmin && this.isSysadminAccount(target) && !this.isOwnAccount(target)) {
      fields = fields.map(f => f.type === 'avatar' ? { ...f, editable: false } : f);
    }

    return fields;
  }

  /**
   * @description Builds the validation pattern of the login e-mail of a NEW account from the
   * e-mail access policy, mirroring `UserController::assertEmailDomainAllowed()`: the address is
   * accepted when its domain is the primary domain or an allowed domain, or when the whole
   * address is listed as an exception.
   * @returns Pattern source for the form field; null when there is nothing to check (policy not
   *   loaded, which is always the case for a non-sysadmin, or no primary domain = no restriction).
   * @note UX only. The backend stays the authority and checks the address again on save.
   */
  private allowedEmailPattern(): string | null {
    const primaryDomain = this.savedPrimaryEmailDomain?.trim();
    if (!primaryDomain) return null;

    // The backend compares lower-cased values, so every letter is matched in both cases (a string
    // pattern cannot carry the `i` flag). `-` is deliberately left unescaped: outside a character
    // class that escape is invalid in the unicode mode browsers use for the `pattern` attribute.
    const toSource = (value: string): string => value
      .replace(/[.*+?^${}()|[\]\\\/]/g, '\\$&')
      .replace(/[a-z]/gi, letter => `[${letter.toLowerCase()}${letter.toUpperCase()}]`);
    const valuesOf = (type: EmailAccessRule['type']): string[] =>
      this.emailAccessRules.filter(rule => rule.type === type).map(rule => rule.value);

    const domains = [primaryDomain, ...valuesOf('domain')]
      .map(domain => domain.trim().replace(/^@/, ''))
      .filter(Boolean)
      .map(toSource);
    const addresses = valuesOf('email').map(address => address.trim()).filter(Boolean).map(toSource);

    return `(?:${[`[^@\\s]+@(?:${domains.join('|')})`, ...addresses].join('|')})`;
  }

  override refreshData(): void { this.forceFullRefresh(this.filters); }

  override applyFilters(newFilters: any): void { this.filters = { ...newFilters }; this.refreshData(); }

  override clearFilters(): void { this.filters = { sort_by: 'id', sort_direction: 'desc' }; this.refreshData(); }

  override handleCreateFormOpened(): void {
    this.selectedItemForEdit = null;
    this.recordHeading = '';
    this.formFieldOverrides = null;
    this.visibleFormFields = this.computeFieldsForTarget(null, false, true);
    this.showCreateForm = true;
  }

  /**
   * @description Opens the edit form; a sysadmin account first needs the own password
   *   (step-up confirmation, scope `user:{id}`). Cancelled = the form stays closed.
   * @param item Row of the table.
   * @returns Promise settled once the form is open (or the confirmation was cancelled).
   */
  override async handleEditFormOpened(item: any): Promise<void> {
    if (this.isSysadminAccount(item)) {
      if (!(await this.passwordConfirmation.confirm(`user:${item.id}`))) return;
      this.openEditForm(item);
      this.cd.markForCheck();
      return;
    }
    this.openEditForm(item);
  }

  /**
   * @description Whether a table row is a sysadmin account.
   * @param item Row of the table.
   */
  private isSysadminAccount(item: any): boolean {
    return Array.isArray(item?.roles) && item.roles.some((role: any) => role?.role_name === SYSADMIN_ROLE_NAME);
  }

  /**
   * @description Fills and shows the edit form of `item` (former body of handleEditFormOpened).
   * @param item Row of the table.
   */
  private openEditForm(item: any): void {
    const itemToEdit = this.withLabels({ ...item });
    this.recordHeading = itemToEdit.full_name || itemToEdit.user_email || '';
    if (itemToEdit.roles?.length > 0) itemToEdit.role_id = itemToEdit.roles[0].id;

    const explicitKeys: string[] = Array.isArray(itemToEdit.user_permissions) ? itemToEdit.user_permissions : [];
    // Extra permissions the signed-in user does not hold are not offered in the form, so they
    // are not pre-selected either. The API keeps them on the account untouched.
    const notOffered = new Set(this.ungrantablePermissionOptionIds());
    const explicitIds = this.permissionsCatalog
      .filter(p => explicitKeys.includes(p.permission_key))
      .map(p => String(p.id))
      .filter(id => !notOffered.has(id));
    const roleIds = this.rolePermissionOptionIds(itemToEdit.role_id);
    itemToEdit.permission_ids = Array.from(new Set([...explicitIds, ...roleIds]));

    const forced = this.isRoleForced(itemToEdit.role_id) || !!itemToEdit.two_fa_forced_by_admin;
    if (forced) {
      itemToEdit.enable_2fa = true;
    }

    if (this.isNeverBlockableRole(itemToEdit.role_id)) {
      itemToEdit.is_blocked = false;
    }

    this.formFieldOverrides = null;
    // Set first - computeFieldsForTarget() reads it for the photo rule.
    this.selectedItemForEdit = itemToEdit;
    this.visibleFormFields = this.computeFieldsForTarget(
      itemToEdit.role_id,
      !!itemToEdit.two_fa_forced_by_admin,
      false,
      this.isEmailLocked(itemToEdit),
      this.isOwnAccount(itemToEdit)
    );
    this.showCreateForm = true;
  }

    /**
   * @description Reacts to a role change in the open form: recomputes the fields, pre-selects
   * the permissions of the new role and, when 2FA is enforced, shows its checkbox checked.
   * @param event Field change reported by FormBuilderComponent.
   * @note When the new role does not enforce 2FA, the checkbox keeps its current value and
   *   becomes editable again.
   */
  handleFieldChanged(event: { columnName: string; value: any }): void {
    if (event.columnName !== 'role_id') return;

    const newRoleId = event.value !== '' && event.value !== null && event.value !== undefined
      ? Number(event.value)
      : null;
    const adminForced = !!this.selectedItemForEdit?.two_fa_forced_by_admin;

    this.visibleFormFields = this.computeFieldsForTarget(
      newRoleId,
      adminForced,
      !this.selectedItemForEdit,
      this.isEmailLocked(this.selectedItemForEdit),
      this.isOwnAccount(this.selectedItemForEdit)
    );

    const overrides: Record<string, any> = { permission_ids: this.rolePermissionOptionIds(newRoleId) };
    // Enforced 2FA is shown as checked; the API turns it on anyway (the locked field is not sent).
    if (this.isRoleForced(newRoleId) || adminForced) {
      overrides['enable_2fa'] = true;
    }
    this.formFieldOverrides = overrides;
    this.cd.markForCheck();
  }

    override handleFormSubmitted(formData: any): void {
    const payload = { ...formData };
    if (payload.role_id) payload.role_id = parseInt(payload.role_id, 10);

    // FormBuilderComponent initializes an untouched checkbox to '' (see its ngOnInit), which the
    // API rejects ("must be true or false"). Every checkbox field is sent as a real boolean.
    const CHECKED_VALUES: unknown[] = [true, 1, '1', 'true', 'on'];
    this.visibleFormFields
      .filter(field => field.type === 'checkbox' && field.column_name in payload)
      .forEach(field => { payload[field.column_name] = CHECKED_VALUES.includes(payload[field.column_name]); });

    const originalRoleId = this.selectedItemForEdit?.role_id !== undefined && this.selectedItemForEdit?.role_id !== null
      ? Number(this.selectedItemForEdit.role_id)
      : null;
    const roleChanged = !!payload.id && originalRoleId !== null && payload.role_id !== originalRoleId;

    if (roleChanged) {
      // The form said before saving that the extra permissions go with the old role (AC-14).
      payload.permission_ids = [];
    } else if (Array.isArray(payload.permission_ids)) {
      const roleIds = new Set(this.rolePermissionOptionIds(payload.role_id));
      payload.permission_ids = payload.permission_ids
        .filter((id: string | number) => !roleIds.has(String(id)))
        .map((id: string | number) => Number(id));
    } else {
      delete payload.permission_ids;
    }

    // The role the account has after saving. Read BEFORE locked fields are removed: on the own
    // account `role_id` is locked and therefore not sent, but the checks below still need it.
    const targetRoleId = payload.role_id;

    const nonEditableFields = this.visibleFormFields
      .filter(f => f.editable === false)
      .map(f => f.column_name);
    nonEditableFields.forEach(key => delete payload[key]);

    // Texts of the page, not fields of the account.
    ['status', 'status_label', 'extra_permissions_label', 'can_manage', 'activation_expires_at'].forEach(key => delete payload[key]);

    // The photo is saved by its own endpoint at once (AvatarEditorComponent), never with the account.
    this.formFields.filter(f => f.type === 'avatar').forEach(f => delete payload[f.column_name]);

    // A field hidden from the current user (e.g. "force 2FA" for a non-sysadmin) is never sent.
    // The form still carries its value from the edited record and the API refuses the key itself.
    const visibleFieldNames = new Set(this.visibleFormFields.map(f => f.column_name));
    this.formFields
      .filter(f => !visibleFieldNames.has(f.column_name))
      .forEach(f => delete payload[f.column_name]);

    const forcedNow = this.isRoleForced(targetRoleId);
    if (forcedNow) {
      delete payload.enable_2fa;
      delete payload.two_fa_forced_by_admin;
    }

    if (this.isNeverBlockableRole(targetRoleId)) {
      delete payload.is_blocked;
    }

    const ownEmailChanged = !!payload.id && !!payload.user_email && this.isOwnAccount(payload)
      && String(payload.user_email).toLowerCase() !== String(this.selectedItemForEdit?.user_email ?? '').toLowerCase();

    const request$: Core.Observable<any> = payload.id
      ? this.updateData(payload.id, payload)
      : this.dataHandler.postWithMeta(this.apiEndpoint, payload).pipe(Core.takeUntil(this.destroy$));
    request$.pipe(Core.finalize(() => { this.showCreateForm = false; this.formFieldOverrides = null; this.cd.markForCheck(); }))
      .subscribe({
        next: (res: any) => {
          // Own login e-mail changed: the header shows it at once; the API kept only this session,
          // the other tabs of this browser signed in as this account are ended as well.
          if (ownEmailChanged) {
            this.authService.setUserEmail(res?.data?.user_email ?? res?.user_email ?? payload.user_email);
            this.authService.endOtherTabs();
          }
          // Own name edited here: the header shows it at once.
          if (payload.id && 'full_name' in payload && this.isOwnAccount(payload)) {
            this.authService.setUserName(res?.data?.full_name ?? payload.full_name);
          }
          if (!payload.id && res?.meta?.activation_email_sent === false) {
            this.alertDialogService.open(this.t('activation_email_failed_title'), this.t('activation_email_failed'), 'warning');
          } else {
            this.alertDialogService.open(this.t('success_title'), payload.id ? this.t('account_updated') : this.t('account_created'), 'success');
          }
          this.refreshData();
        }
      });
  }

  handleResetPasswordFormOpened(item: any): void {
    this._resetPasswordTitle = this.t('reset_password_title_with_email').replace('{email}', item.user_email);
    this.selectedItemForEdit = { id: item.id, old_password: '', new_password: '' };
    this.showResetPasswordForm = true;
    this.cd.markForCheck();
  }

  handleResetPasswordFormSubmitted(formData: any): void {
    const payload = {
        old_password: formData.old_password,
        new_password: formData.new_password,
        new_password_confirmation: formData.new_password
    };
    this.dataHandler.put(`core/users/${formData.id}/change-password`, payload)
      .pipe(Core.finalize(() => { this.showResetPasswordForm = false; this.cd.markForCheck(); }))
      .subscribe({
        next: () => {
          // Own password: the API ended the other sessions; the other tabs of this browser share this login.
          if (this.isOwnAccount(formData)) this.authService.endOtherTabs();
          this.alertDialogService.open(this.t('success_title'), this.t('password_changed'), 'success');
        }
      });
  }

  handleResendActivation(item: any): void {
    if (item.activated_at) {
      this.alertDialogService.open(this.t('info_title'), this.t('account_already_active'), 'info');
      return;
    }

    this.dataHandler.post(`core/users/${item.id}/resend-activation`, {}).subscribe({
      next: () => this.alertDialogService.open(this.t('sent_title'), this.t('activation_email_resent'), 'success')
    });
  }

  /**
   * @description Sends another account a link to set a new password itself (AC-06), after a
   *   confirmation - nobody but the owner knows the password, the current one works until then.
   * @param item Row of the table / the open record.
   * @returns Promise settled when the request was sent or the confirmation cancelled.
   */
  async handlePasswordLink(item: any): Promise<void> {
    const confirmed = await this.confirmDialog.open(
      this.t('password_link_confirm_title'),
      this.t('password_link_confirm_message').replace('{email}', item.user_email),
      { confirm: this.t('password_link_confirm_button') }
    );
    if (!confirmed) return;
    this.dataHandler.post(`core/users/${item.id}/send-password-reset`, {}).subscribe({
      next: () => this.alertDialogService.open(this.t('sent_title'), this.t('password_link_sent').replace('{email}', item.user_email), 'success')
    });
  }

  override handleViewDetails(item: any): void {
    if (!item.id) return;
    this.getItemDetails(item.id).subscribe(details => {
      this.selectedItemForDetails = this.withLabels(details);
      this.recordHeading = details?.full_name || details?.user_email || '';
      this.showDetails = true;
      this.cd.markForCheck();
    });
  }

  // ── Email access policy modal ──────────────────────────────────────────

  openEmailAccessPolicyModal(): void {
    if (this.showEmailAccessPolicyModal) return;

    this.showEmailAccessPolicyModal = true;
    this.newRuleType = 'domain';
    this.newRuleValue = '';
    this.loadEmailAccessPolicy();
  }

  /**
   * @description Loads the e-mail access policy: the single source of both the policy modal and
   * the live e-mail check in the create form.
   * @note Call it for a sysadmin only; the endpoint refuses everyone else.
   */
  private loadEmailAccessPolicy(): void {
    this.emailAccessPolicyLoading = true;
    this.cd.markForCheck();

    this.resourceCache.get(EMAIL_ACCESS_POLICY_CACHE_KEY,
      () => this.dataHandler.get<{ primary_email_domain: string | null; rules: EmailAccessRule[] }>('core/email-access-policy')).subscribe({
      next: (res) => {
        this.primaryEmailDomain = res.primary_email_domain;
        this.savedPrimaryEmailDomain = res.primary_email_domain;
        this.emailAccessRules = res.rules || [];
        this.emailAccessPolicyLoading = false;
        this.cd.markForCheck();
      },
      error: () => {
        this.emailAccessPolicyLoading = false;
        this.cd.markForCheck();
      }
    });
  }

  /** @description Closes the policy popup (close buttons, Escape, backdrop) - not while saving. */
  closeEmailAccessPolicyModal(): void {
    if (this.emailAccessPolicySaving) return;
    this.showEmailAccessPolicyModal = false;
  }

  /**
   * @description Asks before a policy change that takes the access from accounts (AC-04): the API
   *   says who would lose it (nothing is saved), the dialog names them. A change that would lock
   *   out the signed-in sysadmin is stopped here (the API refuses it as well).
   * @param change `{primary_email_domain}` or `{remove_rule_id}`.
   * @returns True = go on (nobody loses the access, or confirmed).
   */
  private async confirmPolicyChange(change: { primary_email_domain?: string | null; remove_rule_id?: number }): Promise<boolean> {
    let impact: { count: number; accounts: { full_name: string; user_email: string }[]; locks_you_out: boolean };
    try {
      impact = await firstValueFrom(this.dataHandler.post<any>('core/email-access-policy/impact', change));
    } catch {
      return false; // the error dialog of the data handler said why
    }
    if (impact?.locks_you_out) {
      this.alertDialogService.open(this.t('policy_impact_title'), this.i18n.getValue('data-handler.email_policy_self_lockout'), 'warning');
      return false;
    }
    if (!impact?.count) return true;

    const listed = (impact.accounts || []).map(account => `${account.full_name} (${account.user_email})`);
    const more = impact.count - listed.length;
    const accounts = listed.join(', ') + (more > 0 ? ` ${this.t('policy_impact_more').replace('{count}', String(more))}` : '');
    return this.confirmDialog.open(
      this.t('policy_impact_title'),
      this.t('policy_impact_message').replace('{count}', String(impact.count)).replace('{accounts}', accounts),
      { confirm: this.t('policy_impact_confirm') }
    );
  }

  /**
   * @description Text about the accounts signed out by a policy change (`meta.sessions_revoked`).
   * @param meta Meta of the answer.
   * @returns ' N accounts were signed out.' or ''.
   */
  private revokedText(meta: any): string {
    const revoked = Number(meta?.sessions_revoked ?? 0);
    return revoked > 0 ? ' ' + this.t('policy_sessions_revoked').replace('{count}', String(revoked)) : '';
  }

  async savePrimaryDomain(): Promise<void> {
    if (this.emailAccessPolicySaving) return;
    const domain = this.primaryEmailDomain?.trim() || null;
    if (domain !== (this.savedPrimaryEmailDomain || null) && !(await this.confirmPolicyChange({ primary_email_domain: domain }))) return;
    this.emailAccessPolicySaving = true;
    this.cd.markForCheck();

    this.dataHandler.putWithMeta<any>('core/email-access-policy/primary-domain', {
      primary_email_domain: domain,
    }).subscribe({
      next: (res) => {
        const setting: any = res?.data;
        this.resourceCache.invalidate(EMAIL_ACCESS_POLICY_CACHE_KEY);
        this.emailAccessPolicySaving = false;
        this.primaryEmailDomain = setting?.primary_email_domain ?? this.primaryEmailDomain;
        this.savedPrimaryEmailDomain = this.primaryEmailDomain?.trim() || null;
        this.alertDialogService.open(this.t('saved_title'), this.t('primary_domain_saved') + this.revokedText(res?.meta), 'success');
        this.cd.markForCheck();
      },
      error: () => {
        this.emailAccessPolicySaving = false;
        this.cd.markForCheck();
      }
    });
  }

  addEmailAccessRule(): void {
    const value = this.newRuleValue.trim();
    if (!value) return;

    this.dataHandler.post<EmailAccessRule>('core/email-access-policy/rules', {
      type: this.newRuleType,
      value,
    }).subscribe({
      next: (rule) => {
        this.resourceCache.invalidate(EMAIL_ACCESS_POLICY_CACHE_KEY);
        this.emailAccessRules = [...this.emailAccessRules, rule];
        this.newRuleValue = '';
        this.cd.markForCheck();
      }
    });
  }

  async removeEmailAccessRule(id: number): Promise<void> {
    if (!(await this.confirmPolicyChange({ remove_rule_id: id }))) return;
    this.dataHandler.deleteWithMeta(`core/email-access-policy/rules/${id}`).subscribe({
      next: (res) => {
        this.resourceCache.invalidate(EMAIL_ACCESS_POLICY_CACHE_KEY);
        this.emailAccessRules = this.emailAccessRules.filter(r => r.id !== id);
        const revoked = this.revokedText(res?.meta);
        if (revoked) this.alertDialogService.open(this.t('saved_title'), revoked.trim(), 'success');
        this.cd.markForCheck();
      }
    });
  }

  get domainRules(): EmailAccessRule[] {
    return this.emailAccessRules.filter(r => r.type === 'domain');
  }

  get emailRules(): EmailAccessRule[] {
    return this.emailAccessRules.filter(r => r.type === 'email');
  }

}