/**
 * @file edit-roles.component.spec.ts
 * @path src/app/admin/core-pages/edit-roles/edit-roles.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of EditRolesComponent – role and permission management: grouping of
 *   permission keys (module → resource → CRUD order) with translated page names, role list
 *   search, permission checklist with group toggles acting on the whole group (also with a
 *   search), the view dependency of the page actions, real unsaved changes (leave guard,
 *   beforeunload, role switch), protected (system) roles read-only, saving permissions / details
 *   with the conflict check, the status mark instead of success dialogs, "Refresh all" merging
 *   without losing edits, sensitive marks, creating and deleting roles, Czech plural forms and
 *   export values.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (DataHandler spy, alert / confirm spies, i18n stub, refresh bus),
 *   ResourceCacheService (real), RoleOptionsService (stub)
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, tick } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { EditRolesComponent, STATUS_MARK_MS, permissionDiff } from './edit-roles.component';
import { RoleOptionsService } from '../../../core/services/role-options.service';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('EditRolesComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<EditRolesComponent>;
  let component: EditRolesComponent;
  let roleOptions: { invalidate: jasmine.Spy };

  const permissions = [
    { id: 1, permission_key: 'web-news-delete', description: 'Delete news', module: 'web', sensitive: true },
    { id: 2, permission_key: 'web-news-view', description: 'View news', module: 'web', sensitive: false },
    { id: 3, permission_key: 'web-news-create', description: null, module: 'web', sensitive: false },
    { id: 4, permission_key: 'web-about-view', description: null, module: 'web', sensitive: false },
    { id: 5, permission_key: 'view-web', description: 'Web section', module: 'web', sensitive: false },
    { id: 6, permission_key: 'core-administrators-view', description: null, module: 'core', sensitive: true }
  ];
  const makeRoles = () => [
    { id: 1, role_name: 'sysadmin', description: 'System', is_protected: true, forces_2fa: true, users_count: 1, permissions: [] as string[] },
    { id: 2, role_name: 'editor', description: 'Content editor', is_protected: false, forces_2fa: false, users_count: 0, permissions: ['web-news-view'] },
    { id: 3, role_name: 'manager', description: null, is_protected: false, forces_2fa: false, users_count: 3, permissions: [] as string[] }
  ];

  beforeEach(async () => {
    ctx = createAdminTestContext();
    (ctx.dataHandler as any).get.and.returnValue(of(permissions));
    (ctx.dataHandler as any).getCollection.and.callFake(() => of(makeRoles()));
    // the conflict check reads the stored role - by default unchanged
    (ctx.dataHandler as any).getQuietly.and.callFake((url: string) => of(makeRoles().find(r => url === `core/roles/${r.id}`)));
    roleOptions = { invalidate: jasmine.createSpy('invalidate') };
    await TestBed.configureTestingModule({
      imports: [EditRolesComponent],
      providers: [...ctx.providers, { provide: RoleOptionsService, useValue: roleOptions }]
    }).compileComponents();
    fixture = TestBed.createComponent(EditRolesComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => fixture.destroy());

  const role = (id: number) => component.roles.find(r => r.id === id)!;
  /** Lets started promises (dialogs, selectRole) finish - whenStable would wait for the background refresh timer. */
  const settle = () => new Promise(resolve => setTimeout(resolve));
  const render = () => {
    fixture.componentRef.changeDetectorRef.markForCheck();
    fixture.detectChanges();
  };

  /**
   * @description Init (after the login check) loads permissions and the full role list, then selects the first role.
   * @input  ngOnInit()
   * @output get('core/permissions'); getCollection('core/roles?no_pagination=true'); 3 roles; selectedRole sysadmin; isLoading false
   */
  it('loads permissions and roles and selects the first role', () => {
    component.ngOnInit();
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('core/permissions');
    expect((ctx.dataHandler as any).getCollection).toHaveBeenCalledWith('core/roles?no_pagination=true');
    expect(component.roles.length).toBe(3);
    expect(component.selectedRole?.role_name).toBe('sysadmin');
    expect(component.isLoading).toBeFalse();
  });

  /**
   * @description Permission keys are grouped by module and resource; actions go view → create →
   *   update → delete; "general" last; the page name is `resource_<module>_<resource>` of the
   *   section, derived from the key when there is no translation.
   * @input  6 permissions; translations with resource_web_news only.
   * @output modules ['web', 'core']; web resources ['About', 'Novinky', general]; News items view,
   *   create, delete; module names module_<module>.
   */
  it('groups permissions by module and resource with translated page names', () => {
    ctx.i18n.getMergedSection.and.callFake((section: string) =>
      section === 'edit-roles' ? { resource_web_news: 'Novinky' } : {});
    component.ngOnInit();
    const web = component.permissionGroups.find(g => g.module === 'web')!;
    expect(component.permissionGroups.map(g => g.module)).toEqual(['web', 'core']);
    expect(web.moduleLabel).toBe('edit-roles.module_web');
    expect(web.resources.map(r => r.resourceLabel)).toEqual(['About', 'Novinky', 'edit-roles.general_resource_label']);
    expect(web.resources[1].items.map(p => p.permission_key)).toEqual(['web-news-view', 'web-news-create', 'web-news-delete']);
    expect(component.moduleLabel('project-portal')).toBe('edit-roles.module_project-portal');
    expect(component.resourceLabel('shop', 'payment-methods')).toBe('Payment Methods');
  });

  /**
   * @description A failed first load shows the message in the page with "Try again" (the error
   *   dialog itself comes from DataHandler); a retry loads past the caches.
   * @input  get('core/permissions') fails; render; get works again; click "Try again".
   * @output loadError load_permissions_error; .load-error-box; no own alert; roles not requested;
   *   after the retry roles loaded, no error; a failed role list → load_roles_error; a failed
   *   refresh of a loaded page keeps it (no loadError).
   */
  it('reports a failed first load in the page and retries', () => {
    (ctx.dataHandler as any).get.and.returnValue(throwError(() => new Error('x')));
    fixture.detectChanges();
    expect(component.loadError).toBe('edit-roles.load_permissions_error');
    expect(component.isLoading).toBeFalse();
    expect(ctx.alert.open).not.toHaveBeenCalled();
    expect((ctx.dataHandler as any).getCollection).not.toHaveBeenCalled();
    const box = fixture.nativeElement.querySelector('.load-error-box') as HTMLElement;
    expect(box.textContent).toContain('edit-roles.load_permissions_error');

    (ctx.dataHandler as any).get.and.returnValue(of(permissions));
    (box.querySelector('button') as HTMLButtonElement).click();
    render();
    expect(component.loadError).toBeNull();
    expect(component.roles.length).toBe(3);
    expect(fixture.nativeElement.querySelector('.load-error-box')).toBeNull();

    (ctx.dataHandler as any).getCollection.and.returnValue(throwError(() => new Error('x')));
    ctx.refreshAll$.next();
    expect(component.loadError).toBeNull();
    expect(component.roles.length).toBe(3);
    (component as any).loaded = false;
    component.retryLoad();
    expect(component.loadError).toBe('edit-roles.load_roles_error');
  });

  /**
   * @description The role list and the permission checklist can be searched.
   * @input  roleSearch 'CONTENT'; permissionSearch 'delete'
   * @output filteredRoles ['editor'] (match in description); visible permissions ['web-news-delete'] only
   */
  it('filters roles and permissions by search', () => {
    component.ngOnInit();
    component.roleSearch = 'CONTENT';
    expect(component.filteredRoles.map(r => r.role_name)).toEqual(['editor']);
    component.permissionSearch = 'delete';
    const keys = component.visiblePermissionGroups.flatMap(g => g.resources.flatMap(r => r.items.map(p => p.permission_key)));
    expect(keys).toEqual(['web-news-delete']);
  });

  /**
   * @description Permission descriptions are shown in the admin language (permission-descriptions
   *   section) and searched in it; a key without a translation shows its stored description,
   *   none when there is neither.
   * @input  translations { web-news-delete: 'Smazat novinky' }; render; permissionSearch 'smazat'.
   * @output 'Smazat novinky' rendered, stored 'View news' for web-news-view, '' for web-news-create;
   *   search finds web-news-delete.
   */
  it('shows and searches the translated permission descriptions', () => {
    ctx.i18n.getMergedSection.and.callFake((section: string) =>
      section === 'permission-descriptions' ? { 'web-news-delete': 'Smazat novinky' } : {});
    component.ngOnInit();
    component.selectedRole = role(2);
    fixture.detectChanges();
    const texts = Array.from(fixture.nativeElement.querySelectorAll('.perm-desc')).map((e: any) => e.textContent.trim());
    expect(texts).toContain('Smazat novinky');
    expect(texts).toContain('View news');
    expect(component.permissionDescription(permissions[2])).toBe('');
    component.permissionSearch = 'smazat';
    const keys = component.visiblePermissionGroups.flatMap(g => g.resources.flatMap(r => r.items.map(p => p.permission_key)));
    expect(keys).toEqual(['web-news-delete']);
  });

  /**
   * @description System (protected) roles are read-only: no toggling, saving or detail editing.
   * @input  selected sysadmin (is_protected); togglePermission, toggleModuleGroup, startEditingDetails, savePermissions
   * @output currentPermissions stays empty; not dirty; not editing; put not called
   */
  it('keeps protected roles read-only', async () => {
    component.ngOnInit();
    await component.togglePermission('web-news-view');
    component.toggleModuleGroup(component.permissionGroups[0]);
    component.startEditingDetails();
    await component.savePermissions();
    expect(component.currentPermissions.size).toBe(0);
    expect(component.isPermissionsDirty).toBeFalse();
    expect(component.isEditingDetails).toBeFalse();
    expect((ctx.dataHandler as any).put).not.toHaveBeenCalled();
  });

  /**
   * @description Unsaved changes are a real difference: ticking and unticking the same box is
   *   no change; group toggles and discard follow.
   * @input  editor (has web-news-view); tick + untick web-about-view; toggleResourceGroup(News)
   *   twice; toggleModuleGroup(web); discard.
   * @output not dirty after tick + untick; News partial → full → empty; module full; dirty;
   *   discard → ['web-news-view'], not dirty.
   */
  it('counts only real changes as unsaved', async () => {
    component.ngOnInit();
    await component.selectRole(role(2));
    await component.togglePermission('web-about-view');
    expect(component.isPermissionsDirty).toBeTrue();
    await component.togglePermission('web-about-view');
    expect(component.isPermissionsDirty).toBeFalse();

    const web = component.permissionGroups.find(g => g.module === 'web')!;
    const news = web.resources.find(r => r.resourceKey === 'web:news')!;
    expect(component.isResourcePartiallyChecked(news)).toBeTrue();
    component.toggleResourceGroup(news);
    expect(component.isResourceFullyChecked(news)).toBeTrue();
    component.toggleResourceGroup(news);
    expect(news.items.some(p => component.isChecked(p.permission_key))).toBeFalse();
    component.toggleModuleGroup(web);
    expect(component.isModuleFullyChecked(web)).toBeTrue();
    expect(component.isModulePartiallyChecked(web)).toBeFalse();
    expect(component.isPermissionsDirty).toBeTrue();
    component.discardPermissionChanges();
    expect(Array.from(component.currentPermissions)).toEqual(['web-news-view']);
    expect(component.isPermissionsDirty).toBeFalse();
    expect(permissionDiff(['a', 'b'], ['b', 'c'])).toEqual({ added: ['c'], removed: ['a'] });
  });

  /**
   * @description With a search the module / page boxes act on the WHOLE group (also hidden
   *   permissions) and show its whole state; a hint says so.
   * @input  editor; permissionSearch 'delete'; toggle the visible (filtered) News and web groups; render.
   * @output News all three ticked (also the hidden view / create); then module web fully ticked;
   *   unticking the module clears all of it; hint search_groups_hint rendered.
   */
  it('toggles whole groups also while searching', async () => {
    fixture.detectChanges();
    await component.selectRole(role(2));
    component.permissionSearch = 'delete';
    const web = component.visiblePermissionGroups.find(g => g.module === 'web')!;
    const news = web.resources[0];
    expect(news.items.length).toBe(1);
    expect(component.isResourcePartiallyChecked(news)).toBeTrue();
    component.toggleResourceGroup(news);
    expect(['web-news-view', 'web-news-create', 'web-news-delete'].every(k => component.isChecked(k))).toBeTrue();
    expect(component.isModulePartiallyChecked(web)).toBeTrue();
    component.toggleModuleGroup(web);
    expect(component.isChecked('web-about-view')).toBeTrue();
    expect(component.isChecked('view-web')).toBeTrue();
    component.toggleModuleGroup(web);
    expect(['web-news-view', 'web-about-view', 'view-web'].some(k => component.isChecked(k))).toBeFalse();
    render();
    expect(fixture.nativeElement.querySelector('.permission-search-hint')?.textContent.trim()).toBe('edit-roles.search_groups_hint');
  });

  /**
   * @description View dependency: ticking an action ticks the view of its page; unticking the
   *   view with ticked actions asks - "keep" leaves everything (the box is put back), "remove
   *   all" unticks the actions too; a view without actions goes at once; the view row shows the
   *   "required" mark.
   * @input  manager (no permissions): tick web-news-delete; render; untick web-news-view → keep;
   *   → remove all; tick + untick web-about-view.
   * @output web-news-view ticked with .perm-required; dialog confirm_remove_view_title with the
   *   action keys; after keep both ticked and the box checked again; after remove all none;
   *   web-about-view without a question.
   */
  it('keeps the view of a page with its actions', async () => {
    fixture.detectChanges();
    await component.selectRole(role(3));
    await component.togglePermission('web-news-delete');
    expect(component.isChecked('web-news-view')).toBeTrue();
    expect(component.viewKeyOf('web-news-delete')).toBe('web-news-view');
    expect(component.viewKeyOf('view-web')).toBeNull();
    render();
    const rows = Array.from(fixture.nativeElement.querySelectorAll('.permission-row')) as HTMLElement[];
    const viewRow = rows.find(r => r.textContent!.includes('web-news-view'))!;
    expect(viewRow.querySelector('.perm-required')?.textContent?.trim()).toBe('edit-roles.view_required_badge');

    const box = viewRow.querySelector('input') as HTMLInputElement;
    box.checked = false;
    ctx.confirm.open.and.resolveTo(false);
    await component.togglePermission('web-news-view', { target: box } as any);
    expect(ctx.confirm.open).toHaveBeenCalledWith('edit-roles.confirm_remove_view_title', 'edit-roles.confirm_remove_view',
      { confirm: 'edit-roles.btn_remove_view_all', cancel: 'edit-roles.btn_keep_view' });
    expect(box.checked).toBeTrue();
    expect(component.isChecked('web-news-view') && component.isChecked('web-news-delete')).toBeTrue();

    ctx.confirm.open.and.resolveTo(true);
    await component.togglePermission('web-news-view');
    expect(component.isChecked('web-news-view') || component.isChecked('web-news-delete')).toBeFalse();

    ctx.confirm.open.calls.reset();
    await component.togglePermission('web-about-view');
    await component.togglePermission('web-about-view');
    expect(ctx.confirm.open).not.toHaveBeenCalled();
    expect(component.isChecked('web-about-view')).toBeFalse();
  });

  /**
   * @description Sensitive permissions carry a mark; adding them is noted in the save bar.
   * @input  manager; render; tick web-news-delete (sensitive) and web-about-view; render.
   * @output .perm-sensitive on web-news-delete and core-administrators-view only; addedSensitiveKeys
   *   ['web-news-delete']; .sensitive-note rendered.
   */
  it('marks sensitive permissions', async () => {
    fixture.detectChanges();
    await component.selectRole(role(3));
    render();
    const marked = (Array.from(fixture.nativeElement.querySelectorAll('.permission-row')) as HTMLElement[])
      .filter(r => r.querySelector('.perm-sensitive')).map(r => r.querySelector('.perm-key')!.textContent!.trim());
    expect(marked).toEqual(['web-news-delete', 'core-administrators-view']);
    expect(component.isSensitive('web-news-delete')).toBeTrue();
    expect(fixture.nativeElement.querySelector('.sensitive-note')).toBeNull();

    await component.togglePermission('web-news-delete');
    await component.togglePermission('web-about-view');
    expect(component.addedSensitiveKeys).toEqual(['web-news-delete']);
    render();
    expect(fixture.nativeElement.querySelector('.sensitive-note')?.textContent.trim()).toBe('edit-roles.sensitive_added_note');
  });

  /**
   * @description Switching roles with unsaved changes asks first in the app dialog (not the native
   *   window.confirm, finding #48); "cancel" keeps the current role; no question without a real change.
   * @input  editor with a toggled permission; dialog → false, then → true; selectRole(manager);
   *   tick + untick and switch.
   * @output dialog ('…confirm_unsaved_switch_title', '…confirm_unsaved_switch'); still editor after cancel;
   *   manager after confirm; dirty reset; no dialog for tick + untick; window.confirm never used
   */
  it('asks before switching with unsaved changes', async () => {
    component.ngOnInit();
    await component.selectRole(role(2));
    await component.togglePermission('web-about-view');
    const nativeConfirm = spyOn(window, 'confirm');
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.selectRole(role(3));
    expect(ctx.confirm.open).toHaveBeenCalledWith('edit-roles.confirm_unsaved_switch_title', 'edit-roles.confirm_unsaved_switch');
    expect(component.selectedRole?.id).toBe(2);
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    await component.selectRole(role(3));
    expect(nativeConfirm).not.toHaveBeenCalled();
    expect(component.selectedRole?.id).toBe(3);
    expect(component.isPermissionsDirty).toBeFalse();

    ctx.confirm.open.calls.reset();
    await component.togglePermission('web-about-view');
    await component.togglePermission('web-about-view');
    await component.selectRole(role(2));
    expect(ctx.confirm.open).not.toHaveBeenCalled();
    expect(component.selectedRole?.id).toBe(2);
  });

  /**
   * @description Leaving the page (unsavedTextsGuard) and closing the tab: free without changes;
   *   with unsaved permissions, details or a typed new role the dialog asks / the browser asks.
   * @input  confirmLeave() clean; with a toggled permission; with a changed name; with a new role
   *   name; beforeunload events.
   * @output true; dialog leave_confirm_title / leave_confirm_message {confirm leave_confirm_button,
   *   cancel leave_stay_button} → its answer; beforeunload prevented only with changes.
   */
  it('asks before leaving the page with unsaved changes', async () => {
    component.ngOnInit();
    await component.selectRole(role(2));
    const unload = () => { const e = new Event('beforeunload', { cancelable: true }) as BeforeUnloadEvent; component.onBeforeUnload(e); return e.defaultPrevented; };
    expect(component.confirmLeave()).toBeTrue();
    expect(unload()).toBeFalse();

    await component.togglePermission('web-about-view');
    ctx.confirm.open.and.resolveTo(false);
    expect(await component.confirmLeave()).toBeFalse();
    expect(ctx.confirm.open).toHaveBeenCalledWith('edit-roles.leave_confirm_title', 'edit-roles.leave_confirm_message',
      { confirm: 'edit-roles.leave_confirm_button', cancel: 'edit-roles.leave_stay_button' });
    expect(unload()).toBeTrue();
    component.discardPermissionChanges();

    component.startEditingDetails();
    expect(component.confirmLeave()).toBeTrue();
    component.draftName = 'writer';
    expect(component.hasUnsavedChanges).toBeTrue();
    component.cancelEditingDetails();

    component.openNewRoleForm();
    expect(component.hasUnsavedChanges).toBeFalse();
    component.newRoleName = 'auditor';
    expect(component.isNewRoleDirty).toBeTrue();
    expect(unload()).toBeTrue();
  });

  /**
   * @description Saving permissions reads the role first, sends the checked keys, updates the
   *   role locally and shows the short status mark (no success dialog), which disappears.
   * @input  editor; toggle web-about-view; savePermissions(); put returns undefined; time passes.
   * @output getQuietly('core/roles/2'); put('core/roles/2/permissions', { permission_keys: [view
   *   news, view about] }); role permissions updated; not dirty; statusMessage
   *   save_permissions_success, rendered .status-mark; no alert; mark gone after STATUS_MARK_MS.
   */
  it('saves the permissions of a role with a status mark', fakeAsync(() => {
    fixture.detectChanges();
    component.selectRole(role(2));
    tick();
    component.togglePermission('web-about-view');
    (ctx.dataHandler as any).put.and.returnValue(of(undefined));
    component.savePermissions();
    tick();
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith('core/roles/2');
    expect((ctx.dataHandler as any).put).toHaveBeenCalledWith('core/roles/2/permissions', { permission_keys: ['web-news-view', 'web-about-view'] });
    expect(role(2).permissions).toEqual(['web-news-view', 'web-about-view']);
    expect(component.isPermissionsDirty).toBeFalse();
    expect(component.statusMessage).toBe('edit-roles.save_permissions_success');
    expect(ctx.alert.open).not.toHaveBeenCalled();
    render();
    expect(fixture.nativeElement.querySelector('.status-mark')?.textContent.trim()).toBe('edit-roles.save_permissions_success');
    tick(STATUS_MARK_MS);
    expect(component.statusMessage).toBeNull();
    discardPeriodicTasks();   // the background refresh timer of initWithAuthCheck
  }));

  /**
   * @description Permissions changed meanwhile elsewhere: the save lists them and overwrites only
   *   after "overwrite"; a deleted role is reported and the list reloaded.
   * @input  editor; the stored role has web-about-view added and web-news-view removed; dialog
   *   cancel, then overwrite; then the role is gone (404).
   * @output dialog conflict_title / conflict_permissions {confirm btn_overwrite}; no put after
   *   cancel (edits kept); put after overwrite; 404 → alert role_gone_error, roles reloaded.
   */
  it('checks for changes made meanwhile before saving permissions', async () => {
    component.ngOnInit();
    await component.selectRole(role(2));
    await component.togglePermission('web-news-create');
    (ctx.dataHandler as any).getQuietly.and.returnValue(of({ ...makeRoles()[1], permissions: ['web-about-view'] }));
    (ctx.dataHandler as any).put.and.returnValue(of(undefined));
    ctx.confirm.open.and.resolveTo(false);
    await component.savePermissions();
    expect(ctx.confirm.open).toHaveBeenCalledWith('edit-roles.conflict_title', 'edit-roles.conflict_permissions',
      { confirm: 'edit-roles.btn_overwrite', cancel: 'edit-roles.btn_cancel' });
    expect((ctx.dataHandler as any).put).not.toHaveBeenCalled();
    expect(component.isPermissionsDirty).toBeTrue();
    expect(component.isSavingPermissions).toBeFalse();

    ctx.confirm.open.and.resolveTo(true);
    await component.savePermissions();
    expect((ctx.dataHandler as any).put).toHaveBeenCalledWith('core/roles/2/permissions',
      { permission_keys: ['web-news-view', 'web-news-create'] });

    await component.togglePermission('web-about-view');
    (ctx.dataHandler as any).getQuietly.and.returnValue(throwError(() => ({ status: 404 })));
    const loads = (ctx.dataHandler as any).getCollection.calls.count();
    await component.savePermissions();
    expect(ctx.alert.open).toHaveBeenCalledWith('edit-roles.error_title', 'edit-roles.role_gone_error', 'danger');
    expect((ctx.dataHandler as any).getCollection.calls.count()).toBe(loads + 1);
    expect((ctx.dataHandler as any).put).toHaveBeenCalledTimes(1);
  });

  /**
   * @description A failed permission save (also a cancelled password) keeps the edits; the error
   *   dialog is DataHandler's (no second one); a role that cannot be read is saved anyway.
   * @input  put fails with { error: { error_code: 'PASSWORD_CONFIRMATION_REQUIRED' } }; getQuietly fails with 500.
   * @output no own alert; still dirty; isSavingPermissions false; put called twice.
   */
  it('keeps the edits when saving permissions fails', async () => {
    component.ngOnInit();
    await component.selectRole(role(2));
    await component.togglePermission('web-about-view');
    (ctx.dataHandler as any).put.and.returnValue(throwError(() => ({ status: 403, error: { error_code: 'PASSWORD_CONFIRMATION_REQUIRED' } })));
    await component.savePermissions();
    expect(ctx.alert.open).not.toHaveBeenCalled();
    expect(component.isPermissionsDirty).toBeTrue();
    expect(component.isSavingPermissions).toBeFalse();
    (ctx.dataHandler as any).getQuietly.and.returnValue(throwError(() => ({ status: 500 })));
    await component.savePermissions();
    expect((ctx.dataHandler as any).put).toHaveBeenCalledTimes(2);
  });

  /**
   * @description "Refresh all" merges fresh data: the stored state of the selected role is
   *   replaced, its unsaved checklist kept (compared with the newest state); without edits the
   *   checklist follows; a role deleted elsewhere is replaced by the first one with a mark.
   * @input  editor with web-about-view ticked; refresh (editor now also has web-news-create);
   *   discard + refresh; refresh with editor gone.
   * @output fresh requests past the cache; selectedRole has the new permissions; checklist keeps
   *   web-about-view (still dirty); after discard the checklist = the stored one; gone → sysadmin
   *   selected, statusMessage role_removed_elsewhere.
   */
  it('merges a refresh without losing unsaved edits', async () => {
    component.ngOnInit();
    await component.selectRole(role(2));
    await component.togglePermission('web-about-view');
    (ctx.dataHandler as any).getCollection.and.callFake(() => of(makeRoles().map(r => r.id === 2 ? { ...r, permissions: ['web-news-view', 'web-news-create'] } : r)));
    const calls = (ctx.dataHandler as any).get.calls.count();
    ctx.refreshAll$.next();
    expect((ctx.dataHandler as any).get.calls.count()).toBe(calls + 1);
    expect(component.selectedRole?.permissions).toEqual(['web-news-view', 'web-news-create']);
    expect(component.isChecked('web-about-view')).toBeTrue();
    expect(component.isChecked('web-news-create')).toBeFalse();
    expect(component.isPermissionsDirty).toBeTrue();

    component.discardPermissionChanges();
    ctx.refreshAll$.next();
    expect(Array.from(component.currentPermissions)).toEqual(['web-news-view', 'web-news-create']);

    (ctx.dataHandler as any).getCollection.and.callFake(() => of(makeRoles().filter(r => r.id !== 2)));
    ctx.refreshAll$.next();
    expect(component.selectedRole?.id).toBe(1);
    expect(component.statusMessage).toBe('edit-roles.role_removed_elsewhere');
  });

  /**
   * @description Saving name / description / forced 2FA trims values, refreshes the shared role
   *   options and shows the status mark; an unchanged form just closes.
   * @input  editor; startEditingDetails() + saveDetails() unchanged; then draftName '  writer ',
   *   description '  ', forces 2FA true; saveDetails()
   * @output no put for the unchanged form; put('core/roles/2', { role_name: 'writer', description:
   *   null, forces_2fa: true, … }); role renamed; roleOptions.invalidate(); statusMessage save_details_success
   */
  it('saves role details', async () => {
    component.ngOnInit();
    await component.selectRole(role(2));
    component.startEditingDetails();
    await component.saveDetails();
    expect((ctx.dataHandler as any).put).not.toHaveBeenCalled();
    expect(component.isEditingDetails).toBeFalse();

    component.startEditingDetails();
    component.draftName = '  writer ';
    component.draftDescription = '  ';
    component.draftForcesTwoFa = true;
    await component.saveDetails();
    expect((ctx.dataHandler as any).put).toHaveBeenCalledWith('core/roles/2',
      jasmine.objectContaining({ role_name: 'writer', description: null, forces_2fa: true }));
    expect(role(2).role_name).toBe('writer');
    expect(component.isEditingDetails).toBeFalse();
    expect(roleOptions.invalidate).toHaveBeenCalled();
    expect(component.statusMessage).toBe('edit-roles.save_details_success');
    expect(ctx.alert.open).not.toHaveBeenCalled();
  });

  /**
   * @description Details changed meanwhile elsewhere are overwritten only after "overwrite"; a
   *   failed save keeps the form (DataHandler shows the error).
   * @input  editor renamed; stored role named 'author'; cancel; overwrite with put failing.
   * @output dialog conflict_title / conflict_details; no put after cancel; put after overwrite;
   *   still editing, no own alert.
   */
  it('checks for detail changes made meanwhile', async () => {
    component.ngOnInit();
    await component.selectRole(role(2));
    component.startEditingDetails();
    component.draftName = 'writer';
    (ctx.dataHandler as any).getQuietly.and.returnValue(of({ ...makeRoles()[1], role_name: 'author' }));
    ctx.confirm.open.and.resolveTo(false);
    await component.saveDetails();
    expect(ctx.confirm.open).toHaveBeenCalledWith('edit-roles.conflict_title', 'edit-roles.conflict_details',
      { confirm: 'edit-roles.btn_overwrite', cancel: 'edit-roles.btn_cancel' });
    expect((ctx.dataHandler as any).put).not.toHaveBeenCalled();
    expect(component.isSavingDetails).toBeFalse();

    ctx.confirm.open.and.resolveTo(true);
    (ctx.dataHandler as any).put.and.returnValue(throwError(() => ({ error: { message: 'Name taken' } })));
    await component.saveDetails();
    expect((ctx.dataHandler as any).put).toHaveBeenCalled();
    expect(component.isEditingDetails).toBeTrue();
    expect(component.isSavingDetails).toBeFalse();
    expect(ctx.alert.open).not.toHaveBeenCalled();
  });

  /**
   * @description An empty role name is rejected; cancelling restores the original values.
   * @input  draftName '   '; saveDetails(); cancelEditingDetails()
   * @output alert ('edit-roles.validation_title', 'edit-roles.role_name_required', 'danger'); no put; draftName 'editor'
   */
  it('requires a role name and can cancel editing', async () => {
    component.ngOnInit();
    await component.selectRole(role(2));
    component.startEditingDetails();
    component.draftName = '   ';
    await component.saveDetails();
    expect(ctx.alert.open).toHaveBeenCalledWith('edit-roles.validation_title', 'edit-roles.role_name_required', 'danger');
    expect((ctx.dataHandler as any).put).not.toHaveBeenCalled();
    component.cancelEditingDetails();
    expect(component.draftName).toBe('editor');
    expect(component.isEditingDetails).toBeFalse();
  });

  /**
   * @description A new role is created without permissions and then selected after a forced
   *   reload, with a status mark.
   * @input  openNewRoleForm(); name 'auditor', forces 2FA; createRole(); reloaded list contains 'auditor'
   * @output post('core/roles', { role_name: 'auditor', permissions: [], is_protected: false, forces_2fa: true, … });
   *   selectedRole 'auditor'; form closed; statusMessage role_created_success; no alert
   */
  it('creates a new role', () => {
    component.ngOnInit();
    component.openNewRoleForm();
    component.newRoleName = ' auditor ';
    component.newRoleForcesTwoFa = true;
    (ctx.dataHandler as any).post.and.returnValue(of({ id: 4 }));
    (ctx.dataHandler as any).getCollection.and.callFake(() => of([...makeRoles(),
      { id: 4, role_name: 'auditor', description: null, is_protected: false, forces_2fa: true, users_count: 0, permissions: [] }]));
    component.createRole();
    expect((ctx.dataHandler as any).post).toHaveBeenCalledWith('core/roles',
      jasmine.objectContaining({ role_name: 'auditor', permissions: [], is_protected: false, forces_2fa: true, users_count: 0 }));
    expect(component.showNewRoleForm).toBeFalse();
    expect(component.selectedRole?.role_name).toBe('auditor');
    expect(roleOptions.invalidate).toHaveBeenCalled();
    expect(component.statusMessage).toBe('edit-roles.role_created_success');
    expect(ctx.alert.open).not.toHaveBeenCalled();
  });

  /**
   * @description A role created while the shown role has unsaved permissions does not throw them
   *   away: the switch question comes first - "stay" keeps the edits (the new role is in the
   *   list), "switch" shows the new role.
   * @input  editor with web-about-view ticked; create 'auditor' (dialog cancelled); again with
   *   the dialog confirmed.
   * @output confirm_unsaved_switch asked; still editor with web-about-view, auditor in the list;
   *   after confirming auditor selected.
   */
  it('asks before showing a created role over unsaved edits', async () => {
    component.ngOnInit();
    await component.selectRole(role(2));
    await component.togglePermission('web-about-view');
    (ctx.dataHandler as any).post.and.returnValue(of({ id: 4 }));
    (ctx.dataHandler as any).getCollection.and.callFake(() => of([...makeRoles(),
      { id: 4, role_name: 'auditor', description: null, is_protected: false, forces_2fa: false, users_count: 0, permissions: [] }]));
    ctx.confirm.open.and.resolveTo(false);
    component.openNewRoleForm();
    component.newRoleName = 'auditor';
    component.createRole();
    await settle();
    expect(ctx.confirm.open).toHaveBeenCalledWith('edit-roles.confirm_unsaved_switch_title', 'edit-roles.confirm_unsaved_switch');
    expect(component.selectedRole?.role_name).toBe('editor');
    expect(component.isChecked('web-about-view')).toBeTrue();
    expect(component.roles.map(r => r.role_name)).toContain('auditor');

    ctx.confirm.open.and.resolveTo(true);
    component.openNewRoleForm();
    component.newRoleName = 'auditor2';
    (ctx.dataHandler as any).post.and.returnValue(of({ id: 4 }));
    component.createRole();
    await settle();
    expect(component.selectedRole?.role_name).toBe('auditor');
  });

  /**
   * @description The role list works from the keyboard: the items are in the tab order, Enter /
   *   Space choose a role (Space does not scroll), the selected item is aria-current.
   * @input  render; keydown Enter on the 2nd item; keydown Space on the 3rd item.
   * @output tabindex 0 and role button on the items; editor, then manager selected; Space
   *   default prevented; aria-current on the selected item only.
   */
  it('selects roles from the keyboard', async () => {
    fixture.detectChanges();
    const items = () => Array.from(fixture.nativeElement.querySelectorAll('.role-list-item')) as HTMLElement[];
    expect(items().every(li => li.getAttribute('tabindex') === '0' && li.getAttribute('role') === 'button')).toBeTrue();
    items()[1].dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
    await settle();
    expect(component.selectedRole?.id).toBe(2);
    const space = new KeyboardEvent('keydown', { key: ' ', cancelable: true });
    items()[2].dispatchEvent(space);
    await settle();
    expect(component.selectedRole?.id).toBe(3);
    expect(space.defaultPrevented).toBeTrue();
    render();
    expect(items().map(li => li.getAttribute('aria-current'))).toEqual([null, null, 'true']);
  });

  /**
   * @description Creating a role without a name or with a server validation error shows the
   *   error in the form; a cancelled password is no error of the form.
   * @input  name ''; then name 'x' with post error { errors: { role_name: ['Taken'] } }; then
   *   PASSWORD_CONFIRMATION_REQUIRED.
   * @output newRoleError 'edit-roles.new_role_name_required'; then 'Taken'; then '' (form open).
   */
  it('shows role creation errors in the form', () => {
    component.ngOnInit();
    component.openNewRoleForm();
    component.createRole();
    expect(component.newRoleError).toBe('edit-roles.new_role_name_required');
    component.newRoleName = 'x';
    (ctx.dataHandler as any).post.and.returnValue(throwError(() => ({ error: { message: 'The given data was invalid.', errors: { role_name: ['Taken'] } } })));
    component.createRole();
    expect(component.newRoleError).toBe('Taken');
    expect(component.isCreatingRole).toBeFalse();
    (ctx.dataHandler as any).post.and.returnValue(throwError(() => ({ status: 403, error: { error_code: 'PASSWORD_CONFIRMATION_REQUIRED', message: 'Confirm' } })));
    component.createRole();
    expect(component.newRoleError).toBe('');
    expect(component.showNewRoleForm).toBeTrue();
  });

  /**
   * @description Only non-system roles without users can be deleted; the reason is shown otherwise.
   * @input  sysadmin, manager (3 users), editor (0 users)
   * @output canDeleteRole false/false/true; reasons 'edit-roles.delete_blocked_system', 'edit-roles.delete_blocked_users', '';
   *   openDeleteConfirm(manager) ignored (no dialog, no request); the reason of manager is written
   *   under the header (not only a tooltip, 2026-10-27) and its delete button is disabled.
   */
  it('blocks deleting system roles and roles with users', async () => {
    component.ngOnInit();
    expect(component.canDeleteRole(role(1))).toBeFalse();
    expect(component.canDeleteRole(role(3))).toBeFalse();
    expect(component.canDeleteRole(role(2))).toBeTrue();
    expect(component.deleteBlockedReason(role(1))).toBe('edit-roles.delete_blocked_system');
    expect(component.deleteBlockedReason(role(3))).toBe('edit-roles.delete_blocked_users');
    expect(component.deleteBlockedReason(role(2))).toBe('');
    await component.openDeleteConfirm(role(3));
    expect(ctx.confirm.open).not.toHaveBeenCalled();
    expect((ctx.dataHandler as any).delete).not.toHaveBeenCalled();

    fixture.detectChanges();
    await component.selectRole(role(3));
    render();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('#role-delete-blocked')!.textContent!.trim()).toBe('edit-roles.delete_blocked_users');
    const deleteButton = el.querySelector('.detail-header-actions .btn-danger') as HTMLButtonElement;
    expect(deleteButton.disabled).toBeTrue();
    expect(deleteButton.getAttribute('aria-describedby')).toBe('role-delete-blocked');
  });

  /**
   * @description Deleting asks with the standard confirm dialog (2026-10-27 - no own modal);
   *   confirmed: the selected role is removed, the first remaining role selected and a status
   *   mark shown (no success dialog).
   * @input  select editor; openDeleteConfirm(editor) with the dialog confirmed.
   * @output confirm.open(delete_modal_title, confirm text + warning, {confirm: btn_confirm_delete,
   *   cancel: btn_cancel}); delete('core/roles/2'); roles without editor; selectedRole sysadmin;
   *   statusMessage role_deleted_success; no alert; no own modal in the page.
   */
  it('deletes a role after confirmation', async () => {
    component.ngOnInit();
    await component.selectRole(role(2));
    await component.openDeleteConfirm(role(2));
    expect(ctx.confirm.open).toHaveBeenCalledWith('edit-roles.delete_modal_title', 'edit-roles.delete_modal_confirm_text edit-roles.delete_modal_warning', {
      confirm: 'edit-roles.btn_confirm_delete',
      cancel: 'edit-roles.btn_cancel',
    });
    expect((ctx.dataHandler as any).delete).toHaveBeenCalledWith('core/roles/2');
    expect(component.roles.map(r => r.id)).toEqual([1, 3]);
    expect(component.selectedRole?.id).toBe(1);
    expect(component.isDeletingRole).toBeFalse();
    expect(component.statusMessage).toBe('edit-roles.role_deleted_success');
    expect(ctx.alert.open).not.toHaveBeenCalled();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.delete-modal-overlay')).toBeNull();
  });

  /**
   * @description Cancelled dialog = nothing deleted; a failed delete keeps the role (the error is
   *   shown by DataHandler) and allows another attempt.
   * @input  dialog cancelled; dialog confirmed + delete fails.
   * @output no delete request; roles unchanged and isDeletingRole false after the failure.
   */
  it('does nothing when cancelled and keeps the role when delete fails', async () => {
    component.ngOnInit();
    ctx.confirm.open.and.resolveTo(false);
    await component.openDeleteConfirm(role(2));
    expect((ctx.dataHandler as any).delete).not.toHaveBeenCalled();

    ctx.confirm.open.and.resolveTo(true);
    (ctx.dataHandler as any).delete.and.returnValue(throwError(() => ({ error: { message: 'In use' } })));
    await component.openDeleteConfirm(role(2));
    expect((ctx.dataHandler as any).delete).toHaveBeenCalledTimes(1);
    expect(component.roles.length).toBe(3);
    expect(component.isDeletingRole).toBeFalse();
  });

  /**
   * @description UI of the detail (2026-10-27): the edit mode has labelled fields (role name,
   *   description, require 2FA - each label tied to its control); the save bar has a heading and
   *   a hint, the hint becomes the "unsaved changes" note once a permission changes; a second
   *   delete while one runs is ignored.
   * @input  select editor; render; startEditingDetails; render; tick a permission; render;
   *   isDeletingRole true + openDeleteConfirm(editor).
   * @output savebar title permissions_heading + hint permissions_hint; labels new_role_name_label /
   *   new_role_desc_label / force_2fa_checkbox for #role-detail-name / -desc / -2fa; dirty note
   *   unsaved_permissions_note; no dialog while deleting.
   */
  it('labels the detail fields and explains the save bar', async () => {
    fixture.detectChanges();
    await component.selectRole(role(2));
    render();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.savebar-title')!.textContent!.trim()).toBe('edit-roles.permissions_heading');
    expect(el.querySelector('.unsaved-note')!.textContent!.trim()).toBe('edit-roles.permissions_hint');
    expect(el.querySelector('#role-delete-blocked')).toBeNull();

    component.startEditingDetails();
    render();
    const label = (id: string) => el.querySelector(`label[for="${id}"]`)?.textContent?.trim();
    expect(label('role-detail-name')).toBe('edit-roles.new_role_name_label');
    expect(label('role-detail-desc')).toBe('edit-roles.new_role_desc_label');
    expect(label('role-detail-2fa')).toBe('edit-roles.force_2fa_checkbox');
    expect(el.querySelector('#role-detail-name')!.tagName).toBe('INPUT');
    expect((el.querySelector('#role-detail-2fa') as HTMLInputElement).type).toBe('checkbox');

    await component.togglePermission('web-about-view');
    render();
    expect(el.querySelector('.unsaved-note')!.textContent!.trim()).toBe('edit-roles.unsaved_permissions_note');

    component.isDeletingRole = true;
    await component.openDeleteConfirm(role(2));
    expect(ctx.confirm.open).not.toHaveBeenCalled();
  });

  /**
   * @description User counts use the Czech plural forms (0 → zero, 1 → one, 2–4 → few, 5+ → many).
   * @input  usersCountLabel(0), (1), (3), (5)
   * @output '0 edit-roles.users_zero', '1 edit-roles.users_one', '3 edit-roles.users_few', '5 edit-roles.users_many'
   */
  it('uses Czech plural forms for user counts', () => {
    expect(component.usersCountLabel(0)).toBe('0 edit-roles.users_zero');
    expect(component.usersCountLabel(1)).toBe('1 edit-roles.users_one');
    expect(component.usersCountLabel(3)).toBe('3 edit-roles.users_few');
    expect(component.usersCountLabel(5)).toBe('5 edit-roles.users_many');
  });

  /**
   * @description Export values: permissions joined by '; ', booleans translated, null as ''; CSV escaping.
   * @input  getExportValue(editor, …); escapeCsvValue('a;b"c')
   * @output 'web-news-view'; 'edit-roles.export_bool_no'; ''; '"a;b""c"'
   */
  it('formats export values', () => {
    component.ngOnInit();
    const c = component as any;
    expect(c.getExportValue(role(2), 'permissions')).toBe('web-news-view');
    expect(c.getExportValue(role(2), 'is_protected')).toBe('edit-roles.export_bool_no');
    expect(c.getExportValue(role(1), 'forces_2fa')).toBe('edit-roles.export_bool_yes');
    expect(c.getExportValue(role(3), 'description')).toBe('');
    expect(c.escapeCsvValue('a;b"c')).toBe('"a;b""c"');
    expect(c.escapeCsvValue('plain')).toBe('plain');
  });

  /**
   * @description Export with no roles shows an error; a CSV export downloads a file, closes the popup and is
   *   audited by the server (finding #49 - roles requested with export=csv); a failing request only goes
   *   to the console; the browser writes no log.
   * @input  roles []; openExportPopup(); then roles loaded; handleExportFormatSelected({ format: 'csv', columnKeys: ['role_name'] });
   *         the request fails
   * @output alert 'edit-roles.export_empty_error'; triggerDownload called with 'edit-roles.export_filename_prefix-<day of the browser>.csv'; popup closed;
   *   getCollection('core/roles', { no_pagination 'true', export 'csv' }); no POST; console.error
   */
  it('exports the roles', () => {
    component.roles = [];
    component.openExportPopup();
    expect(ctx.alert.open).toHaveBeenCalledWith('edit-roles.btn_export', 'edit-roles.export_empty_error', 'danger');
    expect(component.showExportPopup).toBeFalse();
    component.ngOnInit();
    component.openExportPopup();
    expect(component.showExportPopup).toBeTrue();
    const download = spyOn(component as any, 'triggerDownload');
    component.handleExportFormatSelected({ format: 'csv', columnKeys: ['role_name'] } as any);
    // the day of the browser in the name (3rd round V6), not the UTC day of toISOString()
    const now = new Date();
    const today = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
    expect(download).toHaveBeenCalledWith(jasmine.any(Blob), `edit-roles.export_filename_prefix-${today}.csv`);
    expect(component.showExportPopup).toBeFalse();
    expect(component.isExporting).toBeFalse();
    expect((ctx.dataHandler as any).getCollection).toHaveBeenCalledWith('core/roles', { no_pagination: 'true', export: 'csv' });
    expect((ctx.dataHandler as any).post).not.toHaveBeenCalled();
    const err = spyOn(console, 'error');
    (ctx.dataHandler as any).getCollection.and.returnValue(throwError(() => new Error('x')));
    component.handleExportFormatSelected({ format: 'csv', columnKeys: ['role_name'] } as any);
    expect(err).toHaveBeenCalledWith('Failed to log export:', jasmine.any(Error));
  });

  /**
   * @description The page renders the role list.
   * @input  detectChanges()
   * @output text contains 'sysadmin' and 'editor'
   */
  it('renders the role list', () => {
    fixture.detectChanges();
    const text = fixture.nativeElement.textContent;
    expect(text).toContain('sysadmin');
    expect(text).toContain('editor');
  });
  /**
   * @description Export formats: TXT (tab separated), JSON (keys as property names), XLSX download,
   *   CSV escaping of separators / quotes; all columns when none chosen; an error during the
   *   export shows the generic error; the popup cannot be closed while exporting.
   * @input txt / json with columnKeys null; xlsx; csv with a description 'a,"b"'; failing row builder; closeExportPopup.
   * @output headers from the column labels; JSON objects keyed by column key; '.xlsx' download; '"a,""b"""'; alert export_generic_error.
   */
  it('exports roles in every format', async () => {
    component.ngOnInit();
    const files: { name: string; blob: Blob }[] = [];
    spyOn(component as any, 'triggerDownload').and.callFake((blob: Blob, name: string) => files.push({ name, blob }));
    const keys = component.exportColumnOptions.map(c => c.key);

    component.handleExportFormatSelected({ format: 'txt', columnKeys: null } as any);
    const txt = await files[0].blob.text();
    expect(txt.split('\n')[0].split('\t').length).toBe(keys.length);
    component.handleExportFormatSelected({ format: 'json', columnKeys: ['role_name', 'permissions', 'forces_2fa'] } as any);
    expect(JSON.parse(await files[1].blob.text())[1]).toEqual({ role_name: 'editor', permissions: 'web-news-view', forces_2fa: 'edit-roles.export_bool_no' });

    role(2).description = 'a,"b"';
    component.handleExportFormatSelected({ format: 'csv', columnKeys: ['description'] } as any);
    expect(await files[2].blob.text()).toContain('"a,""b"""');

    const names: string[] = [];
    spyOn(HTMLAnchorElement.prototype, 'click').and.callFake(function (this: HTMLAnchorElement) { names.push(this.download); });
    spyOn(HTMLAnchorElement.prototype, 'dispatchEvent').and.callFake(function (this: HTMLAnchorElement) { names.push(this.download); return true; });
    spyOn(URL, 'createObjectURL').and.returnValue('blob:x');
    component.handleExportFormatSelected({ format: 'xlsx', columnKeys: ['role_name'] } as any);
    await new Promise(resolve => setTimeout(resolve, 20));
    expect(names.some(n => n.endsWith('.xlsx'))).toBeTrue();

    spyOn(component as any, 'buildExportRows').and.throwError('boom');
    component.handleExportFormatSelected({ format: 'csv', columnKeys: null } as any);
    expect(ctx.alert.open).toHaveBeenCalledWith('edit-roles.error_title', 'edit-roles.export_generic_error', 'danger');
    component.showExportPopup = true;
    component.isExporting = true;
    component.closeExportPopup();
    expect(component.showExportPopup).toBeTrue();
    component.isExporting = false;
    component.closeExportPopup();
    expect(component.showExportPopup).toBeFalse();
  });

  /**
   * @description The real download helper creates a temporary link, clicks it and cleans up.
   * @input triggerDownload(blob, 'roles.csv') with click / object URL spied.
   * @output click on a link 'roles.csv'; link removed; URL revoked.
   */
  it('downloads through a temporary link', () => {
    const clicked: string[] = [];
    spyOn(HTMLAnchorElement.prototype, 'click').and.callFake(function (this: HTMLAnchorElement) { clicked.push(this.download); });
    spyOn(URL, 'createObjectURL').and.returnValue('blob:roles');
    const revoke = spyOn(URL, 'revokeObjectURL');
    (component as any).triggerDownload(new Blob(['x']), 'roles.csv');
    expect(clicked).toEqual(['roles.csv']);
    expect(revoke).toHaveBeenCalledWith('blob:roles');
    expect(document.querySelector('a[download="roles.csv"]')).toBeNull();
  });

  /**
   * @description "New role" and "Export" sit at the right end of the role detail header, after a
   *   divider when the role has its own buttons; without a selected role they are in the empty
   *   state; the open new role form hides them; the buttons open the form / the export.
   * @input  editor selected; protected sysadmin selected; no role; showNewRoleForm true; clicks.
   * @output page actions inside .detail-header-actions after the edit / delete buttons; also for
   *   sysadmin; inside .empty-state; none with the form open; openNewRoleForm / openExportPopup called.
   */
  it('shows the page actions in the role detail header', async () => {
    fixture.detectChanges();   // ngOnInit: loads the roles, selects the first one
    await component.selectRole(role(2));
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const actions = el.querySelector('.detail-header-actions .page-actions') as HTMLElement;
    expect(actions).not.toBeNull();
    expect(actions.previousElementSibling?.classList).toContain('btn-small');
    expect(el.querySelector('.roles-page-header button')).toBeNull();

    const openForm = spyOn(component, 'openNewRoleForm');
    const openExport = spyOn(component, 'openExportPopup');
    (actions.querySelector('.btn-primary') as HTMLButtonElement).click();
    (actions.querySelector('.btn-secondary') as HTMLButtonElement).click();
    expect(openForm).toHaveBeenCalled();
    expect(openExport).toHaveBeenCalled();

    component.selectedRole = role(1);
    fixture.detectChanges();
    expect(el.querySelector('.detail-header-actions .page-actions')).not.toBeNull();

    component.selectedRole = null;
    fixture.detectChanges();
    expect(el.querySelector('.empty-state .page-actions')).not.toBeNull();

    component.showNewRoleForm = true;
    fixture.detectChanges();
    expect(el.querySelector('.page-actions')).toBeNull();
  });
});
