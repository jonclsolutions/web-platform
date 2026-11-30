/**
 * @file administrators.component.spec.ts
 * @path src/app/admin/core-pages/administrators/administrators.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AdministratorsComponent – admin account management and its security
 *   rules: which roles / permissions a non-sysadmin may grant, 2FA forced by role or admin,
 *   sysadmin never blockable, own account role lock, e-mail domain policy for new accounts,
 *   the payload that is actually sent, password reset and activation e-mail.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (all admin doubles), RoleOptionsService and
 *   PermissionOptionsService (stubs), ScrollLockService (spy)
 */

import { ComponentFixture, TestBed, fakeAsync, flushMicrotasks, discardPeriodicTasks, flush } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { createResetPasswordFormFields } from './administrators.config';
import { AdministratorsComponent } from './administrators.component';
import { RoleOptionsService } from '../../../core/services/role-options.service';
import { PermissionOptionsService } from '../../../core/services/permission-options.service';
import { ScrollLockService } from '../../../core/services/scroll-lock.service';
import { PasswordConfirmationService } from '../../../core/services/password-confirmation.service';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('AdministratorsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<AdministratorsComponent>;
  let component: AdministratorsComponent;
  let scrollLock: jasmine.SpyObj<ScrollLockService>;
  let passwordConfirmation: jasmine.SpyObj<PasswordConfirmationService>;

  const roles = [{ id: 1, role_name: 'sysadmin' }, { id: 2, role_name: 'editor' }, { id: 3, role_name: 'manager' }];
  const rolesMeta = [
    { id: 1, role_name: 'sysadmin', forces_2fa: false, permissions: [] },
    { id: 2, role_name: 'editor', forces_2fa: true, permissions: ['web-news-view'] },
    { id: 3, role_name: 'manager', forces_2fa: false, permissions: ['shop-orders-view', 'core-administrators-view'] }
  ];
  const permissions = [
    { id: 10, permission_key: 'web-news-view', description: 'News' },
    { id: 11, permission_key: 'shop-orders-view' },
    { id: 12, permission_key: 'core-administrators-view' }
  ];
  const policy = { primary_email_domain: 'firma.cz', rules: [{ id: 1, type: 'domain', value: 'partner.cz' }, { id: 2, type: 'email', value: 'ext@gmail.com' }] };

  const field = (name: string) => component.visibleFormFields.find(f => f.column_name === name) as any;
  const fieldNames = () => component.visibleFormFields.map(f => f.column_name);

  /** Creates the page for a session role ('sysadmin' or 'admin') and optional granted permissions. */
  const setup = async (role: 'sysadmin' | 'admin', granted: string[] | 'all' = 'all') => {
    ctx = createAdminTestContext({ granted });
    ctx.auth.session.role = role;
    (ctx.dataHandler as any).get.and.callFake((url: string) => {
      if (url === 'core/roles?no_pagination=true') return of(rolesMeta);
      if (url === 'core/email-access-policy') return of(JSON.parse(JSON.stringify(policy)));
      return of({});
    });
    scrollLock = jasmine.createSpyObj<ScrollLockService>('ScrollLockService', ['lock', 'unlock']);
    passwordConfirmation = jasmine.createSpyObj<PasswordConfirmationService>('PasswordConfirmationService', ['confirm']);
    await TestBed.configureTestingModule({
      imports: [AdministratorsComponent],
      providers: [
        ...ctx.providers,
        { provide: RoleOptionsService, useValue: { getRoles: () => of(roles) } },
        { provide: PermissionOptionsService, useValue: { getPermissions: () => of(permissions) } },
        { provide: ScrollLockService, useValue: scrollLock },
        { provide: PasswordConfirmationService, useValue: passwordConfirmation }
      ]
    }).compileComponents();
    fixture = TestBed.createComponent(AdministratorsComponent);
    component = fixture.componentInstance;
  };

  afterEach(() => fixture?.destroy());

  describe('as sysadmin', () => {
    beforeEach(async () => { await setup('sysadmin'); });

    /**
     * @description Init loads roles and permissions into the form and the policy (sysadmin only).
     * @input  ngOnInit() as sysadmin
     * @output role_id options 3 roles; permission_ids options 3 - the name (description), the key
     *   as detail, the module as group; policy loaded
     */
    it('loads roles, permissions and the e-mail policy', fakeAsync(() => {
      // web-news-view has no translation (its stored description is used), the core has a module name
      ctx.i18n.getMergedSection.and.callFake((section: string) =>
        section === 'permission-descriptions' ? { 'shop-orders-view': 'Objednávky – zobrazit' }
          : section === 'edit-roles' ? { module_core: 'Core' } : {});
      component.ngOnInit();
      const roleField = component.formFields.find(f => f.column_name === 'role_id')!;
      const permField = component.formFields.find(f => f.column_name === 'permission_ids')!;
      expect(roleField.options!.map(o => o.label)).toEqual(['sysadmin', 'editor', 'manager']);
      expect(permField.options!.find(o => o.value === '10')).toEqual({ value: '10', label: 'News', group: 'Core', detail: 'web-news-view' });
      expect(permField.options!.find(o => o.value === '11')!.label).toBe('Objednávky – zobrazit');
      expect(permField.options!.find(o => o.value === '12')!.label).toBe('core-administrators-view');
      expect(component.primaryEmailDomain).toBe('firma.cz');
      expect(component.domainRules.length).toBe(1);
      expect(component.emailRules.length).toBe(1);
      discardPeriodicTasks();
    }));

    /**
     * @description New accounts must use the primary domain, an allowed domain or an allowed address (case-insensitive).
     * @input  handleCreateFormOpened(); e-mail pattern of user_email
     * @output matches 'jan@firma.cz', 'Jan@FIRMA.cz', 'x@partner.cz', 'ext@gmail.com'; not 'x@gmail.com', 'jan@firma.cz.evil.com'
     */
    it('restricts new account e-mails to the allowed domains', fakeAsync(() => {
      component.ngOnInit();
      component.handleCreateFormOpened();
      const re = new RegExp(`^${field('user_email').pattern}$`);
      ['jan@firma.cz', 'Jan@FIRMA.cz', 'x@partner.cz', 'ext@gmail.com'].forEach(e => expect(re.test(e)).withContext(e).toBeTrue());
      ['x@gmail.com', 'jan@firma.cz.evil.com'].forEach(e => expect(re.test(e)).withContext(e).toBeFalse());
      expect(field('user_email').errorMessage).toBe('administrators.field_email_domain_error');
      discardPeriodicTasks();
    }));

    /**
     * @description A role that forces 2FA locks the 2FA switch and switches it on.
     * @input  handleEditFormOpened({ id: 7, roles: [editor], enable_2fa: false })
     * @output enable_2fa field editable false with role hint; edited enable_2fa true; two_fa_forced_by_admin hidden
     */
    it('forces 2FA for roles that require it', fakeAsync(() => {
      component.ngOnInit();
      component.handleEditFormOpened({ id: 7, roles: [{ id: 2 }], enable_2fa: false });
      expect(field('enable_2fa').editable).toBeFalse();
      expect(field('enable_2fa').hint).toBe('administrators.field_enable_2fa_forced_by_role_hint');
      expect(component.selectedItemForEdit.enable_2fa).toBeTrue();
      expect(fieldNames()).not.toContain('two_fa_forced_by_admin');
      discardPeriodicTasks();
    }));

    /**
     * @description A sysadmin account can never be blocked.
     * @input  handleEditFormOpened({ id: 9, roles: [sysadmin], is_blocked: true })
     * @output is_blocked field editable false; edited is_blocked false
     */
    it('never lets a sysadmin account be blocked', fakeAsync(() => {
      component.ngOnInit();
      component.handleEditFormOpened({ id: 9, roles: [{ id: 1 }], is_blocked: true });
      expect(field('is_blocked').editable).toBeFalse();
      expect(component.selectedItemForEdit.is_blocked).toBeFalse();
      discardPeriodicTasks();
    }));

    /**
     * @description The edit form of a sysadmin account opens only after the own password was
     *   confirmed (step-up, scope user:{id}); cancelled = the form stays closed. Other accounts
     *   open without a prompt.
     * @input  handleEditFormOpened(sysadmin #9) with confirm → false; again with confirm → true;
     *         handleEditFormOpened(editor #7).
     * @output confirm('user:9') 2×; closed after the first, open with #9 after the second and the
     *         OnPush view marked for check (bugfix 2026-10-26: the form appeared only on the next
     *         click); #7 opens without another confirm.
     */
    it('asks for the password before editing a sysadmin', async () => {
      component.ngOnInit();
      const sysadmin = { id: 9, roles: [{ id: 1, role_name: 'sysadmin' }] };
      const markForCheck = spyOn((component as any).cd, 'markForCheck').and.callThrough();

      passwordConfirmation.confirm.and.resolveTo(false);
      await component.handleEditFormOpened(sysadmin);
      expect(passwordConfirmation.confirm).toHaveBeenCalledWith('user:9');
      expect(component.showCreateForm).toBeFalse();

      expect(markForCheck).not.toHaveBeenCalled();

      passwordConfirmation.confirm.and.resolveTo(true);
      await component.handleEditFormOpened(sysadmin);
      expect(component.showCreateForm).toBeTrue();
      expect(markForCheck).toHaveBeenCalled();
      expect(component.selectedItemForEdit.id).toBe(9);

      component.handleEditFormOpened({ id: 7, roles: [{ id: 2, role_name: 'editor' }] });
      expect(component.selectedItemForEdit.id).toBe(7);
      expect(passwordConfirmation.confirm).toHaveBeenCalledTimes(2);
    });

    /**
     * @description Only the permissions on top of the role are offered (accounts audit AC-16): the
     *   role's own are not listed, a hint names the role and their count; the explicit extra
     *   permission stays selected.
     * @input  edit manager (role with 2 permissions) with user_permissions ['web-news-view']
     * @output options ['10'] only; hint with 'manager' and 2; '10' in permission_ids
     */
    it('offers only the permissions on top of the role', fakeAsync(() => {
      ctx.i18n.getValue.and.callFake((path: string) => path === 'administrators.field_permissions_role_hint' ? 'Role {role}: {count}' : path);
      component.ngOnInit();
      component.handleEditFormOpened({ id: 7, roles: [{ id: 3 }], user_permissions: ['web-news-view'] });
      expect(field('permission_ids').options.map((o: any) => o.value)).toEqual(['10']);
      expect(field('permission_ids').hint).toBe('Role manager: 2');
      expect(component.selectedItemForEdit.permission_ids).toContain('10');
      discardPeriodicTasks();
    }));

    /**
     * @description The own account's role cannot be changed (no self-escalation / lock-out).
     * @input  edit own account (id 1)
     * @output role_id editable false with hint 'administrators.field_role_own_account_hint'
     */
    it('locks the role of the own account', fakeAsync(() => {
      component.ngOnInit();
      component.handleEditFormOpened({ id: 1, roles: [{ id: 1 }] });
      expect(field('role_id').editable).toBeFalse();
      expect(field('role_id').hint).toBe('administrators.field_role_own_account_hint');
      discardPeriodicTasks();
    }));

    /**
     * @description Changing the role in the form pre-fills that role's permissions and forced 2FA.
     * @input  create form; handleFieldChanged({ columnName: 'role_id', value: '2' })
     * @output formFieldOverrides { permission_ids: ['10'], enable_2fa: true }; enable_2fa locked
     */
    it('updates permissions and 2FA when the role changes', fakeAsync(() => {
      component.ngOnInit();
      component.handleCreateFormOpened();
      component.handleFieldChanged({ columnName: 'role_id', value: '2' });
      expect(component.formFieldOverrides).toEqual({ permission_ids: ['10'], enable_2fa: true });
      expect(field('enable_2fa').editable).toBeFalse();
      component.handleFieldChanged({ columnName: 'full_name', value: 'x' });
      expect(component.formFieldOverrides).toEqual({ permission_ids: ['10'], enable_2fa: true });
      discardPeriodicTasks();
    }));

    /**
     * @description Saving strips permissions the role already grants, converts types and checkboxes.
     * @input  edit manager (id 7); submit { id: 7, role_id: '3', permission_ids: ['10', '11'], enable_2fa: 'on', is_blocked: 0 }
     * @output put('core/users/7', { id: 7, role_id: 3, permission_ids: [10], enable_2fa: true, is_blocked: false }); success alert
     */
    it('sends only explicit permissions and real booleans', fakeAsync(() => {
      component.ngOnInit();
      component.handleEditFormOpened({ id: 7, roles: [{ id: 3 }] });
      component.handleFormSubmitted({ id: 7, role_id: '3', permission_ids: ['10', '11'], enable_2fa: 'on', is_blocked: 0 });
      const [url, body] = (ctx.dataHandler as any).put.calls.mostRecent().args;
      expect(url).toBe('core/users/7');
      expect(body).toEqual(jasmine.objectContaining({ id: 7, role_id: 3, permission_ids: [10], enable_2fa: true, is_blocked: false }));
      expect(ctx.alert.open).toHaveBeenCalledWith('administrators.success_title', 'administrators.account_updated', 'success');
      discardPeriodicTasks();
    }));

    /**
     * @description A changed login e-mail of the OWN account is shown in the header at once and
     *   ends the other tabs of the account in this browser; the own e-mail sent back unchanged and
     *   saving another account touch neither.
     * @input  edit account 7 with a new e-mail; edit the own account (id 1, me@firma.cz) with the
     *   same e-mail in other case; then with 'me-new@firma.cz'
     * @output setUserEmail / endOtherTabs only for the last save, with 'me-new@firma.cz'
     */
    it('updates the header after the own e-mail changed', fakeAsync(() => {
      component.ngOnInit();
      component.handleEditFormOpened({ id: 7, roles: [{ id: 3 }], user_email: 'other@firma.cz' });
      component.handleFormSubmitted({ id: 7, role_id: '3', user_email: 'other-new@firma.cz' });
      component.handleEditFormOpened({ id: 1, roles: [{ id: 3 }], user_email: 'me@firma.cz' });
      component.handleFormSubmitted({ id: 1, role_id: '3', user_email: 'ME@firma.cz' });
      expect(ctx.auth.setUserEmail).not.toHaveBeenCalled();
      expect(ctx.auth.endOtherTabs).not.toHaveBeenCalled();

      component.handleEditFormOpened({ id: 1, roles: [{ id: 3 }], user_email: 'me@firma.cz' });
      component.handleFormSubmitted({ id: 1, role_id: '3', user_email: 'me-new@firma.cz' });
      expect(ctx.auth.setUserEmail).toHaveBeenCalledOnceWith('me-new@firma.cz');
      expect(ctx.auth.endOtherTabs).toHaveBeenCalledTimes(1);
      discardPeriodicTasks();
    }));

    /**
     * @description Changing the role says BEFORE saving that the extra permissions go (accounts
     *   audit AC-14) and resets them; no extra dialog after saving.
     * @input  edit manager (role 3); role field changed to '2'; back to '3'; submit with role_id '2'
     * @output role hint 'field_role_change_resets_hint', none with the original role; permission_ids [];
     *   forced 2FA fields removed from the payload; only the success alert
     */
    it('warns before saving that a new role resets the extra permissions', fakeAsync(() => {
      component.ngOnInit();
      component.handleEditFormOpened({ id: 7, roles: [{ id: 3 }] });
      expect(field('role_id').hint).toBeUndefined();
      component.handleFieldChanged({ columnName: 'role_id', value: '2' });
      expect(field('role_id').hint).toBe('administrators.field_role_change_resets_hint');
      component.handleFieldChanged({ columnName: 'role_id', value: '3' });
      expect(field('role_id').hint).toBeUndefined();

      component.handleFormSubmitted({ id: 7, role_id: '2', permission_ids: ['11'], enable_2fa: true, two_fa_forced_by_admin: true, status: 'active', status_label: 'x' });
      const body = (ctx.dataHandler as any).put.calls.mostRecent().args[1];
      expect(body.permission_ids).toEqual([]);
      expect(body.enable_2fa).toBeUndefined();
      expect(body.two_fa_forced_by_admin).toBeUndefined();
      expect(body.status).toBeUndefined();
      expect(body.status_label).toBeUndefined();
      expect(ctx.alert.open.calls.allArgs().map((a: any[]) => a[1])).toEqual(['administrators.account_updated']);
      discardPeriodicTasks();
    }));

    /**
     * @description A new account is created with POST; a failed activation e-mail is reported
     *   (finding #11).
     * @input  create form; submit { user_email: 'jan@firma.cz', full_name: 'Jan', role_id: '3' }; then
     *   the API answers meta.activation_email_sent false
     * @output postWithMeta('core/users', { …, role_id: 3 }); alert account_created; then warning activation_email_failed
     */
    it('creates a new account', fakeAsync(() => {
      component.ngOnInit();
      component.handleCreateFormOpened();
      component.handleFormSubmitted({ user_email: 'jan@firma.cz', full_name: 'Jan', role_id: '3' });
      expect((ctx.dataHandler as any).postWithMeta).toHaveBeenCalledWith('core/users', jasmine.objectContaining({ user_email: 'jan@firma.cz', role_id: 3 }));
      expect(ctx.alert.open).toHaveBeenCalledWith('administrators.success_title', 'administrators.account_created', 'success');

      // activation e-mail failed → warning instead of success (finding #11)
      (ctx.dataHandler as any).postWithMeta.and.returnValue(of({ data: { id: 8 }, meta: { activation_email_sent: false } }));
      component.handleCreateFormOpened();
      component.handleFormSubmitted({ user_email: 'eva@firma.cz', full_name: 'Eva', role_id: '3' });
      expect(ctx.alert.open).toHaveBeenCalledWith('administrators.activation_email_failed_title', 'administrators.activation_email_failed', 'warning');
      discardPeriodicTasks();
    }));

    /**
     * @description The e-mail policy modal (shared popup frame): open locks scroll; opening it again uses the cached
     *   policy (no request); domain saved trimmed, rules added and removed - each change drops the
     *   cache, so the next opening reads the policy again.
     *   Before a change the API is asked who would lose the access (AC-04): nobody = saved at once,
     *   somebody = a confirmation naming them; after saving the signed-out count is said.
     * @input  open + render; close + open; primaryEmailDomain '  nova.cz ' (impact 0); savePrimaryDomain();
     *   add rule 'x.cz'; remove rule 1 (impact 2, one listed; 2 signed out); close + render; open again
     * @output lock(); no second GET of the policy; impact + putWithMeta('…/primary-domain', { primary_email_domain: 'nova.cz' });
     *   post rule; confirm with the count and the listed account; deleteWithMeta rule 1 + 'signed out'
     *   alert; unlock(); GET of the policy on the second opening
     */
    it('manages the e-mail access policy', fakeAsync(() => {
      const policyLoads = () => (ctx.dataHandler as any).get.calls.allArgs().filter((a: any[]) => a[0] === 'core/email-access-policy').length;
      component.openEmailAccessPolicyModal();
      (component as any).cd.markForCheck();
      fixture.detectChanges();
      expect(scrollLock.lock).toHaveBeenCalled();
      expect((fixture.nativeElement as HTMLElement).querySelector('.am-card')!.getAttribute('data-size')).toBe('md');
      const loaded = policyLoads();
      component.closeEmailAccessPolicyModal();
      component.openEmailAccessPolicyModal();
      expect(policyLoads()).toBe(loaded);
      component.primaryEmailDomain = '  nova.cz ';
      let impact: any = { count: 0, accounts: [], locks_you_out: false };
      (ctx.dataHandler as any).post.and.callFake((url: string) => url === 'core/email-access-policy/impact'
        ? of(impact) : of({ id: 3, type: 'domain', value: 'x.cz' }));
      (ctx.dataHandler as any).putWithMeta.and.returnValue(of({ data: { primary_email_domain: 'nova.cz' }, meta: { sessions_revoked: 0 } }));
      component.savePrimaryDomain();
      flushMicrotasks();
      expect((ctx.dataHandler as any).post).toHaveBeenCalledWith('core/email-access-policy/impact', { primary_email_domain: 'nova.cz' });
      expect((ctx.dataHandler as any).putWithMeta).toHaveBeenCalledWith('core/email-access-policy/primary-domain', { primary_email_domain: 'nova.cz' });
      expect(ctx.confirm.open).not.toHaveBeenCalled();
      component.newRuleValue = ' x.cz ';
      component.addEmailAccessRule();
      expect((ctx.dataHandler as any).post).toHaveBeenCalledWith('core/email-access-policy/rules', { type: 'domain', value: 'x.cz' });
      expect(component.domainRules.map(r => r.value)).toContain('x.cz');

      impact = { count: 2, accounts: [{ full_name: 'Petr', user_email: 'petr@partner.cz' }], locks_you_out: false };
      ctx.i18n.getValue.and.callFake((path: string) => ({
        'administrators.policy_impact_message': '{count}: {accounts}',
        'administrators.policy_impact_more': '+{count}',
        'administrators.policy_sessions_revoked': 'out {count}',
      } as Record<string, string>)[path] ?? path);
      (ctx.dataHandler as any).deleteWithMeta.and.returnValue(of({ data: null, meta: { sessions_revoked: 2 } }));
      component.removeEmailAccessRule(1);
      flushMicrotasks();
      expect(ctx.confirm.open.calls.mostRecent().args[1]).toBe('2: Petr (petr@partner.cz) +1');
      expect((ctx.dataHandler as any).deleteWithMeta).toHaveBeenCalledWith('core/email-access-policy/rules/1');
      expect(component.domainRules.map(r => r.id)).not.toContain(1);
      expect(ctx.alert.open.calls.mostRecent().args[1]).toBe('out 2');

      // cancelled confirmation: nothing is deleted
      ctx.confirm.open.and.returnValue(Promise.resolve(false));
      (ctx.dataHandler as any).deleteWithMeta.calls.reset();
      component.removeEmailAccessRule(2);
      flushMicrotasks();
      expect((ctx.dataHandler as any).deleteWithMeta).not.toHaveBeenCalled();
      component.closeEmailAccessPolicyModal();
      (component as any).cd.markForCheck();
      fixture.detectChanges();
      expect(scrollLock.unlock).toHaveBeenCalled();
      component.openEmailAccessPolicyModal();
      expect(policyLoads()).toBe(loaded + 1);
    }));

    /**
     * @description The e-mail policy button is visible only to sysadmin.
     * @input  toolbarButtons as sysadmin
     * @output openEmailAccessPolicy showIf true
     */
    it('shows the e-mail policy button to sysadmin', () => {
      expect(component.toolbarButtons.find(b => b.action === 'openEmailAccessPolicy')!.showIf).toBeTrue();
    });

    /**
     * @description A row of a sysadmin account opens the edit form only after the own password;
     *   cancelling the password closes the record (no dead ?record in the address).
     * @input  rendered page; record 9 (sysadmin) loaded from the address; confirm → false.
     * @output confirm('user:9'); closeRecord() called; no form open.
     */
    it('closes the record when the password before editing a sysadmin is cancelled', fakeAsync(() => {
      fixture.detectChanges();
      (ctx.dataHandler as any).getOne.and.returnValue(of({ id: 9, roles: [{ id: 1, role_name: 'sysadmin' }] }));
      passwordConfirmation.confirm.and.resolveTo(false);
      const close = spyOn(component, 'closeRecord');
      (component as any).loadRecord('9');
      flush();
      expect(passwordConfirmation.confirm).toHaveBeenCalledWith('user:9');
      expect(component.showCreateForm).toBeFalse();
      expect(close).toHaveBeenCalled();
      discardPeriodicTasks();
    }));
  });

  describe('as a regular administrator', () => {
    beforeEach(async () => { await setup('admin', ['web-news-view', 'core-administrators-update']); });

    /**
     * @description A non-sysadmin can assign only roles whose permissions they have themselves, never sysadmin.
     * @input  granted ['web-news-view', …]; handleCreateFormOpened()
     * @output role_id options ['editor'] only
     */
    it('offers only roles the admin may assign', fakeAsync(() => {
      component.ngOnInit();
      component.handleCreateFormOpened();
      expect(field('role_id').options.map((o: any) => o.label)).toEqual(['editor']);
      discardPeriodicTasks();
    }));

    /**
     * @description A non-sysadmin can grant only permissions they have themselves.
     * @input  handleCreateFormOpened()
     * @output permission_ids options ['10'] (web-news-view)
     */
    it('offers only permissions the admin has', fakeAsync(() => {
      component.ngOnInit();
      component.handleCreateFormOpened();
      expect(field('permission_ids').options.map((o: any) => o.value)).toEqual(['10']);
      discardPeriodicTasks();
    }));

    /**
     * @description Blocking and forcing 2FA are sysadmin-only fields; other accounts' e-mail is read-only.
     * @input  handleEditFormOpened({ id: 7, roles: [editor] })
     * @output no is_blocked and no two_fa_forced_by_admin field; user_email editable false
     */
    it('hides sysadmin-only fields and locks foreign e-mails', fakeAsync(() => {
      component.ngOnInit();
      component.handleEditFormOpened({ id: 7, roles: [{ id: 2 }] });
      expect(fieldNames()).not.toContain('is_blocked');
      expect(fieldNames()).not.toContain('two_fa_forced_by_admin');
      expect(field('user_email').editable).toBeFalse();
      discardPeriodicTasks();
    }));

    /**
     * @description Read-only fields are never sent, even if the form contains them.
     * @input  edit foreign account 7; submit with user_email 'hacked@x.cz' and is_blocked true
     * @output payload without user_email and without is_blocked
     */
    it('never sends read-only or hidden fields', fakeAsync(() => {
      component.ngOnInit();
      component.handleEditFormOpened({ id: 7, roles: [{ id: 2 }] });
      component.handleFormSubmitted({ id: 7, role_id: '2', user_email: 'hacked@x.cz', is_blocked: true, full_name: 'X' });
      const body = (ctx.dataHandler as any).put.calls.mostRecent().args[1];
      expect(body.user_email).toBeUndefined();
      expect(body.is_blocked).toBeUndefined();
      expect(body.full_name).toBe('X');
      discardPeriodicTasks();
    }));

    /**
     * @description The profile photo: an edit-only field saved by its own endpoint - never sent
     *   with the account; the photo of a sysadmin account is only shown to a non-sysadmin, the
     *   own one stays editable; the list shows it next to the ID and it is never exported.
     * @input  edit account 7 (editor) and submit with avatar_url; edit sysadmin account 9; own
     *   account 1 with the sysadmin role; create form; table / details columns.
     * @output avatar editable, not in the PUT body; read-only for 9; editable for 1; hidden in the
     *   create form (show_in_create false); column 'avatar_url' second, details 'avatar_url' type 'avatar'.
     */
    it('handles the profile photo field', fakeAsync(() => {
      passwordConfirmation.confirm.and.returnValue(Promise.resolve(true));
      component.ngOnInit();
      component.handleEditFormOpened({ id: 7, roles: [{ id: 2 }], avatar_url: '/a.webp' });
      expect(field('avatar_url').type).toBe('avatar');
      expect(field('avatar_url').editable).toBeTrue();
      component.handleFormSubmitted({ id: 7, role_id: '2', full_name: 'X', avatar_url: '/a.webp' });
      expect((ctx.dataHandler as any).put.calls.mostRecent().args[1].avatar_url).toBeUndefined();

      component.handleEditFormOpened({ id: 9, roles: [{ id: 1, role_name: 'sysadmin' }] });
      flushMicrotasks();
      expect(field('avatar_url').editable).toBeFalse();
      component.handleEditFormOpened({ id: 1, roles: [{ id: 1, role_name: 'sysadmin' }] });
      flushMicrotasks();
      expect(field('avatar_url').editable).toBeTrue();

      component.handleCreateFormOpened();
      expect(field('avatar_url').show_in_create).toBeFalse();
      expect(component.tableColumns[1]).toEqual(jasmine.objectContaining({ key: 'avatar_url', type: 'avatar' }));
      expect(component.detailsColumns.find(c => c.key === 'avatar_url')?.type).toBe('avatar');
      discardPeriodicTasks();
    }));

    /**
     * @description The password button is shown for the own account only (non-sysadmin).
     * @input  password_reset row button; rows id 1 (own) and 7
     * @output visibleWhen true for 1, false for 7
     */
    it('allows password reset only for the own account', () => {
      const btn = component.buttons.find(b => b.action === 'password_reset')!;
      expect(btn.visibleWhen!({ id: 1 })).toBeTrue();
      expect(btn.visibleWhen!({ id: 7 })).toBeFalse();
    });

    /**
     * @description Non-sysadmin does not see the e-mail policy button and does not load the policy.
     * @input  ngOnInit(); toolbarButtons
     * @output no GET core/email-access-policy; openEmailAccessPolicy showIf false
     */
    it('has no e-mail policy access', fakeAsync(() => {
      component.ngOnInit();
      expect((ctx.dataHandler as any).get).not.toHaveBeenCalledWith('core/email-access-policy');
      expect(component.toolbarButtons.find(b => b.action === 'openEmailAccessPolicy')!.showIf).toBeFalse();
      discardPeriodicTasks();
    }));

    /**
     * @description The reset form checks the new password with the shared Unicode policy, not an
     *   ASCII pattern (finding #37).
     * @input  createResetPasswordFormFields(i18n)
     * @output new_password: passwordPolicy true, no pattern
     */
    it('validates the reset password with the password policy', () => {
      const field = createResetPasswordFormFields(ctx.i18n as any).find(f => f.column_name === 'new_password')!;
      expect(field.passwordPolicy).toBeTrue();
      expect(field.pattern).toBeUndefined();
    });

    /**
     * @description Password reset sends the new password as its own confirmation; the own
     *   password also ends the other tabs of the account in this browser, another account's not.
     * @input  handleResetPasswordFormOpened({ id: 1, user_email: 'a@b.cz' }); submit { id: 1, old_password: 'o', new_password: 'n' };
     *   then submit for account 7
     * @output put('core/users/1/change-password', { old_password: 'o', new_password: 'n', new_password_confirmation: 'n' });
     *   endOtherTabs once (own account only)
     */
    it('changes a password', () => {
      ctx.i18n.getValue.and.callFake((p: string) => (p === 'administrators.reset_password_title_with_email' ? 'Reset {email}' : p));
      component.handleResetPasswordFormOpened({ id: 1, user_email: 'a@b.cz' });
      expect(component.resetPasswordTitle).toBe('Reset a@b.cz');
      expect(component.showResetPasswordForm).toBeTrue();
      component.handleResetPasswordFormSubmitted({ id: 1, old_password: 'o', new_password: 'n' });
      expect((ctx.dataHandler as any).put).toHaveBeenCalledWith('core/users/1/change-password',
        { old_password: 'o', new_password: 'n', new_password_confirmation: 'n' });
      expect(component.showResetPasswordForm).toBeFalse();
      expect(ctx.auth.endOtherTabs).toHaveBeenCalledTimes(1);
      component.handleResetPasswordFormSubmitted({ id: 7, old_password: 'o', new_password: 'n' });
      expect(ctx.auth.endOtherTabs).toHaveBeenCalledTimes(1);
    });

    /**
     * @description The activation e-mail is resent only for accounts that are not active yet.
     * @input  handleResendActivation({ id: 7, activated_at: '2026-01-01' }), then ({ id: 8 })
     * @output info alert 'administrators.account_already_active'; post('core/users/8/resend-activation', {})
     */
    it('resends the activation e-mail for inactive accounts only', () => {
      component.handleResendActivation({ id: 7, activated_at: '2026-01-01' });
      expect(ctx.alert.open).toHaveBeenCalledWith('administrators.info_title', 'administrators.account_already_active', 'info');
      component.handleResendActivation({ id: 8 });
      expect((ctx.dataHandler as any).post).toHaveBeenCalledWith('core/users/8/resend-activation', {});
    });
  });
  describe('page plumbing', () => {
    beforeEach(async () => { await setup('sysadmin'); });

    /**
     * @description Toolbar dispatch, filters, details and the caption.
     * @input handleToolbarAction for each action + unknown; applyFilters / clearFilters; handleViewDetails without / with id.
     * @output each handler once; filters set / reset + refresh; details only for an id; caption key.
     */
    it('dispatches toolbar actions, filters and details', fakeAsync(() => {
      component.ngOnInit();
      const handlers = ['toggleFilters', 'handleCreateFormOpened', 'exportActiveTable', 'openGraphBuilder', 'openEmailAccessPolicyModal', 'toggleTable']
        .map(m => spyOn(component as any, m));
      ['toggleFilters', 'handleCreateFormOpened', 'exportActiveTable', 'openGraphBuilder', 'openEmailAccessPolicy', 'toggleTable', 'nope']
        .forEach(a => component.handleToolbarAction(a));
      handlers.forEach(h => expect(h).toHaveBeenCalledTimes(1));

      const refresh = spyOn(component, 'refreshData');
      component.applyFilters({ role_id: 2 });
      expect(component.filters).toEqual({ role_id: 2 });
      component.clearFilters();
      expect(component.filters).toEqual({ sort_by: 'id', sort_direction: 'desc' });
      expect(refresh).toHaveBeenCalledTimes(2);

      component.handleViewDetails({});
      expect((ctx.dataHandler as any).getOne).not.toHaveBeenCalled();
      (ctx.dataHandler as any).getOne.and.returnValue(of({ id: 4, user_email: 'x@firma.cz' }));
      component.handleViewDetails({ id: 4 });
      expect([component.showDetails, component.selectedItemForDetails.id]).toEqual([true, 4]);
      expect(component.tableCaption).toBe('administrators.table_header_accounts');
      discardPeriodicTasks();
    }));

    /**
     * @description Saving a sysadmin account never sends is_blocked; a 2FA-forced role drops the 2FA fields.
     * @input handleFormSubmitted for an existing sysadmin (is_blocked true) and a new editor (forces 2FA).
     * @output PUT payload without is_blocked; POST payload without enable_2fa / two_fa_forced_by_admin.
     */
    it('strips fields the role does not allow', fakeAsync(() => {
      component.ngOnInit();
      component.handleEditFormOpened({ id: 9, role_id: 1, roles: [{ id: 1 }], user_email: 'root@firma.cz' });
      (ctx.dataHandler as any).put.and.returnValue(of({ id: 9 }));
      component.handleFormSubmitted({ id: 9, role_id: 1, user_email: 'root@firma.cz', is_blocked: true });
      expect((ctx.dataHandler as any).put.calls.mostRecent().args[1].is_blocked).toBeUndefined();

      component.handleCreateFormOpened();
      (ctx.dataHandler as any).postWithMeta.and.returnValue(of({ data: { id: 10 }, meta: { activation_email_sent: true } }));
      component.handleFormSubmitted({ role_id: 2, user_email: 'new@firma.cz', enable_2fa: false, two_fa_forced_by_admin: false });
      const created = (ctx.dataHandler as any).postWithMeta.calls.mostRecent().args[1];
      expect(created.enable_2fa).toBeUndefined();
      expect(created.two_fa_forced_by_admin).toBeUndefined();
      discardPeriodicTasks();
    }));

    /**
     * @description Policy load / save failures stop the spinners; the modal cannot close while
     *   saving; destroying the page with an open modal releases the scroll lock; the activation
     *   button only for accounts without activation.
     * @input policy GET error; PUT error; close while saving; destroy with modal open; visibleWhen.
     * @output loading / saving false; modal stays open while saving; unlock on destroy; visibleWhen false / true.
     */
    it('recovers from e-mail policy errors', fakeAsync(() => {
      (ctx.dataHandler as any).get.and.callFake((url: string) => url === 'core/email-access-policy' ? throwError(() => new Error('x')) : of(rolesMeta));
      component.ngOnInit();
      component.openEmailAccessPolicyModal();
      expect(component.emailAccessPolicyLoading).toBeFalse();
      (ctx.dataHandler as any).post.and.returnValue(of({ count: 0, accounts: [], locks_you_out: false }));
      (ctx.dataHandler as any).putWithMeta.and.returnValue(throwError(() => new Error('x')));
      component.primaryEmailDomain = 'jina.cz';
      component.savePrimaryDomain();
      flushMicrotasks();
      expect((ctx.dataHandler as any).putWithMeta).toHaveBeenCalled();
      expect(component.emailAccessPolicySaving).toBeFalse();
      component.emailAccessPolicySaving = true;
      component.savePrimaryDomain();
      component.closeEmailAccessPolicyModal();
      expect(component.showEmailAccessPolicyModal).toBeTrue();
      component.emailAccessPolicySaving = false;

      (component as any).cd.markForCheck();
      fixture.detectChanges();
      scrollLock.unlock.calls.reset();
      fixture.destroy();
      expect(scrollLock.unlock).toHaveBeenCalled();
      const activate = component.buttons.find((b: any) => b.action === 'resend_activation') as any;
      expect(activate.visibleWhen({ activated_at: '2026-01-01' })).toBeFalse();
      expect(activate.visibleWhen({})).toBeTrue();
      expect(activate.visibleWhen({ can_manage: false })).toBeFalse();
      discardPeriodicTasks();
    }));
  });

  describe('accounts audit 2026-11-29', () => {
    beforeEach(async () => { await setup('admin'); });

    const button = (action: string) => component.buttons.find((b: any) => b.action === action) as any;

    /**
     * @description An account the signed-in user may not manage (`can_manage` false) has no edit,
     *   delete, link or activation button - its row opens the read-only detail, without a password
     *   prompt (AC-12, AC-13).
     * @input buttons; rows {can_manage: false, status: 'active'} and {can_manage: true, status: 'active'}
     * @output edit / delete / password_link false for the first, true for the second; activation false
     */
    it('leaves an account above the user read-only', () => {
      const above = { id: 5, can_manage: false, status: 'active', activated_at: '2026-01-01' };
      const below = { id: 6, can_manage: true, status: 'active', activated_at: '2026-01-01' };
      for (const action of ['edit', 'delete', 'password_link']) {
        expect(button(action).visibleWhen(above)).withContext(action).toBeFalse();
        expect(button(action).visibleWhen(below)).withContext(action).toBeTrue();
      }
      expect(button('resend_activation').visibleWhen({ id: 7, can_manage: false })).toBeFalse();
      expect(passwordConfirmation.confirm).not.toHaveBeenCalled();
    });

    /**
     * @description Own password only on the own row; a link to a new password only for another
     *   active account (not pending, not blocked) - AC-06.
     * @input own row (id = signed-in), active / pending / blocked rows of others
     * @output password_reset: own only; password_link: active others only
     */
    it('changes the own password and sends the others a link', () => {
      const me = Number(ctx.auth.getUserId());
      expect(button('password_reset').visibleWhen({ id: me })).toBeTrue();
      expect(button('password_reset').visibleWhen({ id: me + 1 })).toBeFalse();
      expect(button('password_link').visibleWhen({ id: me, status: 'active' })).toBeFalse();
      expect(button('password_link').visibleWhen({ id: me + 1, status: 'active' })).toBeTrue();
      expect(button('password_link').visibleWhen({ id: me + 1, status: 'pending' })).toBeFalse();
      expect(button('password_link').visibleWhen({ id: me + 1, status: 'blocked' })).toBeFalse();
    });

    /**
     * @description The link is sent after a confirmation; a cancelled one sends nothing.
     * @input handlePasswordLink(row) confirmed; then cancelled
     * @output post('core/users/9/send-password-reset'); success alert; nothing the second time
     */
    it('sends a link to a new password after a confirmation', fakeAsync(() => {
      (ctx.dataHandler as any).post.and.returnValue(of({ message: 'ok' }));
      component.handlePasswordLink({ id: 9, user_email: 'eva@firma.cz' });
      flushMicrotasks();
      expect((ctx.dataHandler as any).post).toHaveBeenCalledWith('core/users/9/send-password-reset', {});
      expect(ctx.alert.open).toHaveBeenCalledWith('administrators.sent_title', 'administrators.password_link_sent', 'success');

      (ctx.dataHandler as any).post.calls.reset();
      ctx.confirm.open.and.returnValue(Promise.resolve(false));
      component.handlePasswordLink({ id: 9, user_email: 'eva@firma.cz' });
      flushMicrotasks();
      expect((ctx.dataHandler as any).post).not.toHaveBeenCalled();
    }));

    /**
     * @description 2FA of another account that has it on is locked for a non-sysadmin (AC-03); the
     *   own account and an account without 2FA stay editable.
     * @input edit another account with enable_2fa true; one with false; the own one with true
     * @output enable_2fa editable false + hint; editable; editable
     */
    it('locks 2FA of another account on for a non-sysadmin', fakeAsync(() => {
      component.ngOnInit();
      component.handleEditFormOpened({ id: 40, roles: [{ id: 3 }], enable_2fa: true, can_manage: true });
      expect(field('enable_2fa').editable).toBeFalse();
      expect(field('enable_2fa').hint).toBe('administrators.field_enable_2fa_off_sysadmin_hint');
      component.handleEditFormOpened({ id: 41, roles: [{ id: 3 }], enable_2fa: false, can_manage: true });
      expect(field('enable_2fa').editable).not.toBeFalse();
      component.handleEditFormOpened({ id: Number(ctx.auth.getUserId()), roles: [{ id: 3 }], enable_2fa: true });
      expect(field('enable_2fa').editable).not.toBeFalse();
      discardPeriodicTasks();
    }));

    /**
     * @description Rows and records get the label of their state and the names of the extra
     *   permissions; the record popup has the name as its heading (AC-17, AC-18).
     * @input mapListRow of pending / blocked / active rows; edit form of 'Eva Hlavní' with an extra permission
     * @output status_label status_pending / status_blocked / status_active; recordHeading 'Eva Hlavní';
     *   extra_permissions_label = the translated name of the permission
     */
    it('labels the state and names the record', fakeAsync(() => {
      component.ngOnInit();
      const map = (row: any) => (component as any).mapListRow(row);
      expect(map({ status: 'pending' }).status_label).toBe('administrators.status_pending');
      expect(map({ is_blocked: true }).status_label).toBe('administrators.status_blocked');
      expect(map({ activated_at: '2026-01-01' }).status).toBe('active');
      component.handleEditFormOpened({ id: 42, full_name: 'Eva Hlavní', roles: [{ id: 3 }], user_permissions: ['web-news-view'], can_manage: true });
      expect(component.recordHeading).toBe('Eva Hlavní');
      expect(component.selectedItemForEdit.extra_permissions_label).toBe('permission-descriptions.web-news-view');
      component.handleCreateFormOpened();
      expect(component.recordHeading).toBe('');
      discardPeriodicTasks();
    }));
  });
});

