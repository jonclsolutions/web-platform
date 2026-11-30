/**
 * @file portal-account.component.spec.ts
 * @path src/app/apps/project-portal/public/sections/account/portal-account.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of PortalAccountComponent (My account): account data and how it signs
 *   in, the client's own e-mail notifications (form from the saved settings, e-mail required,
 *   save, failure, reset) and the change of the e-mail confirmed by a code (VP-09: the new address
 *   waits, code / send again / cancel, limits, the result of the confirmation link), the colour
 *   mode of the portal (applied at once, saved for the account, a failure puts it back).
 * @dependencies ../../portal.testing (stubs, sample data, Router spy); ActivatedRoute stub with
 *   the query of the address; fakeAsync for timers.
 */

import { TestBed, discardPeriodicTasks, fakeAsync } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap } from '@angular/router';
import { of, throwError } from 'rxjs';
import { PortalTestContext, failWith, setUpPortal, testProject } from '../../portal.testing';
import { PortalAccountComponent } from './portal-account.component';
import { UiThemeService } from '../../../../../core/services/ui-theme.service';

describe('PortalAccountComponent', () => {
  /** Sets up the portal for the account section with the query of the address. */
  const setUp = (query: Record<string, string> = {}): PortalTestContext => setUpPortal({
    imports: [PortalAccountComponent],
    providers: [{ provide: ActivatedRoute, useValue: { snapshot: { queryParamMap: convertToParamMap(query) } } }],
  });
  /** A refusal of the API with its error code. */
  const refuse = (status: number, error_code?: string) => () => throwError(() => ({ status, error: { error_code } }));
  /**
   * @description The form starts from the saved settings (all off without data), clearing the
   *   e-mail turns every notification off, a notification without an e-mail is refused before
   *   sending, saving posts the own settings and takes the answer; a failure shows an error;
   *   reset puts the saved values back; the switches are disabled without e-mail.
   * @input account section; e-mail + 2 switches → save (API answers the project with them);
   *   save again; cleared e-mail; switch without e-mail; failing save; reset; refreshed$ with account 6.
   * @output defaults, 5 disabled switches; post('projects/public/tok/account', {email trimmed, language, flags});
   *   saved + not dirty; no second post; flags off; 'email_required' without request; 'error'; draft = saved;
   *   the e-mail of account 6.
   */
  it('lets the client choose its e-mail notifications', fakeAsync(() => {
    const ctx = setUp();
    const fixture = TestBed.createComponent(PortalAccountComponent);
    const view = fixture.componentInstance;
    fixture.detectChanges();
    expect(view.accountSettings).toEqual({ email: '', language: 'cz', notify_replies: false, notify_checkpoint_status: false, notify_checkpoint_dates: false, notify_updates: false, notify_approvals: false });
    expect(view.accountSettingsDirty).toBeFalse();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelectorAll('.pp-switch').length).toBe(5);
    expect((el.querySelector('fieldset.pp-switches') as HTMLFieldSetElement).disabled).toBeTrue();

    view.accountSettings = { email: ' jana@client.cz ', language: 'en', notify_replies: true, notify_checkpoint_status: false, notify_checkpoint_dates: true, notify_updates: true, notify_approvals: false };
    const saved = { ...testProject().account!, email: 'jana@client.cz', language: 'en' as const, notify_replies: true, notify_checkpoint_status: false, notify_checkpoint_dates: true, notify_updates: true, notify_approvals: false };
    ctx.replies['/tok/account'] = () => of({ ...testProject(), account: saved });
    view.saveAccountSettings();
    expect(ctx.post).toHaveBeenCalledWith('projects/public/tok/account', {
      email: 'jana@client.cz', language: 'en', notify_replies: true, notify_checkpoint_status: false, notify_checkpoint_dates: true, notify_updates: true, notify_approvals: false,
    });
    expect(view.accountSaveResult).toBe('saved');
    expect(ctx.session.project()!.account!.notify_replies).toBeTrue();
    expect(view.accountSettingsDirty).toBeFalse();
    ctx.post.calls.reset();
    view.saveAccountSettings();
    expect(ctx.post).not.toHaveBeenCalled();

    view.accountSettings.email = '';
    view.onAccountEmailChange();
    expect([view.accountSettings.notify_replies, view.accountSettings.notify_checkpoint_dates]).toEqual([false, false]);
    view.accountSettings.notify_replies = true;
    view.saveAccountSettings();
    expect(view.accountSaveResult).toBe('email_required');
    expect(ctx.post).not.toHaveBeenCalled();

    view.accountSettings = { ...view.accountSettings, email: 'x@y.cz' };
    ctx.replies['/tok/account'] = failWith(422);
    view.saveAccountSettings();
    expect(view.accountSaveResult).toBe('error');
    expect(view.accountSaving).toBeFalse();
    view.resetAccountSettings();
    expect(view.accountSettings.email).toBe('jana@client.cz');
    expect(view.accountSaveResult).toBeNull();

    // Another account signed in (or a refresh): the form shows its settings.
    view.accountSettings.email = 'draft@y.cz';
    ctx.session.project.set({ ...testProject(), account: { id: 6, username: 'petr', display_name: 'Petr', email: 'petr@client.cz' } });
    ctx.session.refreshed$.next();
    expect(view.accountSettings.email).toBe('petr@client.cz');
    fixture.destroy();
    discardPeriodicTasks();
  }));

  /**
   * @description The account data shows how the account signs in and whether the e-mail is proven.
   * @input account without password, verified e-mail.
   * @output 'account_signin_code', 'account_email_verified', the username.
   */
  it('shows how the account signs in', fakeAsync(() => {
    const ctx = setUp();
    ctx.session.project.set({ ...testProject(), account: { ...testProject().account!, has_password: false, email: 'jana@client.cz', email_verified: true } });
    const fixture = TestBed.createComponent(PortalAccountComponent);
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.textContent).toContain('account_signin_code');
    expect(el.textContent).toContain('account_email_verified');
    expect(el.textContent).toContain('jana');
    fixture.destroy();
    discardPeriodicTasks();
  }));

  /**
   * @description A new e-mail is not used before it is confirmed (VP-09): saving it gives
   *   "e-mail sent" and the waiting card; the code (with spaces) confirms it - a wrong code, the
   *   limit and a failed sending have their own texts; send again; cancel keeps the address in
   *   use; the switches stay usable while an address waits.
   * @input account jana@client.cz; save with nova@client.cz (API: pending_email); code '12 34';
   *   code '123 456' → 422 EMAIL_CODE_INVALID; resend → 200, → 429, → 503 EMAIL_SEND_FAILED;
   *   confirm → project with the new e-mail; again pending + cancel.
   * @output 'email_sent' shown in the card with nova@client.cz (not at the end of the page); no
   *   request (5 digits); 'email_code_invalid';
   *   'email_sent', 'email_limit', 'email_send_failed'; POST …/account/email/confirm {code
   *   '123456'}, e-mail nova@client.cz, card gone, 'email_confirmed'; POST …/cancel,
   *   'email_change_cancelled', e-mail jana@client.cz.
   */
  it('confirms a new e-mail by the code', fakeAsync(() => {
    const ctx = setUp();
    const account = { ...testProject().account!, email: 'jana@client.cz', email_verified: true };
    ctx.session.project.set({ ...testProject(), account });
    const fixture = TestBed.createComponent(PortalAccountComponent);
    const view = fixture.componentInstance;
    const el = fixture.nativeElement as HTMLElement;
    fixture.detectChanges();
    expect(el.querySelector('.pp-account-pending')).toBeNull();

    const waiting = { ...testProject(), account: { ...account, pending_email: 'nova@client.cz' } };
    ctx.replies['/tok/account'] = () => of(waiting);
    view.accountSettings = { ...view.accountSettings, email: 'Nova@client.cz' };
    view.saveAccountSettings();
    fixture.detectChanges();
    expect(view.accountSaveResult).toBe('email_sent');
    expect(view.pendingEmail).toBe('nova@client.cz');
    expect(el.querySelector('.pp-account-pending')!.textContent).toContain('account_email_pending_title');
    // The result of the waiting e-mail is shown in its card, next to the code field.
    expect(el.querySelector('.pp-account-pending .pp-account-saved')!.textContent).toContain('account_result_email_sent');
    expect(el.querySelector('.pp-account-form .pp-account-saved')).toBeNull();
    expect((el.querySelector('fieldset.pp-switches') as HTMLFieldSetElement).disabled).toBeFalse();

    ctx.post.calls.reset();
    view.emailCode = '12 34';
    view.confirmEmail();
    expect(ctx.post).not.toHaveBeenCalled();
    view.emailCode = '123 456';
    ctx.replies['/email/confirm'] = refuse(422, 'EMAIL_CODE_INVALID');
    view.confirmEmail();
    expect(ctx.post).toHaveBeenCalledWith('projects/public/tok/account/email/confirm', { code: '123456' });
    expect(view.accountSaveResult).toBe('email_code_invalid');
    expect(view.resultIsError).toBeTrue();
    expect(view.emailBusy).toBeFalse();

    ctx.replies['/email/resend'] = () => of({});
    view.resendEmail();
    expect(view.accountSaveResult).toBe('email_sent');
    ctx.replies['/email/resend'] = refuse(429);
    view.resendEmail();
    expect(view.accountSaveResult).toBe('email_limit');
    ctx.replies['/email/resend'] = refuse(503, 'EMAIL_SEND_FAILED');
    view.resendEmail();
    expect(view.accountSaveResult).toBe('email_send_failed');

    ctx.replies['/email/confirm'] = () => of({ ...testProject(), account: { ...account, email: 'nova@client.cz', pending_email: null } });
    view.emailCode = '123456';
    view.confirmEmail();
    fixture.detectChanges();
    expect(ctx.session.project()!.account!.email).toBe('nova@client.cz');
    expect(view.accountSettings.email).toBe('nova@client.cz');
    expect(el.querySelector('.pp-account-pending')).toBeNull();
    expect(view.accountSaveResult).toBe('email_confirmed');
    expect(el.querySelector('.pp-account-form .pp-account-saved')!.textContent).toContain('account_result_email_confirmed');
    expect(view.resultIsError).toBeFalse();

    ctx.session.project.set(waiting);
    ctx.replies['/email/cancel'] = () => of({ ...testProject(), account });
    view.cancelEmailChange();
    expect(ctx.post).toHaveBeenCalledWith('projects/public/tok/account/email/cancel', {});
    expect(view.accountSaveResult).toBe('email_change_cancelled');
    expect(view.pendingEmail).toBeNull();
    expect(view.accountSettings.email).toBe('jana@client.cz');
    fixture.destroy();
    discardPeriodicTasks();
  }));

  /**
   * @description The confirmation link of the e-mail opens the section with its result once - the
   *   query is removed from the address; a limit of the e-mail change on save has its own text.
   * @input Query email=confirmed; then email=invalid; save refused 429 EMAIL_CHANGE_LIMIT.
   * @output 'email_confirmed' + navigate removing `email`; 'email_link_invalid' (error);
   *   'email_limit'.
   */
  it('shows the result of the confirmation link', fakeAsync(() => {
    let ctx = setUp({ email: 'confirmed' });
    let fixture = TestBed.createComponent(PortalAccountComponent);
    fixture.detectChanges();
    expect(fixture.componentInstance.accountSaveResult).toBe('email_confirmed');
    expect(ctx.navigate).toHaveBeenCalledWith([], jasmine.objectContaining({ queryParams: { email: null }, replaceUrl: true }));
    fixture.destroy();
    discardPeriodicTasks();

    TestBed.resetTestingModule();
    ctx = setUp({ email: 'invalid' });
    fixture = TestBed.createComponent(PortalAccountComponent);
    fixture.detectChanges();
    const view = fixture.componentInstance;
    expect(view.accountSaveResult).toBe('email_link_invalid');
    expect(view.resultIsError).toBeTrue();

    view.accountSettings = { ...view.accountSettings, email: 'x@y.cz' };
    ctx.replies['/tok/account'] = refuse(429, 'EMAIL_CHANGE_LIMIT');
    view.saveAccountSettings();
    expect(view.accountSaveResult).toBe('email_limit');
    fixture.destroy();
    discardPeriodicTasks();
  }));

  /**
   * @description The colour mode of the portal: two options at the end of My account; a click
   *   applies it at once and saves it for the account (the answer replaces the project); the
   *   active option is marked; a failed save puts the previous mode back with a note.
   * @input light; click Tmavý (API answers the account dark); click Světlý (API fails).
   * @output options appearance_light / appearance_dark; post {ui_theme: dark}, mode dark, account
   *   dark, aria-checked on Tmavý; post {ui_theme: light}, mode dark again, the error note.
   */
  it('lets the client choose the colour mode of the portal', fakeAsync(() => {
    const ctx = setUp();
    const theme = TestBed.inject(UiThemeService);
    theme.setTheme('portal', 'light');
    const fixture = TestBed.createComponent(PortalAccountComponent);
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const options = () => Array.from(el.querySelectorAll('.pp-theme-option')) as HTMLButtonElement[];
    expect(options().map(b => b.textContent!.trim())).toEqual(['appearance_light', 'appearance_dark']);

    ctx.replies['/tok/account'] = () => of({ ...testProject(), account: { ...testProject().account!, ui_theme: 'dark' as const } });
    options()[1].click();
    fixture.detectChanges();
    expect(ctx.post).toHaveBeenCalledWith('projects/public/tok/account', { ui_theme: 'dark' });
    expect(theme.theme('portal')()).toBe('dark');
    expect(ctx.session.project()!.account!.ui_theme).toBe('dark');
    expect(options()[1].getAttribute('aria-checked')).toBe('true');

    ctx.replies['/tok/account'] = failWith(500);
    options()[0].click();
    fixture.detectChanges();
    expect(ctx.post).toHaveBeenCalledWith('projects/public/tok/account', { ui_theme: 'light' });
    expect(theme.theme('portal')()).toBe('dark');
    expect(el.querySelector('.pp-account-theme .pp-file-error')!.textContent!.trim()).toBe('appearance_error');
    theme.setTheme('portal', 'light');
    fixture.destroy();
    discardPeriodicTasks();
  }));
});
