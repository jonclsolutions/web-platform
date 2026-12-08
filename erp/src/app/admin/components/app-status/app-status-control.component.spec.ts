/**
 * @file app-status-control.component.spec.ts
 * @path src/app/admin/components/app-status/app-status-control.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AppStatusControlComponent: the state pill (texts of
 *   AppStatusService), the switch only with the permission and a known state, the shared password
 *   dialog (target state, warning, the maintenance text field, cancel), a successful switch with
 *   the note beside the button and a refused one.
 * @dependencies src/testing/admin-test-helpers.ts (DataHandler spy, permission stub, alert spy,
 *   i18n stub returning the key path); PasswordDialogService spy.
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { AppStatusControlComponent } from './app-status-control.component';
import { AppStatus } from './app-status.service';
import { PasswordDialogOptions, PasswordDialogService } from '../../../core/services/password-dialog.service';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';
import { requiresApps } from '../../../../testing/requires-apps';

describe('AppStatusControlComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<AppStatusControlComponent>;
  let component: AppStatusControlComponent;
  let passwordDialog: jasmine.SpyObj<PasswordDialogService>;
  /** Options of the last opened password dialog. */
  const dialogOptions = (): PasswordDialogOptions => passwordDialog.open.calls.mostRecent().args[0];
  const el = () => fixture.nativeElement as HTMLElement;
  const state = (over: Partial<AppStatus> = {}): AppStatus[] => [{ id: 'web', health: 'ok', active: true, maintenance_message: null, diagnostics: null, checked_at: 'x', ...over }];

  /** Renders the control of an application (default the web) with the given states and permissions. */
  function create(statuses: AppStatus[], granted: string[] = [], appId = 'web'): void {
    requiresApps('web');
    ctx = createAdminTestContext({ granted });
    (ctx.dataHandler as any).getInBackground.and.returnValue(of(statuses));
    passwordDialog = jasmine.createSpyObj<PasswordDialogService>('PasswordDialogService', ['open']);
    passwordDialog.open.and.returnValue(Promise.resolve(false));
    TestBed.configureTestingModule({
      imports: [AppStatusControlComponent],
      providers: [...ctx.providers, { provide: PasswordDialogService, useValue: passwordDialog }],
    });
    fixture = TestBed.createComponent(AppStatusControlComponent);
    component = fixture.componentInstance;
    fixture.componentRef.setInput('appId', appId);
    fixture.detectChanges();
  }

  /**
   * @description The pill shows the state text and colour of AppStatusService (on / admin only /
   *   maintenance); without the permission there is no button; a hidden state (`showState`
   *   false) leaves only the button "Start maintenance".
   * @input ok + active; offline; ok with web-set-maintenance-mode and showState false.
   * @output 'app-status.state_on' (class --ok), no button; 'app-status.state_maintenance'
   *   (--offline); only the button 'app-status.switch_off'.
   */
  it('shows the state and the switch by permission', () => {
    create(state());
    expect(el().querySelector('.as-state--ok')!.textContent!.trim()).toBe('app-status.state_on');
    expect(el().querySelector('.as-switch-btn')).toBeNull();

    TestBed.resetTestingModule();
    create(state({ health: 'offline', active: false }));
    expect(el().querySelector('.as-state--offline')!.textContent!.trim()).toBe('app-status.state_maintenance');

    TestBed.resetTestingModule();
    create(state(), ['web-set-maintenance-mode']);
    fixture.componentRef.setInput('showState', false);
    fixture.detectChanges();
    expect(el().querySelector('.as-state')).toBeNull();
    expect(el().querySelector('.as-switch-btn')!.textContent!.trim()).toBe('app-status.switch_off');
  });

  /**
   * @description An unknown state (still loading, or unreadable = active null) offers no switch -
   *   "Start maintenance" must not be offered by guess; in maintenance the button ends it.
   * @input with the permission: no state; error state; offline.
   * @output no button; no button; 'app-status.switch_on' with the class --end.
   */
  it('offers the switch only for a known state', () => {
    create([], ['web-set-maintenance-mode']);
    expect(el().querySelector('.as-switch-btn')).toBeNull();

    TestBed.resetTestingModule();
    create(state({ health: 'error', active: null }), ['web-set-maintenance-mode']);
    expect(el().querySelector('.as-switch-btn')).toBeNull();

    TestBed.resetTestingModule();
    create(state({ health: 'offline', active: false }), ['web-set-maintenance-mode']);
    const button = el().querySelector('.as-switch-btn') as HTMLButtonElement;
    expect(button.textContent!.trim()).toBe('app-status.switch_on');
    expect(button.classList).toContain('as-switch-btn--end');
  });

  /**
   * @description Starting the maintenance opens the shared password dialog with the target state,
   *   the warning and the text field of the maintenance page (the page shows it in every
   *   language), prefilled with the saved text - empty without one (the page then shows its
   *   translated default); cancel changes nothing.
   * @input web switched on with the saved text 'Back soon'; click; cancelled (false). Then without
   *   a saved text.
   * @output title modal_title_off, highlight modal_state_maintenance (warning), warning off,
   *   confirm switch_off, note {label modal_message_label, value 'Back soon', maxLength 500}; no
   *   PUT, no notice; open() false. Without a text: value ''.
   */
  it('asks for the password and the maintenance text', async () => {
    create(state({ maintenance_message: 'Back soon' }), ['web-set-maintenance-mode']);
    (el().querySelector('.as-switch-btn') as HTMLButtonElement).click();
    expect(dialogOptions()).toEqual(jasmine.objectContaining({
      title: 'app-status.modal_title_off', message: 'app-status.modal_intro',
      highlight: 'app-status.modal_state_maintenance', highlightTone: 'warning',
      warning: 'app-status.modal_warning_off', label: 'app-status.modal_password_label', confirmLabel: 'app-status.switch_off',
    }));
    expect(dialogOptions().note).toEqual(jasmine.objectContaining({ label: 'app-status.modal_message_label', value: 'Back soon', maxLength: 500 }));
    expect(await component.open()).toBeFalse();
    expect((ctx.dataHandler as any).put).not.toHaveBeenCalled();
    expect(component.notice()).toBeNull();

    TestBed.resetTestingModule();
    create(state(), ['web-set-maintenance-mode']);
    component.open();
    expect(dialogOptions().note!.value).toBe('');
  });

  /**
   * @description Ending the maintenance asks only for the password (no text field).
   * @input offline web; open().
   * @output title modal_title_on, highlight modal_state_active (success), no note.
   */
  it('ends the maintenance without the text field', () => {
    create(state({ health: 'offline', active: false, maintenance_message: 'Inventory' }), ['web-set-maintenance-mode']);
    component.open();
    expect(dialogOptions()).toEqual(jasmine.objectContaining({ title: 'app-status.modal_title_on', highlight: 'app-status.modal_state_active', highlightTone: 'success' }));
    expect(dialogOptions().note).toBeUndefined();
  });

  /**
   * @description The submit saves the change with the text written in the dialog (trimmed):
   *   success = null (dialog closes) and a short note beside the button that disappears after a
   *   while (no extra dialog); a refusal = '' (dialog stays open, the API error dialog of
   *   DataHandler announces it).
   * @input web: submit('pw', ' Inventory today ') with PUT ok; NOTICE_MS later; submit('bad', '')
   *   with PUT 403.
   * @output PUT web/settings {is_web_active false, web_maintenance_message 'Inventory today',
   *   confirm_password 'pw'}; note 'app-status.success_maintenance' in the live region, no alert;
   *   after NOTICE_MS none; 403 → ''.
   */
  it('switches the application or reports the refusal', fakeAsync(() => {
    create(state(), ['web-set-maintenance-mode']);
    passwordDialog.open.and.callFake(async options => (await options.submit('pw', ' Inventory today ')) === null);
    (ctx.dataHandler as any).put.and.returnValue(of({}));
    let done: boolean | undefined;
    component.open().then(result => (done = result));
    flushMicrotasks();
    expect(done).toBeTrue();
    const [endpoint, body] = (ctx.dataHandler as any).put.calls.mostRecent().args;
    expect(endpoint).toBe('web/settings');
    expect(body).toEqual({ is_web_active: false, web_maintenance_message: 'Inventory today', confirm_password: 'pw' });
    fixture.detectChanges();
    expect(el().querySelector('.as-notice')!.textContent!.trim()).toBe('app-status.success_maintenance');
    expect(ctx.alert.open).not.toHaveBeenCalled();
    tick(AppStatusControlComponent.NOTICE_MS);
    expect(component.notice()).toBeNull();

    (ctx.dataHandler as any).put.and.returnValue(throwError(() => ({ status: 403 })));
    let refused: string | null | undefined;
    dialogOptions().submit('bad', '').then(result => (refused = result));
    flushMicrotasks();
    expect(refused).toBe('');
    discardPeriodicTasks();
  }));

  /**
   * @description The portal (its page shows the saved text) saves the text written in the
   *   dialog; a blank one is saved as none.
   * @input portal switched on; submit('pw', ' Inventory today '); then submit('pw', '   ').
   * @output PUT project-portal/maintenance with portal_maintenance_message 'Inventory today', then null.
   */
  it('saves the maintenance text of the portal', fakeAsync(() => {
    requiresApps('project-portal');
    create([{ ...state()[0], id: 'project-portal' }], ['project-portal-set-maintenance-mode'], 'project-portal');
    (ctx.dataHandler as any).put.and.returnValue(of({}));
    passwordDialog.open.and.callFake(async options => (await options.submit('pw', ' Inventory today ')) === null);
    component.open();
    flushMicrotasks();
    const put = (ctx.dataHandler as any).put.calls.mostRecent().args;
    expect(put[0]).toBe('project-portal/maintenance');
    expect(put[1].portal_maintenance_message).toBe('Inventory today');

    (ctx.dataHandler as any).put.calls.reset();
    (ctx.dataHandler as any).getInBackground.and.returnValue(of([{ ...state()[0], id: 'project-portal' }]));
    component.status.statuses.set([{ ...state()[0], id: 'project-portal' }]);
    passwordDialog.open.and.callFake(async options => (await options.submit('pw', '   ')) === null);
    component.open();
    flushMicrotasks();
    expect((ctx.dataHandler as any).put.calls.mostRecent().args[1].portal_maintenance_message).toBeNull();
    discardPeriodicTasks();
  }));

  /**
   * @description The compact control (the header of a dashboard) has no separate button: the
   *   state itself is the switch for a user who may switch - its click opens the same password
   *   dialog; without the permission it stays a plain state.
   * @input compact; web switched on with web-set-maintenance-mode, click the state; offline (in
   *   maintenance); without the permission.
   * @output button.as-state--switch, no .as-switch-btn, aria-label 'app-status.state_on –
   *   app-status.switch_off', the dialog modal_title_off; in maintenance the label ends with
   *   switch_on; without the permission a span with role status, no button.
   */
  it('makes the state itself the switch in the compact control', () => {
    create(state(), ['web-set-maintenance-mode']);
    fixture.componentRef.setInput('compact', true);
    fixture.detectChanges();
    const pill = el().querySelector('button.as-state--switch') as HTMLButtonElement;
    expect(el().querySelector('.as-switch-btn')).toBeNull();
    expect(pill.getAttribute('aria-label')).toBe('app-status.state_on – app-status.switch_off');
    pill.click();
    expect(dialogOptions().title).toBe('app-status.modal_title_off');

    TestBed.resetTestingModule();
    create(state({ health: 'offline', active: false }), ['web-set-maintenance-mode']);
    fixture.componentRef.setInput('compact', true);
    fixture.detectChanges();
    expect(el().querySelector('button.as-state--switch')!.getAttribute('aria-label')).toBe('app-status.state_maintenance – app-status.switch_on');

    TestBed.resetTestingModule();
    create(state());
    fixture.componentRef.setInput('compact', true);
    fixture.detectChanges();
    expect(el().querySelector('button')).toBeNull();
    expect(el().querySelector('span.as-state')!.getAttribute('role')).toBe('status');
  });
});
