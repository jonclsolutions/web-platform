/**
 * @file edit-roles.component.ts
 * @path src/app/admin/core-pages/edit-roles/edit-roles.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Role & permission management screen. Master-detail layout: a scrollable,
 *              searchable role list on the left, and the currently selected role's
 *              permission checklist (grouped by module, then by resource) on the right.
 *              This intentionally replaces an earlier "matrix" layout (all roles as
 *              columns) which does not scale once there are more than a handful of
 *              roles - the role list here can grow arbitrarily without affecting page
 *              width or readability.
 *              System roles (sysadmin) are shown read-only - their name, description, and
 *              permissions cannot be changed here (enforced both in the UI and, as the source of
 *              truth, on the backend).
 *              Unsaved edits are real differences against the stored role (checking and
 *              unchecking the same box is no change); leaving the page, switching the role or
 *              closing the browser tab with them asks first. Creating, deleting and changing
 *              permissions are confirmed with the password (API step-up, the shared
 *              password-confirmation interceptor asks). Before a save the role is read again - a
 *              change made meanwhile elsewhere is shown and only overwritten after a question.
 *              "Refresh all" merges fresh data without losing unsaved edits.
 *              An action of a page (create / update / delete) needs its view: ticking one
 *              ticks the view, unticking the view asks to untick the actions too.
 * @dependencies
 * - BaseDataComponent: data handler, i18n, initWithAuthCheck (login, "Refresh all", background refresh)
 * - ResourceCacheService: TTL cache of the permission catalogue and the role list
 * - ConfirmDialogService: questions (switch / leave with unsaved edits, conflicts, view dependency, delete)
 * - RoleOptionsService: shared role options cache of the account pages (invalidated after changes)
 * - ExportPopupBuilderComponent, PageHeaderComponent
 * - LeaveConfirmable (unsavedTextsGuard on the route)
 */

import { Component, HostListener, inject } from '@angular/core';
import { CommonModule, formatDate } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import * as XLSX from 'xlsx';
import * as Core from '../../../shared/imports/core-providers';
import { BaseDataComponent } from '../../components/base-data/base-data.component';
import { ResourceCacheService } from '../../../core/services/resource-cache.service';
import { ConfirmDialogService } from '../../../core/services/confirm-dialog.service';
import { RoleOptionsService } from '../../../core/services/role-options.service';
import { ExportPopupBuilderComponent, ExportColumnOption, ExportSelection } from '../../components/builders/export-popup-builder/export-popup-builder.component';
import { PageHeaderComponent } from '../../components/page-header/page-header.component';
import { LeaveConfirmable } from '../../components/translation-editor/unsaved-texts.guard';
import { spreadsheetSafe } from '../../../shared/utils/spreadsheet-safe';
import { RecordAuthorshipComponent } from '../../components/record-history/record-authorship.component';

interface CorePermission {
  id: number;
  permission_key: string;
  description: string | null;
  module: string;
  /** Gives access to personal data, accounts, logs or deleting (API CorePermission::isSensitive). */
  sensitive?: boolean;
}

interface CoreRole {
  id?: number;
  role_name: string;
  description: string | null;
  is_protected: boolean;
  forces_2fa: boolean;
  users_count: number;
  permissions: string[];
  deleted_at?: string | null;
  created_at?: string;
  updated_at?: string;
}

/** One of the recognized CRUD actions at the end of the key - see parsePermissionKey(). */
type PermissionAction = 'view' | 'create' | 'update' | 'delete';
const ACTION_SUFFIXES: PermissionAction[] = ['view', 'create', 'update', 'delete'];
const ACTION_ORDER: Record<PermissionAction, number> = { view: 0, create: 1, update: 2, delete: 3 };

/** Internal (not displayed) key of the catch-all group for permissions without a recognizable pattern. */
const GENERAL_RESOURCE_KEY = '__general__';

/** How long the "saved / created / deleted" mark stays (ms). */
export const STATUS_MARK_MS = 4000;

/** Second grouping level - one resource inside a module, e.g. "News". */
interface PermissionResourceGroup {
  resourceKey: string;
  resourceLabel: string;
  items: CorePermission[];
}

/** First grouping level - one module (the core or an application), holds its resources. */
interface PermissionModuleGroup {
  module: string;
  moduleLabel: string;
  resources: PermissionResourceGroup[];
}

/** Place of a permission in the catalogue: its resource and its action. */
interface PermissionPlace {
  resourceKey: string;
  action: PermissionAction | null;
}

/**
 * @description Keys added and removed between two permission lists.
 * @param before Stored keys.
 * @param after Keys of the form (or the newer stored keys).
 * @returns `{ added, removed }`, each sorted.
 */
export function permissionDiff(before: Iterable<string>, after: Iterable<string>): { added: string[]; removed: string[] } {
  const was = new Set(before);
  const now = new Set(after);
  return {
    added: [...now].filter(key => !was.has(key)).sort(),
    removed: [...was].filter(key => !now.has(key)).sort(),
  };
}

@Component({
  selector: 'app-edit-roles',
  standalone: true,
  imports: [CommonModule, FormsModule, ExportPopupBuilderComponent, PageHeaderComponent, RecordAuthorshipComponent],
  templateUrl: './edit-roles.component.html',
  styleUrls: ['../../shared-styles/theme.css', './edit-roles.component.css'],
})
export class EditRolesComponent extends BaseDataComponent<CoreRole> implements Core.OnInit, LeaveConfirmable {
  apiEndpoint = 'core/roles';
  protected override translationSection: string = 'edit-roles';
  /** Roles and the catalogue come as plain arrays - loaded by `refreshData()`, no paginated list. */
  protected override usesPaginatedList = false;

  private resourceCache = inject(ResourceCacheService);
  /** App confirmation dialog (replaces window.confirm, finding #48). */
  private confirmDialog = inject(ConfirmDialogService);
  private router = inject(Router);
  private readonly PERMISSIONS_CACHE_KEY = 'edit-roles:permissions';
  private readonly PERMISSIONS_TTL_MS = 10 * 60 * 1000;
  private readonly ROLES_CACHE_KEY = 'edit-roles:roles';
  private readonly ROLES_TTL_MS = 2 * 60 * 1000;

  draftForcesTwoFa = false;
  newRoleForcesTwoFa = false;

  public override t(key: string): string {
    return this.i18n.getValue(`edit-roles.${key}`);
  }
  // ── Export ─────
  showExportPopup = false;
  isExporting = false;
  get exportColumnOptions(): ExportColumnOption[] { return this.getRoleExportColumns(); }

  constructor(
    dataHandler: Core.DataHandler,
    cd: Core.ChangeDetectorRef,
    genericTableService: Core.GenericTableService,
    private roleOptionsService: RoleOptionsService
  ) {
    super(dataHandler, cd, genericTableService);
  }

  isLoading = true;
  /** The first load failed - the page shows the message and "Try again". */
  loadError: string | null = null;
  /** The data were loaded once - later loads (refresh) are merged into the page. */
  private loaded = false;
  permissionGroups: PermissionModuleGroup[] = [];
  /** permission_key → its resource and action (view dependency, full group toggles). */
  private permissionPlaces = new Map<string, PermissionPlace>();
  /** resourceKey → all its permissions (whatever the search shows). */
  private resourceItems = new Map<string, CorePermission[]>();
  /** permission_key → the permission (sensitive flag). */
  private permissionByKey = new Map<string, CorePermission>();

  /** Text of the short "saved / created / deleted" mark (null = none). */
  statusMessage: string | null = null;
  private statusTimer: ReturnType<typeof setTimeout> | null = null;

  /** More readable alias of the inherited `this.data` (array of roles) - same semantics. */
  get roles(): CoreRole[] { return this.data; }
  set roles(value: CoreRole[]) { this.data = value; }

  // ── Role list (left panel) ──────────────────────────────────────────
  roleSearch = '';

  get filteredRoles(): CoreRole[] {
    const source = (this.roles ?? []).filter((r): r is CoreRole => !!r);
    const term = this.roleSearch.trim().toLowerCase();
    if (!term) return source;
    return source.filter(r =>
      r.role_name.toLowerCase().includes(term) ||
      (r.description ?? '').toLowerCase().includes(term)
    );
  }

  trackByRoleId(_index: number, role: CoreRole): number | undefined {
    return role?.id;
  }

  /**
   * @description Description of a permission in the admin language - the translation of the
   *   `permission-descriptions` section, else the stored (English) description.
   * @param perm Permission row.
   * @returns The description, '' when there is none.
   */
  permissionDescription(perm: CorePermission): string {
    const translated = this.i18n.getMergedSection('permission-descriptions')[perm.permission_key];
    return typeof translated === 'string' ? translated : (perm.description ?? '');
  }

  /**
   * @description Inflects "N user / users" (or the Czech equivalent) by the count - the JSON
   * ALWAYS carries 4 forms (`users_zero/one/few/many`); languages without the Czech 3-form
   * pluralization (e.g. English) simply have identical `few` / `many`.
   * Czech rule: 0 -> many, 1 -> one, 2-4 -> few, 5+ -> many.
   */
  usersCountLabel(count: number): string {
    let key: string;
    if (count === 0) key = 'users_zero';
    else if (count === 1) key = 'users_one';
    else if (count >= 2 && count <= 4) key = 'users_few';
    else key = 'users_many';
    return `${count} ${this.t(key)}`;
  }

  // ── Detail of the selected role (right panel) ─────────────────────────────────
  selectedRole: CoreRole | null = null;
  currentPermissions = new Set<string>();
  isSavingPermissions = false;

  isEditingDetails = false;
  draftName = '';
  draftDescription = '';
  isSavingDetails = false;

  // ── New role form ─────────────────────────────────────────
  showNewRoleForm = false;
  newRoleName = '';
  newRoleDescription = '';
  isCreatingRole = false;
  newRoleError = '';

  // ── Role deletion (standard confirm dialog) ──────────────
  isDeletingRole = false;

  // ── Search in the permission checklist ─────────────────────────────
  permissionSearch = '';

  get visiblePermissionGroups(): PermissionModuleGroup[] {
    const term = this.permissionSearch.trim().toLowerCase();
    if (!term) return this.permissionGroups;

    return this.permissionGroups
      .map(group => ({
        ...group,
        resources: group.resources
          .map(resource => ({
            ...resource,
            items: resource.items.filter(p =>
              p.permission_key.toLowerCase().includes(term) ||
              this.permissionDescription(p).toLowerCase().includes(term) ||
              resource.resourceLabel.toLowerCase().includes(term)
            ),
          }))
          .filter(resource => resource.items.length > 0),
      }))
      .filter(group => group.resources.length > 0);
  }

  // ── Unsaved edits ────────────────────────────────────────────────────

  /** @returns The checklist differs from the stored permissions of the role (a real change, not a click count). */
  get isPermissionsDirty(): boolean {
    if (!this.selectedRole) return false;
    const { added, removed } = permissionDiff(this.selectedRole.permissions ?? [], this.currentPermissions);
    return added.length > 0 || removed.length > 0;
  }

  /** @returns The open name / description / 2FA form differs from the stored role. */
  get isDetailsDirty(): boolean {
    const role = this.selectedRole;
    if (!role || !this.isEditingDetails) return false;
    return this.draftName.trim() !== role.role_name
      || this.draftDescription.trim() !== (role.description ?? '')
      || this.draftForcesTwoFa !== !!role.forces_2fa;
  }

  /** @returns The open new role form holds something typed. */
  get isNewRoleDirty(): boolean {
    return this.showNewRoleForm && (!!this.newRoleName.trim() || !!this.newRoleDescription.trim() || this.newRoleForcesTwoFa);
  }

  /** @returns Anything on the page would be lost by leaving it. */
  get hasUnsavedChanges(): boolean {
    return this.isPermissionsDirty || this.isDetailsDirty || this.isNewRoleDirty;
  }

  /** @returns Sensitive permissions the unsaved checklist adds to the role (a warning in the save bar). */
  get addedSensitiveKeys(): string[] {
    if (!this.selectedRole) return [];
    return permissionDiff(this.selectedRole.permissions ?? [], this.currentPermissions).added
      .filter(key => this.isSensitive(key));
  }

  /**
   * @description Leaving the page (unsavedTextsGuard): at once without unsaved edits, otherwise
   *   after the answer of the confirmation.
   * @returns true = leave, false = stay; a promise while the confirmation is open.
   */
  confirmLeave(): boolean | Promise<boolean> {
    if (!this.hasUnsavedChanges) return true;
    return this.confirmDialog.open(this.t('leave_confirm_title'), this.t('leave_confirm_message'), {
      confirm: this.t('leave_confirm_button'),
      cancel: this.t('leave_stay_button'),
    });
  }

  /**
   * @description The browser asks before closing / reloading the tab with unsaved edits.
   * @param event beforeunload.
   */
  @HostListener('window:beforeunload', ['$event'])
  onBeforeUnload(event: BeforeUnloadEvent): void {
    if (this.hasUnsavedChanges) {
      event.preventDefault();
      event.returnValue = '';
    }
  }

  // ── Loading ────────────────────────────────────────────────────────

  /** @description Login check, "Refresh all" and the background refresh (BaseDataComponent) → refreshData(). */
  override ngOnInit(): void {
    this.initWithAuthCheck(this.router);
  }

  /** @description Stops the timer of the status mark. */
  override ngOnDestroy(): void {
    if (this.statusTimer) clearTimeout(this.statusTimer);
    super.ngOnDestroy();
  }

  /**
   * @description Loads the page data: the first time from the cache, later ("Refresh all", the
   *   background refresh, a new login) fresh - merged without losing unsaved edits.
   */
  override refreshData(): void {
    this.load(this.loaded);
  }

  /** @description "Try again" of a failed first load. */
  retryLoad(): void {
    this.load(true);
  }

  /**
   * @description Loads the permission catalogue, then the roles.
   * @param force true = past the caches.
   * @param preferred Role to select after the load (a created role), by id or name.
   * @note An error dialog comes from DataHandler; the page only shows its state (first load).
   */
  private load(force: boolean, preferred?: { id?: number; name?: string }): void {
    if (force) {
      this.resourceCache.invalidate(this.PERMISSIONS_CACHE_KEY);
      this.resourceCache.invalidate(this.ROLES_CACHE_KEY);
    }
    if (!this.loaded) {
      this.isLoading = true;
      this.loadError = null;
    }

    const failed = (key: string) => {
      this.isLoading = false;
      if (!this.loaded) this.loadError = this.t(key);
      this.cd.markForCheck();
    };

    this.resourceCache.get(
      this.PERMISSIONS_CACHE_KEY,
      () => this.dataHandler.get<CorePermission[]>('core/permissions'),
      this.PERMISSIONS_TTL_MS
    ).subscribe({
      next: (permissions) => {
        this.permissionGroups = this.buildPermissionGroups(permissions || []);
        this.resourceCache.get(this.ROLES_CACHE_KEY, () => this.loadAllData(), this.ROLES_TTL_MS).subscribe({
          next: (roles) => this.applyLoadedRoles(roles || [], preferred),
          error: () => failed('load_roles_error'),
        });
      },
      error: () => failed('load_permissions_error'),
    });
  }

  /**
   * @description Puts a loaded role list into the page. The first load (or a created role)
   *   selects a role; a reload keeps the selected role with its unsaved edits - only the stored
   *   state is replaced, so the edits are compared with the newest stored permissions. A created
   *   role is shown at once only when nothing is unsaved, otherwise after the switch question.
   * @param roles Roles of the API.
   * @param preferred Role to select (after creating it).
   */
  private applyLoadedRoles(roles: CoreRole[], preferred?: { id?: number; name?: string }): void {
    const firstLoad = !this.loaded;
    this.roles = roles.filter((r): r is CoreRole => !!r);
    this.isLoading = false;
    this.loadError = null;
    this.loaded = true;

    const preferredRole = preferred && this.roles.find(r =>
      (preferred.id !== undefined && r.id === preferred.id) ||
      (preferred.name !== undefined && r.role_name === preferred.name));

    if (preferredRole && !firstLoad && this.selectedRole && (this.isPermissionsDirty || this.isDetailsDirty)) {
      // a created role with unsaved edits of the shown one: keep them, switch only after the question
      this.mergeSelectedRole();
      void this.selectRole(preferredRole);
    } else if (preferredRole) {
      this.showRole(preferredRole);
    } else if (firstLoad || !this.selectedRole) {
      if (this.roles.length > 0) this.showRole(this.roles[0]);
    } else {
      this.mergeSelectedRole();
    }
    this.cd.markForCheck();
  }

  /**
   * @description After a reload: the selected role takes its stored state; the checklist and
   *   the open detail form keep unsaved edits (the rest follows the stored role). A role deleted
   *   elsewhere is replaced by the first one, with a mark.
   */
  private mergeSelectedRole(): void {
    const current = this.selectedRole!;
    const fresh = this.roles.find(r => r.id === current.id);
    if (!fresh) {
      this.showRole(this.roles[0] ?? null);
      this.showStatus(this.t('role_removed_elsewhere').replace('{name}', current.role_name));
      return;
    }
    const keepPermissions = this.isPermissionsDirty;
    const keepDetails = this.isDetailsDirty;
    this.selectedRole = fresh;
    if (!keepPermissions) this.currentPermissions = new Set(fresh.permissions);
    if (!keepDetails) this.resetDrafts(fresh);
  }

  // ── Parsing and grouping of permission keys (module -> resource) ───────────

  private parsePermissionKey(perm: CorePermission): { resourceKey: string; resourceLabel: string; action: PermissionAction | null } {
    const key = perm.permission_key;
    const modulePrefix = `${perm.module}-`;
    const residual = key.startsWith(modulePrefix) ? key.slice(modulePrefix.length) : key;

    for (const action of ACTION_SUFFIXES) {
      const suffix = `-${action}`;
      if (residual.endsWith(suffix) && residual.length > suffix.length) {
        const rawResource = residual.slice(0, -suffix.length);
        return {
          resourceKey: `${perm.module}:${rawResource}`,
          resourceLabel: this.resourceLabel(perm.module, rawResource),
          action,
        };
      }
    }

    return {
      resourceKey: `${perm.module}:${GENERAL_RESOURCE_KEY}`,
      resourceLabel: this.t('general_resource_label'),
      action: null,
    };
  }

  /**
   * @description Name of a page (resource) of a module in the admin language:
   *   `resource_<module>_<resource>` of the section (the core and every application provide
   *   theirs), else derived from the key (e.g. "edit-website" -> "Edit Website").
   * @param module `module` of the permission.
   * @param rawResource Resource part of the key.
   * @returns The label.
   */
  resourceLabel(module: string, rawResource: string): string {
    const translated = this.i18n.getMergedSection(this.translationSection)[`resource_${module}_${rawResource}`];
    if (typeof translated === 'string' && translated) return translated;
    return rawResource
      .split('-')
      .filter(Boolean)
      .map(word => word.charAt(0).toUpperCase() + word.slice(1))
      .join(' ');
  }

  private buildPermissionGroups(permissions: CorePermission[]): PermissionModuleGroup[] {
    const moduleMap = new Map<string, Map<string, PermissionResourceGroup>>();
    this.permissionPlaces = new Map();
    this.resourceItems = new Map();
    this.permissionByKey = new Map();

    for (const perm of permissions) {
      const moduleKey = perm.module || 'core';
      const { resourceKey, resourceLabel, action } = this.parsePermissionKey(perm);
      this.permissionPlaces.set(perm.permission_key, { resourceKey, action });
      this.permissionByKey.set(perm.permission_key, perm);

      if (!moduleMap.has(moduleKey)) moduleMap.set(moduleKey, new Map());
      const resourceMap = moduleMap.get(moduleKey)!;

      if (!resourceMap.has(resourceKey)) {
        resourceMap.set(resourceKey, { resourceKey, resourceLabel, items: [] });
      }
      resourceMap.get(resourceKey)!.items.push(perm);
    }

    const groups: PermissionModuleGroup[] = Array.from(moduleMap.entries()).map(([module, resourceMap]) => ({
      module,
      moduleLabel: this.moduleLabel(module),
      resources: this.sortResourceGroups(Array.from(resourceMap.values())),
    }));

    groups.forEach(group => {
      group.resources.forEach(resource => {
        resource.items.sort((a, b) => {
          const parsedA = this.permissionPlaces.get(a.permission_key)?.action;
          const parsedB = this.permissionPlaces.get(b.permission_key)?.action;
          if (parsedA && parsedB) return ACTION_ORDER[parsedA] - ACTION_ORDER[parsedB];
          return a.permission_key.localeCompare(b.permission_key, 'cs');
        });
        this.resourceItems.set(resource.resourceKey, resource.items);
      });
    });

    return groups;
  }

  /** @description Resources by label; the catch-all "general" group of a module last. */
  private sortResourceGroups(resources: PermissionResourceGroup[]): PermissionResourceGroup[] {
    const isGeneral = (r: PermissionResourceGroup) => r.resourceKey.endsWith(`:${GENERAL_RESOURCE_KEY}`);
    return resources.sort((a, b) => {
      if (isGeneral(a) !== isGeneral(b)) return isGeneral(a) ? 1 : -1;
      return a.resourceLabel.localeCompare(b.resourceLabel, 'cs');
    });
  }

  /**
   * @description Name of a module: `module_<module>` of the section (the core and every
   *   application provide theirs).
   * @param module `module` of the permission.
   */
  moduleLabel(module: string): string {
    return this.t(`module_${module}`);
  }

  /**
   * @description Whether a permission is sensitive (personal data, accounts, logs, deleting).
   * @param permissionKey Key of the permission.
   * @returns The flag of the API catalogue.
   */
  isSensitive(permissionKey: string): boolean {
    return !!this.permissionByKey.get(permissionKey)?.sensitive;
  }

  trackByModule(_index: number, group: PermissionModuleGroup): string {
    return group.module;
  }

  trackByResourceKey(_index: number, resource: PermissionResourceGroup): string {
    return resource.resourceKey;
  }

  trackByPermKey(_index: number, perm: CorePermission): number {
    return perm.id;
  }

  // ── Role selection in the left list ─────────────────────────────────────────

  /**
   * @description Keyboard choice of a role in the list (Enter / Space on the focused item).
   * @param event Keydown event (Space would scroll the list).
   * @param role Role of the item.
   */
  onRoleKey(event: Event, role: CoreRole): void {
    event.preventDefault();
    void this.selectRole(role);
  }

  /**
   * @description Shows a role in the editor; with unsaved changes the user is asked first.
   * @param role Role from the list.
   * @returns Promise settled after the (optional) confirmation.
   */
  async selectRole(role: CoreRole): Promise<void> {
    if (role === this.selectedRole) return;
    if (this.isPermissionsDirty || this.isDetailsDirty) {
      const confirmed = await this.confirmDialog.open(this.t('confirm_unsaved_switch_title'), this.t('confirm_unsaved_switch'));
      if (!confirmed) return;
    }
    this.showRole(role);
    this.cd.markForCheck();
  }

  /**
   * @description Puts a role into the editor (no question) - its stored permissions, closed
   *   detail form, empty permission search.
   * @param role Role, null = none.
   */
  private showRole(role: CoreRole | null): void {
    this.selectedRole = role;
    this.currentPermissions = new Set(role?.permissions ?? []);
    this.isEditingDetails = false;
    if (role) this.resetDrafts(role);
    this.permissionSearch = '';
  }

  /** @description Detail form values from the stored role. */
  private resetDrafts(role: CoreRole): void {
    this.draftName = role.role_name;
    this.draftDescription = role.description ?? '';
    this.draftForcesTwoFa = !!role.forces_2fa;
  }

  // ── Permission checklist of the selected role ───────────────────────────────────

  isChecked(permissionKey: string): boolean {
    return this.currentPermissions.has(permissionKey);
  }

  /**
   * @description The view permission of the same page, when `permissionKey` is its create /
   *   update / delete.
   * @param permissionKey Key of an action.
   * @returns The view key, or null.
   */
  viewKeyOf(permissionKey: string): string | null {
    const place = this.permissionPlaces.get(permissionKey);
    if (!place?.action || place.action === 'view') return null;
    return this.resourceItems.get(place.resourceKey)
      ?.find(p => this.permissionPlaces.get(p.permission_key)?.action === 'view')?.permission_key ?? null;
  }

  /**
   * @description Checked actions (create / update / delete) that need this view permission.
   * @param permissionKey Key of a view permission.
   * @returns Their keys ([] for other permissions).
   */
  checkedDependentsOf(permissionKey: string): string[] {
    const place = this.permissionPlaces.get(permissionKey);
    if (place?.action !== 'view') return [];
    return (this.resourceItems.get(place.resourceKey) ?? [])
      .filter(p => p.permission_key !== permissionKey && this.permissionPlaces.get(p.permission_key)?.action)
      .map(p => p.permission_key)
      .filter(key => this.currentPermissions.has(key));
  }

  /**
   * @description Ticks / unticks one permission. Ticking an action ticks the view of its page
   *   (without it the action cannot be reached); unticking a view with ticked actions asks to
   *   untick them too - "keep" leaves everything as it was.
   * @param permissionKey Key of the permission.
   * @param event Change event of the checkbox (put back after "keep").
   * @returns Promise settled after the (optional) question.
   */
  async togglePermission(permissionKey: string, event?: Event): Promise<void> {
    if (!this.selectedRole || this.selectedRole.is_protected) return;

    if (!this.currentPermissions.has(permissionKey)) {
      this.currentPermissions.add(permissionKey);
      const view = this.viewKeyOf(permissionKey);
      if (view) this.currentPermissions.add(view);
      return;
    }

    const dependents = this.checkedDependentsOf(permissionKey);
    if (dependents.length > 0) {
      const confirmed = await this.confirmDialog.open(
        this.t('confirm_remove_view_title'),
        this.t('confirm_remove_view').replace('{keys}', dependents.join(', ')),
        { confirm: this.t('btn_remove_view_all'), cancel: this.t('btn_keep_view') },
      );
      if (!confirmed) {
        const box = event?.target as HTMLInputElement | undefined;
        if (box) box.checked = true;
        return;
      }
      dependents.forEach(key => this.currentPermissions.delete(key));
    }
    this.currentPermissions.delete(permissionKey);
    this.cd.markForCheck();
  }

  discardPermissionChanges(): void {
    if (!this.selectedRole) return;
    this.currentPermissions = new Set(this.selectedRole.permissions);
  }

  /** @returns All permissions of the module (also those hidden by the search). */
  private moduleItems(group: PermissionModuleGroup): CorePermission[] {
    const full = this.permissionGroups.find(g => g.module === group.module) ?? group;
    return full.resources.flatMap(r => this.resourceItemsOf(r));
  }

  /** @returns All permissions of the page (also those hidden by the search). */
  private resourceItemsOf(resource: PermissionResourceGroup): CorePermission[] {
    return this.resourceItems.get(resource.resourceKey) ?? resource.items;
  }

  /** @description Ticks / unticks a list of permissions together: all ticked → all off, otherwise all on. */
  private toggleAll(items: CorePermission[]): void {
    const shouldCheckAll = !items.every(p => this.currentPermissions.has(p.permission_key));
    items.forEach(perm => {
      if (shouldCheckAll) this.currentPermissions.add(perm.permission_key);
      else this.currentPermissions.delete(perm.permission_key);
    });
  }

  isModuleFullyChecked(group: PermissionModuleGroup): boolean {
    const items = this.moduleItems(group);
    return items.length > 0 && items.every(p => this.currentPermissions.has(p.permission_key));
  }

  isModulePartiallyChecked(group: PermissionModuleGroup): boolean {
    const items = this.moduleItems(group);
    const checkedCount = items.filter(p => this.currentPermissions.has(p.permission_key)).length;
    return checkedCount > 0 && checkedCount < items.length;
  }

  /**
   * @description The module box ticks / unticks the WHOLE module - also permissions hidden by
   *   the search (the hint under the search says so).
   * @param group Module (a filtered copy is fine).
   */
  toggleModuleGroup(group: PermissionModuleGroup): void {
    if (!this.selectedRole || this.selectedRole.is_protected) return;
    this.toggleAll(this.moduleItems(group));
  }

  isResourceFullyChecked(resource: PermissionResourceGroup): boolean {
    const items = this.resourceItemsOf(resource);
    return items.length > 0 && items.every(p => this.currentPermissions.has(p.permission_key));
  }

  isResourcePartiallyChecked(resource: PermissionResourceGroup): boolean {
    const items = this.resourceItemsOf(resource);
    const checkedCount = items.filter(p => this.currentPermissions.has(p.permission_key)).length;
    return checkedCount > 0 && checkedCount < items.length;
  }

  /**
   * @description The page box ticks / unticks the WHOLE page - also permissions hidden by the search.
   * @param resource Page (a filtered copy is fine).
   */
  toggleResourceGroup(resource: PermissionResourceGroup): void {
    if (!this.selectedRole || this.selectedRole.is_protected) return;
    this.toggleAll(this.resourceItemsOf(resource));
  }

  // ── Saving ─────────────────────────────────────────────────────────

  /**
   * @description Reads the role again before a save (no error dialog).
   * @param id Role id.
   * @returns The stored role; 'gone' when it no longer exists; null when it could not be read
   *   (the save goes on - the API decides).
   */
  private async storedRole(id: number): Promise<CoreRole | 'gone' | null> {
    try {
      return await firstValueFrom(this.dataHandler.getQuietly<CoreRole>(`core/roles/${id}`));
    } catch (err: any) {
      return err?.status === 404 ? 'gone' : null;
    }
  }

  /**
   * @description A role deleted meanwhile elsewhere: says so and reloads the list.
   * @param role The role of the page.
   */
  private roleGone(role: CoreRole): void {
    this.alertDialogService.open(this.t('error_title'), this.t('role_gone_error').replace('{name}', role.role_name), 'danger');
    this.roleOptionsService.invalidate();
    this.load(true);
  }

  /**
   * @description Saves the permissions of the role. The role is read first: permissions changed
   *   meanwhile elsewhere are listed and overwritten only after "overwrite". The API asks for the
   *   password (interceptor); a cancelled password keeps the edits.
   * @returns Promise settled after the save.
   */
  async savePermissions(): Promise<void> {
    if (!this.selectedRole || this.selectedRole.is_protected || this.isSavingPermissions || !this.isPermissionsDirty) return;

    const role = this.selectedRole;
    this.isSavingPermissions = true;
    this.cd.markForCheck();

    const stored = await this.storedRole(role.id!);
    if (stored === 'gone') {
      this.isSavingPermissions = false;
      this.roleGone(role);
      return;
    }
    if (stored && Array.isArray(stored.permissions)) {
      const { added, removed } = permissionDiff(role.permissions ?? [], stored.permissions ?? []);
      if (added.length || removed.length) {
        const overwrite = await this.confirmDialog.open(this.t('conflict_title'), this.t('conflict_permissions')
          .replace('{added}', added.join(', ') || '-')
          .replace('{removed}', removed.join(', ') || '-'), {
          confirm: this.t('btn_overwrite'),
          cancel: this.t('btn_cancel'),
        });
        if (!overwrite) {
          this.isSavingPermissions = false;
          this.cd.markForCheck();
          return;
        }
      }
    }

    const keys = Array.from(this.currentPermissions);
    this.dataHandler.put<CoreRole>(`core/roles/${role.id}/permissions`, { permission_keys: keys }).subscribe({
      next: () => {
        this.isSavingPermissions = false;
        this.applyUpdatedRole({ ...role, permissions: keys, users_count: stored?.users_count ?? role.users_count });
        this.resourceCache.invalidate(this.ROLES_CACHE_KEY);
        this.showStatus(this.t('save_permissions_success').replace('{name}', role.role_name));
        this.cd.markForCheck();
      },
      error: () => {
        // the error dialog comes from DataHandler; a cancelled password keeps the edits
        this.isSavingPermissions = false;
        this.cd.markForCheck();
      }
    });
  }

  // ── Editing the name / description of the selected role ────────────────────────────────

  startEditingDetails(): void {
    if (!this.selectedRole || this.selectedRole.is_protected) return;
    this.resetDrafts(this.selectedRole);
    this.isEditingDetails = true;
  }

  cancelEditingDetails(): void {
    if (!this.selectedRole) return;
    this.resetDrafts(this.selectedRole);
    this.isEditingDetails = false;
  }

  /**
   * @description Saves the name / description / 2FA of the role. The role is read first - a
   *   change made meanwhile elsewhere is overwritten only after "overwrite". Invalidates the role
   *   list cache and the shared `RoleOptionsService` cache on success.
   * @returns Promise settled after the save.
   */
  async saveDetails(): Promise<void> {
    if (!this.selectedRole || this.selectedRole.is_protected || this.isSavingDetails) return;

    const name = this.draftName.trim();
    if (!name) {
      this.alertDialogService.open(this.t('validation_title'), this.t('role_name_required'), 'danger');
      return;
    }
    if (!this.isDetailsDirty) {
      this.isEditingDetails = false;
      return;
    }

    const role = this.selectedRole;
    this.isSavingDetails = true;
    this.cd.markForCheck();

    const stored = await this.storedRole(role.id!);
    if (stored === 'gone') {
      this.isSavingDetails = false;
      this.roleGone(role);
      return;
    }
    if (stored && typeof stored.role_name === 'string' && (stored.role_name !== role.role_name || (stored.description ?? '') !== (role.description ?? '')
        || !!stored.forces_2fa !== !!role.forces_2fa)) {
      const overwrite = await this.confirmDialog.open(this.t('conflict_title'), this.t('conflict_details')
        .replace('{name}', stored.role_name), { confirm: this.t('btn_overwrite'), cancel: this.t('btn_cancel') });
      if (!overwrite) {
        this.isSavingDetails = false;
        this.cd.markForCheck();
        return;
      }
    }

    const payload: CoreRole = {
      role_name: name,
      description: this.draftDescription.trim() || null,
      is_protected: role.is_protected,
      forces_2fa: this.draftForcesTwoFa,
      users_count: role.users_count,
      permissions: role.permissions,
    };

    this.updateData(role.id, payload).subscribe({
      next: () => {
        this.isSavingDetails = false;
        this.applyUpdatedRole({ id: role.id, ...payload });
        this.isEditingDetails = false;
        this.resourceCache.invalidate(this.ROLES_CACHE_KEY);
        this.roleOptionsService.invalidate();
        this.showStatus(this.t('save_details_success'));
        this.cd.markForCheck();
      },
      error: () => {
        // the error dialog comes from DataHandler
        this.isSavingDetails = false;
        this.cd.markForCheck();
      }
    });
  }

  private applyUpdatedRole(updated: CoreRole): void {
    const index = this.roles.findIndex(r => r.id === updated.id);
    if (index !== -1) {
      this.roles[index] = updated;
    }
    if (this.selectedRole?.id === updated.id) {
      this.selectedRole = updated;
    }
  }

  /**
   * @description Shows the short "saved / created / deleted" mark (instead of a dialog to click away).
   * @param text Text of the mark.
   */
  private showStatus(text: string): void {
    this.statusMessage = text;
    if (this.statusTimer) clearTimeout(this.statusTimer);
    this.statusTimer = setTimeout(() => {
      this.statusMessage = null;
      this.statusTimer = null;
      this.cd.markForCheck();
    }, STATUS_MARK_MS);
  }

  // ── Creating a new role ───────────────────────────────────────────────

  openNewRoleForm(): void {
    this.newRoleName = '';
    this.newRoleDescription = '';
    this.newRoleForcesTwoFa = false;
    this.newRoleError = '';
    this.showNewRoleForm = true;
  }

  closeNewRoleForm(): void {
    this.showNewRoleForm = false;
  }

  /**
   * @description Creates a new role (the API asks for the password). Invalidates the role list
   *   cache and the shared `RoleOptionsService` cache on success and selects the new role.
   */
  createRole(): void {
    const name = this.newRoleName.trim();
    if (!name) {
      this.newRoleError = this.t('new_role_name_required');
      return;
    }

    this.isCreatingRole = true;
    this.newRoleError = '';

    const payload: CoreRole = {
      role_name: name,
      description: this.newRoleDescription.trim() || null,
      is_protected: false,
      forces_2fa: this.newRoleForcesTwoFa,
      users_count: 0,
      permissions: [],
    };
    this.postData(payload).subscribe({
      next: (created: any) => {
        this.isCreatingRole = false;
        this.showNewRoleForm = false;
        this.roleOptionsService.invalidate();
        this.showStatus(this.t('role_created_success').replace('{name}', name));
        this.load(true, { id: created?.id, name });
        this.cd.markForCheck();
      },
      error: (err) => {
        this.isCreatingRole = false;
        // a cancelled password is no error of the form
        if (err?.error?.error_code !== 'PASSWORD_CONFIRMATION_REQUIRED') {
          this.newRoleError = err?.error?.errors?.role_name?.[0]
            || err?.error?.message
            || this.t('role_create_error');
        }
        this.cd.markForCheck();
      }
    });
  }

  // ── Role deletion ──────────────────────────────────────────────────────

  canDeleteRole(role: CoreRole): boolean {
    return !role.is_protected && role.users_count === 0;
  }

  deleteBlockedReason(role: CoreRole): string {
    if (role.is_protected) return this.t('delete_blocked_system');
    if (role.users_count > 0) return this.t('delete_blocked_users').replace('{count}', String(role.users_count));
    return '';
  }

  /**
   * @description Asks with the standard admin confirm dialog and deletes the role (the API asks
   *   for the password). After success the role-list cache and the shared `RoleOptionsService`
   *   cache are invalidated.
   * @param role Role to delete (a role that cannot be deleted is ignored).
   * @returns Promise settled after the dialog (the delete request runs on).
   */
  async openDeleteConfirm(role: CoreRole): Promise<void> {
    if (!this.canDeleteRole(role) || this.isDeletingRole) return;

    const message = `${this.t('delete_modal_confirm_text').replace('{name}', role.role_name)} ${this.t('delete_modal_warning')}`;
    const confirmed = await this.confirmDialog.open(this.t('delete_modal_title'), message, {
      confirm: this.t('btn_confirm_delete'),
      cancel: this.t('btn_cancel'),
    });
    if (!confirmed) return;

    this.isDeletingRole = true;
    this.cd.markForCheck();
    this.deleteData(role.id).subscribe({
      next: () => {
        this.isDeletingRole = false;
        this.roles = this.roles.filter(r => !!r && r.id !== role.id);
        this.resourceCache.invalidate(this.ROLES_CACHE_KEY);
        this.roleOptionsService.invalidate();
        if (this.selectedRole?.id === role.id) {
          this.showRole(this.roles[0] ?? null);
        }
        this.showStatus(this.t('role_deleted_success').replace('{name}', role.role_name));
        this.cd.markForCheck();
      },
      error: () => {
        this.isDeletingRole = false;
        this.cd.markForCheck();
      }
    });
  }

  // ── Export do CSV/XLSX/JSON/TXT ───────────────────────────────────────

  /**
   * @description Columns offered in the export popup - EditRolesComponent is NOT a
   * `TableBuilderComponent`, so it builds the file itself (see `buildExportRows()` /
   * `downloadExportFile()` below), but reuses the same `ExportPopupBuilderComponent` (format
   * picker) as the rest of the admin. `permissions` is the only field that is not a plain string
   * on `CoreRole` - see `getExportValue()`.
   */
  private getRoleExportColumns(): ExportColumnOption[] {
    return [
      { key: 'role_name', label: this.t('export_col_role_name') },
      { key: 'description', label: this.t('export_col_description') },
      { key: 'is_protected', label: this.t('export_col_is_protected') },
      { key: 'forces_2fa', label: this.t('export_col_forces_2fa') },
      { key: 'users_count', label: this.t('export_col_users_count') },
      { key: 'permissions', label: this.t('export_col_permissions') },
    ];
  }

  /** @description `this.roles` is ALWAYS complete (see `loadAllData()` / `loadRoles()` above - no pagination) - the export always covers all roles, not only the shown page. */
  openExportPopup(): void {
    if (this.roles.length === 0) {
      this.alertDialogService.open(this.t('btn_export'), this.t('export_empty_error'), 'danger');
      return;
    }
    this.showExportPopup = true;
    this.cd.markForCheck();
  }

  closeExportPopup(): void {
    if (this.isExporting) return;
    this.showExportPopup = false;
    this.cd.markForCheck();
  }

  /**
   * @description `columnKeys` is `null` when the caller (`ExportPopupBuilderComponent`) got no
   * `[columns]` - cannot happen here (the export columns are never empty), handled defensively
   * like in `TableBuilderComponent`.
   */
  handleExportFormatSelected(selection: ExportSelection): void {
    const columns = this.getRoleExportColumns();
    const keys = selection.columnKeys ?? columns.map(c => c.key);
    this.isExporting = true;
    this.cd.markForCheck();

    try {
      const rows = this.buildExportRows(keys);
      const labels = keys.map(k => columns.find(c => c.key === k)?.label ?? k);
      // the day of the browser - toISOString() gave the UTC day, yesterday after midnight (audit 2026-12-03 V6)
      const filename = `${this.t('export_filename_prefix')}-${formatDate(new Date(), 'yyyy-MM-dd', 'en-US')}`;

      switch (selection.format) {
        case 'csv': this.downloadCsv(rows, labels, filename); break;
        case 'txt': this.downloadTxt(rows, labels, filename); break;
        case 'json': this.downloadJson(keys, labels, rows, filename); break;
        case 'xlsx': this.downloadXlsx(rows, labels, filename); break;
      }

      this.logExport(selection.format);
      this.showExportPopup = false;
    } catch {
      this.alertDialogService.open(this.t('error_title'), this.t('export_generic_error'), 'danger');
    } finally {
      this.isExporting = false;
      this.cd.markForCheck();
    }
  }

  /**
   * @description Lets the server audit the export (finding #49 - exporting the roles left no
   *   trace): the role list is requested with `export=<format>`, the server logs what it served
   *   (api LogDataExport) - the browser writes no log. A failed request only goes to the console.
   * @param format Export format.
   */
  private logExport(format: string): void {
    this.dataHandler.getCollection<CoreRole>(this.apiEndpoint, { no_pagination: 'true', export: format })
      .subscribe({ error: (err) => console.error('Failed to log export:', err) });
  }

  /** @description Returns an array of rows (arrays of strings in the order of `keys`) - one item = one role. */
  private buildExportRows(keys: string[]): string[][] {
    return this.roles.map(role => keys.map(key => this.getExportValue(role, key)));
  }

  /**
   * @description Formats one value for the export - `permissions` (array of keys) are joined with
   * a semicolon (typically dozens, they make no sense as separate columns), booleans become
   * Yes / No in the current admin language (more readable in Excel than 1/0/true/false).
   */
  private getExportValue(role: CoreRole, key: string): string {
    if (key === 'permissions') return (role.permissions ?? []).join('; ');
    if (key === 'is_protected' || key === 'forces_2fa') {
      return (role as any)[key] ? this.t('export_bool_yes') : this.t('export_bool_no');
    }
    const value = (role as any)[key];
    return value === null || value === undefined ? '' : String(value);
  }

  private escapeCsvValue(value: string): string {
    // Formula starts neutralised first (spreadsheetSafe - CSV injection), then quoted when needed.
    const safe = spreadsheetSafe(value);
    if (/[",\n;]/.test(safe)) return `"${safe.replace(/"/g, '""')}"`;
    return safe;
  }

  private downloadCsv(rows: string[][], labels: string[], filename: string): void {
    const lines = [labels, ...rows].map(line => line.map(v => this.escapeCsvValue(v)).join(','));
    this.triggerDownload(new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' }), `${filename}.csv`);
  }

  private downloadTxt(rows: string[][], labels: string[], filename: string): void {
    const lines = [labels, ...rows].map(line => line.join('\t'));
    this.triggerDownload(new Blob([lines.join('\n')], { type: 'text/plain;charset=utf-8;' }), `${filename}.txt`);
  }

  private downloadJson(keys: string[], labels: string[], rows: string[][], filename: string): void {
    const objects = rows.map(row => {
      const obj: Record<string, string> = {};
      keys.forEach((key, i) => { obj[key] = row[i]; });
      return obj;
    });
    this.triggerDownload(new Blob([JSON.stringify(objects, null, 2)], { type: 'application/json;charset=utf-8;' }), `${filename}.json`);
  }

  private downloadXlsx(rows: string[][], labels: string[], filename: string): void {
    const worksheet = XLSX.utils.aoa_to_sheet([labels, ...rows]);
    const workbook = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(workbook, worksheet, this.t('export_sheet_name'));
    XLSX.writeFile(workbook, `${filename}.xlsx`);
  }

  private triggerDownload(blob: Blob, filename: string): void {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    URL.revokeObjectURL(url);
  }
}
