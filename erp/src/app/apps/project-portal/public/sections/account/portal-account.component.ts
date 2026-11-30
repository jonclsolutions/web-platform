/**
 * @file portal-account.component.ts
 * @path src/app/apps/project-portal/public/sections/account/portal-account.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description My account of the project portal (/projects/:token/account): the account data
 *   (managed by the supplier) and the client's own settings - e-mail, language of the e-mails and
 *   the e-mail notifications (all off by default; they need an e-mail). The form starts from the
 *   saved settings every time the section opens and after a refresh of the portal.
 * @note Audit of the public part (2026-11, VP-09): a NEW e-mail is not used before it is
 *   confirmed - the server keeps it waiting and sends a code + link to it; this page then shows the
 *   waiting address with the code field, "send again" and "cancel the change". The link of the
 *   e-mail is handled by the session resolver, which opens this page with `?email=confirmed|invalid`.
 * @note Appearance (2026-11-30): the client chooses the colour mode of the portal (light / dark)
 *   for its account - it applies at once and is saved right away (`ui_theme`), a failed save puts
 *   the previous mode back. Only the colours change.
 * @dependencies PortalSessionService (provided by PortalLayoutComponent), ActivatedRoute, Router,
 *   UiThemeService (the colour mode of the portal)
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, OnDestroy, OnInit, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { Observable, Subject, finalize, takeUntil } from 'rxjs';
import { PortalSessionService } from '../../portal-session.service';
import { PORTAL_NOTIFICATIONS, PortalAccountSettings, PublicProject } from '../../portal.models';
import { portalTexts } from '../../portal-ui';
import { UI_THEMES, UiTheme, UiThemeService } from '../../../../../core/services/ui-theme.service';

@Component({
  selector: 'app-portal-account',
  standalone: true,
  imports: [FormsModule],
  templateUrl: './portal-account.component.html',
  styleUrls: ['../portal-section.css', './portal-account.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PortalAccountComponent implements OnInit, OnDestroy {
  readonly session = inject(PortalSessionService);
  private readonly cdr = inject(ChangeDetectorRef);
  private readonly destroy$ = new Subject<void>();
  readonly t = portalTexts();
  private readonly uiTheme = inject(UiThemeService);

  /** Colour modes offered (light, dark). */
  readonly themes = UI_THEMES;
  /** The mode is being saved. */
  themeSaving = false;
  /** The last save of the mode failed (the previous mode is back). */
  themeError = false;

  /** Kinds of notifications offered. */
  readonly notificationKinds = PORTAL_NOTIFICATIONS;
  /** Draft of the settings (filled from the account when the section opens). */
  accountSettings: PortalAccountSettings = PortalAccountComponent.settingsOf(undefined);
  accountSaving = false;
  /** Result of the last save / e-mail action (a key of the texts `account_result_*`), null = none. */
  accountSaveResult: AccountResult | null = null;
  /** Code of the confirmation e-mail typed by the client. */
  emailCode = '';
  /** An action of the waiting e-mail is running. */
  emailBusy = false;

  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);

  /**
   * @description Settings draft of an account (empty e-mail, Czech, all notifications off when unknown).
   * @param account Account of the API.
   */
  static settingsOf(account: PublicProject['account']): PortalAccountSettings {
    return {
      email: account?.email ?? '',
      language: account?.language ?? 'cz',
      notify_replies: !!account?.notify_replies,
      notify_checkpoint_status: !!account?.notify_checkpoint_status,
      notify_checkpoint_dates: !!account?.notify_checkpoint_dates,
      notify_updates: !!account?.notify_updates,
      notify_approvals: !!account?.notify_approvals,
    };
  }

  ngOnInit(): void {
    this.resetAccountSettings();
    // Refresh / another signed-in account: the form shows the settings of the account signed in now.
    this.session.refreshed$.pipe(takeUntil(this.destroy$)).subscribe(() => this.resetAccountSettings());
    // Result of the confirmation link of the e-mail (session resolver) - shown once.
    const linkResult = this.route.snapshot.queryParamMap.get('email');
    if (linkResult === 'confirmed' || linkResult === 'invalid') {
      this.accountSaveResult = linkResult === 'confirmed' ? 'email_confirmed' : 'email_link_invalid';
      this.router.navigate([], { relativeTo: this.route, queryParams: { email: null }, queryParamsHandling: 'merge', replaceUrl: true });
    }
  }

  /** @description Text of the last result (the older keys of the notifications, else `account_result_*`). */
  get resultText(): string {
    const legacy: Partial<Record<AccountResult, string>> = { saved: 'notifications_saved', error: 'notifications_save_failed', email_required: 'notifications_need_email' };
    const result = this.accountSaveResult;
    return result ? this.t(legacy[result] ?? 'account_result_' + result).replace('{email}', this.pendingEmail ?? '') : '';
  }

  /**
   * @description The last result belongs to the waiting e-mail and is shown in its card (next to
   *   the code field - not at the end of the page, which a phone would not show).
   */
  get resultInPendingCard(): boolean {
    const result = this.accountSaveResult;
    return !!this.pendingEmail && !!result && result.startsWith('email_') && result !== 'email_required';
  }

  /** @description The last result is an error (red, role alert). */
  get resultIsError(): boolean {
    return ['error', 'email_required', 'email_code_invalid', 'email_link_invalid', 'email_limit', 'email_send_failed'].includes(this.accountSaveResult ?? '');
  }

  /** @description The typed code has its 6 digits (spaces ignored) - the confirm button is enabled. */
  get emailCodeReady(): boolean {
    return this.emailCode.replace(/\s/g, '').length >= 6;
  }

  /** @description New address waiting for its confirmation (null = none). */
  get pendingEmail(): string | null {
    return this.session.project()?.account?.pending_email ?? null;
  }

  /** @description Colour mode of the portal of this account. */
  get theme(): UiTheme {
    return this.uiTheme.theme('portal')();
  }

  /**
   * @description Switches the colour mode: shown at once and saved for the account (every browser
   *   it signs in from); a failed save puts the previous mode back with a note.
   * @param mode light | dark.
   */
  setTheme(mode: UiTheme): void {
    if (mode === this.theme || this.themeSaving || !this.session.active) return;
    const previous = this.theme;
    this.uiTheme.setTheme('portal', mode);
    this.themeSaving = true;
    this.themeError = false;
    this.cdr.markForCheck();
    this.session.post<PublicProject>(this.session.path('account'), { ui_theme: mode })
      .pipe(finalize(() => { this.themeSaving = false; this.cdr.markForCheck(); }), takeUntil(this.destroy$))
      .subscribe({
        next: (project) => { if (project) this.session.project.set(project); },
        error: () => {
          this.uiTheme.setTheme('portal', previous);
          this.themeError = true;
        },
      });
  }

  ngOnDestroy(): void {
    this.destroy$.next();
    this.destroy$.complete();
  }

  /** @description Puts the saved settings of the account into the form. */
  resetAccountSettings(): void {
    this.accountSettings = PortalAccountComponent.settingsOf(this.session.project()?.account);
    this.accountSaveResult = null;
    this.cdr.markForCheck();
  }

  /** @description The form differs from the saved settings. */
  get accountSettingsDirty(): boolean {
    return JSON.stringify(this.accountSettings) !== JSON.stringify(PortalAccountComponent.settingsOf(this.session.project()?.account));
  }

  /** @description Notifications need an e-mail - clearing it turns them all off in the form. */
  onAccountEmailChange(): void {
    if (!this.accountSettings.email.trim()) {
      for (const kind of PORTAL_NOTIFICATIONS) this.accountSettings[kind] = false;
    }
    this.accountSaveResult = null;
  }

  /**
   * @description Saves the own settings; the answer (project with the account) replaces the
   *   loaded one. A notification without an e-mail is refused already here.
   */
  saveAccountSettings(): void {
    if (!this.session.active || this.accountSaving || !this.accountSettingsDirty) return;
    const settings = { ...this.accountSettings, email: this.accountSettings.email.trim() };
    if (!settings.email && !this.pendingEmail && PORTAL_NOTIFICATIONS.some(kind => settings[kind])) {
      this.accountSaveResult = 'email_required';
      this.cdr.markForCheck();
      return;
    }
    this.accountSaving = true;
    this.accountSaveResult = null;
    this.cdr.markForCheck();
    this.session.post<PublicProject>(this.session.path('account'), settings)
      .pipe(finalize(() => { this.accountSaving = false; this.cdr.markForCheck(); }), takeUntil(this.destroy$))
      .subscribe({
        next: (project) => {
          if (project) this.session.project.set(project);
          this.accountSettings = PortalAccountComponent.settingsOf(this.session.project()?.account);
          // A new address waits for its confirmation - the e-mail went to it (VP-09).
          const waiting = project?.account?.pending_email;
          this.accountSaveResult = waiting && settings.email && waiting.toLowerCase() === settings.email.toLowerCase() ? 'email_sent' : 'saved';
          this.emailCode = '';
        },
        error: (err) => { this.accountSaveResult = PortalAccountComponent.emailError(err) ?? 'error'; },
      });
  }

  /** @description Confirms the waiting address with the code from the e-mail. */
  confirmEmail(): void {
    const code = this.emailCode.replace(/\s/g, '');
    if (!this.pendingEmail || this.emailBusy || !this.emailCodeReady) return;
    this.runEmailAction(this.session.post<PublicProject>(this.session.path('account/email/confirm'), { code }), (project) => {
      if (project) this.session.project.set(project);
      this.resetAccountSettings();
      this.accountSaveResult = 'email_confirmed';
    }, (err) => (err?.error?.error_code === 'EMAIL_CODE_INVALID' ? 'email_code_invalid' : PortalAccountComponent.emailError(err) ?? 'error'));
  }

  /** @description Sends a new code + link to the waiting address. */
  resendEmail(): void {
    if (!this.pendingEmail || this.emailBusy) return;
    this.runEmailAction(this.session.post<unknown>(this.session.path('account/email/resend'), {}), () => {
      this.accountSaveResult = 'email_sent';
    }, (err) => PortalAccountComponent.emailError(err) ?? 'error');
  }

  /** @description Drops the waiting address - the address in use stays. */
  cancelEmailChange(): void {
    if (!this.pendingEmail || this.emailBusy) return;
    this.runEmailAction(this.session.post<PublicProject>(this.session.path('account/email/cancel'), {}), (project) => {
      if (project) this.session.project.set(project);
      this.resetAccountSettings();
      this.accountSaveResult = 'email_change_cancelled';
    }, () => 'error');
  }

  /**
   * @description Runs one action of the waiting e-mail with the busy state and its result.
   * @param request The request.
   * @param done Success handler.
   * @param failed Error → result key.
   */
  private runEmailAction<T>(request: Observable<T>, done: (value: T) => void, failed: (err: any) => AccountResult): void {
    this.emailBusy = true;
    this.accountSaveResult = null;
    this.cdr.markForCheck();
    request.pipe(finalize(() => { this.emailBusy = false; this.cdr.markForCheck(); }), takeUntil(this.destroy$)).subscribe({
      next: (value) => { this.emailCode = ''; done(value); },
      error: (err) => { this.accountSaveResult = failed(err); },
    });
  }

  /**
   * @description Result key of a refusal of the e-mail change (limit, e-mail not sent), else null.
   * @param err Error of the request.
   */
  static emailError(err: any): AccountResult | null {
    const code = err?.error?.error_code;
    if (code === 'EMAIL_CHANGE_LIMIT' || err?.status === 429) return 'email_limit';
    if (code === 'EMAIL_SEND_FAILED') return 'email_send_failed';
    return null;
  }
}

/** @description Results of "My account" - keys of the texts `account_result_<key>`. */
export type AccountResult = 'saved' | 'error' | 'email_required' | 'email_sent' | 'email_confirmed' | 'email_code_invalid'
  | 'email_link_invalid' | 'email_limit' | 'email_send_failed' | 'email_change_cancelled';
