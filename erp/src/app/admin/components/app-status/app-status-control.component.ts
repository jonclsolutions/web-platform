/**
 * @file app-status-control.component.ts
 * @path src/app/admin/components/app-status/app-status-control.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Status of an application with its maintenance switch: a coloured dot with the state
 *   (switched on / errors / maintenance / admin only - AppStatusService.labelKeyOf) and, for a user
 *   with the switch permission and a known state, the button "Start maintenance" / "End
 *   maintenance" that opens the shared password dialog (target state, warning, password of the
 *   signed-in user; when starting it also the text of the maintenance page - only for an
 *   application whose page shows the saved text, `maintenance.showsMessage`). A success is confirmed
 *   by a short note beside the button (no extra dialog - the state changes in place). The same
 *   control in the header of every application dashboard and on the page Applications.
 * @usage `<app-status-control appId="web" />`; `[showState]="false"` = only the button (the
 *   page Applications shows the state itself); `[compact]="true"` = only the state, which is the
 *   switch itself for a user who may switch (a click opens the same dialog as the button - the
 *   header of a dashboard, beside its title).
 * @dependencies AppStatusService (state, texts, switch), AdminLocalizationService (section
 *   `app-status`, names of the applications in `admin-layout`), PasswordDialogService (the
 *   confirmation; a refusal of the API is announced by DataHandler).
 */

import { ChangeDetectionStrategy, Component, DestroyRef, Input, OnInit, inject, signal } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { PasswordDialogService } from '../../../core/services/password-dialog.service';
import { AppManifest, appById } from '../../../apps/apps.registry';
import { AppStatusService, AppTone, MAINTENANCE_MESSAGE_MAX } from './app-status.service';

@Component({
  selector: 'app-status-control',
  standalone: true,
  templateUrl: './app-status-control.component.html',
  styleUrl: './app-status-control.component.css',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AppStatusControlComponent implements OnInit {
  /** How long the note of a successful switch stays beside the button (ms). */
  static readonly NOTICE_MS = 6000;

  /** Id of the application. */
  @Input({ required: true }) appId!: string;
  /** Show the dot and the state text (false = only the switch button). */
  @Input() showState = true;
  /** Only the state; with the switch permission the state is the switch (no separate button). */
  @Input() compact = false;

  /** @description Name of the switch of the state for screen readers / the tooltip ("Zapnuto - Zapnout údržbu"). */
  get switchLabel(): string {
    return `${this.stateText} – ${this.active ? this.t('switch_off') : this.t('switch_on')}`;
  }

  readonly status = inject(AppStatusService);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly passwordDialog = inject(PasswordDialogService);
  private readonly destroyRef = inject(DestroyRef);

  /** Note of the last successful switch (announced by the live region, hidden after NOTICE_MS). */
  readonly notice = signal<string | null>(null);
  private noticeTimer?: ReturnType<typeof setTimeout>;

  ngOnInit(): void {
    this.status.load();
    this.destroyRef.onDestroy(() => clearTimeout(this.noticeTimer));
  }

  /** Manifest of the application. */
  get app(): AppManifest | undefined {
    return appById(this.appId);
  }

  /** Colour of the state (unknown while loading). */
  get tone(): AppTone {
    return this.status.toneOf(this.status.statusOf(this.appId));
  }

  /** Text of the state. */
  get stateText(): string {
    return this.t(this.status.labelKeyOf(this.status.statusOf(this.appId)));
  }

  /** The public part is switched on (only meaningful when the state is known). */
  get active(): boolean {
    return this.status.statusOf(this.appId)?.active !== false;
  }

  /**
   * The switch is offered: the user has its permission and the state is known (not loading, not
   * unreadable) - an unknown state must not offer "Start maintenance" by guess.
   */
  get canSwitch(): boolean {
    const st = this.status.statusOf(this.appId);
    return !!st && typeof st.active === 'boolean' && this.status.canSwitch(this.appId);
  }

  /** The control has something to show: a known state, or a switch. */
  get visible(): boolean {
    return !!this.app?.maintenance && (this.status.statusOf(this.appId) !== undefined || this.status.canSwitch(this.appId));
  }

  /**
   * @description Text of the section `app-status` with the application name filled in.
   * @param key Key in the section.
   */
  t(key: string): string {
    const name = this.app ? this.i18n.getValue(`admin-layout.${this.app.nameKey}`) : this.appId;
    return this.i18n.getValue(`app-status.${key}`).replace('{app}', name);
  }

  /**
   * @description Asks for the password to switch to the opposite state (shared password dialog;
   *   when starting the maintenance of an application whose page shows the saved text also for
   *   that text, prefilled with the saved one - empty = the translated default of the page) and
   *   saves the change; the API checks the password. A refusal (e.g. a wrong
   *   password) is announced by the API error dialog of DataHandler and the dialog stays open for
   *   another try. A success shows a short note beside the button.
   * @returns Promise - true = switched, false = cancelled.
   */
  async open(): Promise<boolean> {
    const app = this.app;
    if (!app || !this.canSwitch) return false;
    const targetActive = !this.active;
    const defaultMessage = this.t('default_message');
    const saved = this.status.statusOf(app.id)?.maintenance_message;
    const withText = !targetActive && !!app.maintenance?.showsMessage;
    const done = await this.passwordDialog.open({
      title: targetActive ? this.t('modal_title_on') : this.t('modal_title_off'),
      message: this.t('modal_intro'),
      highlight: targetActive ? this.t('modal_state_active') : this.t('modal_state_maintenance'),
      highlightTone: targetActive ? 'success' : 'warning',
      warning: targetActive ? this.t('modal_warning_on') : this.t('modal_warning_off'),
      note: withText ? {
        label: this.t('modal_message_label'),
        hint: this.t('modal_message_hint'),
        value: saved ?? '',
        maxLength: MAINTENANCE_MESSAGE_MAX,
      } : undefined,
      label: this.t('modal_password_label'),
      confirmLabel: targetActive ? this.t('switch_on') : this.t('switch_off'),
      submit: (password, note) => firstValueFrom(this.status.setActive(app, targetActive, password, defaultMessage, withText ? note : undefined))
        .then(() => null, () => ''),
    });
    if (done) {
      this.showNotice(targetActive ? this.t('success_active') : this.t('success_maintenance'));
    }
    return done;
  }

  /**
   * @description Shows the note of a successful switch for NOTICE_MS.
   * @param text Note.
   */
  private showNotice(text: string): void {
    clearTimeout(this.noticeTimer);
    this.notice.set(text);
    this.noticeTimer = setTimeout(() => this.notice.set(null), AppStatusControlComponent.NOTICE_MS);
  }
}
