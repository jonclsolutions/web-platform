/**
 * @file booking-settings.component.ts
 * @path src/app/apps/booking/admin/settings/booking-settings.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page "Nastavení rezervací" (/admin/booking/settings, permission
 *   `booking-settings-view`) in two tabs:
 *   - Obecné (default): the pause of all reservations (the public pages stay, the forms take
 *     nothing - with a message for the visitors in every language of the reservations: a language
 *     bar like the other texts of the admin) and the place of the maintenance switch;
 *   - Texty e-mailů (`?tab=emails`): the e-mails to the visitors (confirmation and cancellation)
 *     per language - the shared e-mail editor of the admin (the same as the order e-mails); the
 *     tab has a dot while texts are missing (Czech or an active language: orange, a language being
 *     prepared: grey). `?email-template=<lang>` (the window Jazyky) opens the editor in a language.
 *   Both tabs stay in the page (only hidden), so unsaved edits survive a switch; a tab with
 *   unsaved edits has a dot. The browser titles of the public pages are on the page Texty
 *   rezervací (with the other texts of the public pages).
 * @dependencies DataHandler (booking/settings GET / PUT, languages/booking),
 *   ConfirmDialogService / AlertDialogService, EmailTemplateEditorComponent,
 *   EmailTemplateStatusService, PageHeaderComponent, RowButtonBuilderComponent, PermissionService,
 *   ResourceCacheService, Router / ActivatedRoute (the tab in the address).
 * @note Pause ≠ maintenance: in the maintenance the public pages are not shown at all (switch on
 *   the core page Applications / the dashboard, with the password).
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, HostListener, OnInit, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { ResourceCacheService } from '../../../../core/services/resource-cache.service';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { RowButtonBuilderComponent } from '../../../../admin/components/builders/row-button-builder/row-button-builder.component';
import { RowButton, RowButtonItems, RowButtonLanguage, languageRowButtons } from '../../../../admin/components/builders/row-button-builder/row-button';
import { EmailTemplateEditorComponent, EmailTemplateRow } from '../../../../admin/components/email-template-editor/email-template-editor.component';
import { EMAIL_TEMPLATE_QUERY, EmailTemplateStatusService } from '../../../../admin/components/email-template-editor/email-template-status';
import { filledTexts, languagesOf, trimText } from '../booking.models';

/** Tabs of the page: the general settings (default, no parameter) and the texts of the e-mails. */
export type BookingSettingsTab = 'general' | 'emails';

/** The pause of the API (booking/settings). */
export interface BookingPause {
  is_accepting: boolean;
  /** The message per language (an empty language = the default text of the public pages). */
  pause_message_i18n?: Record<string, string>;
}

/** Attention kind of the texts of the e-mails missing (BookingNotificationSource of the API). */
export const BOOKING_EMAIL_KIND = 'booking_email_missing';

/** The primary language. */
const PRIMARY_LANG = 'cz';

/** Languages while the languages of the reservations cannot be loaded. */
const FALLBACK_LANGUAGES: RowButtonLanguage[] = [{ code: PRIMARY_LANG, name: 'Čeština', active: true }];

@Component({
  selector: 'app-booking-settings',
  standalone: true,
  imports: [FormsModule, RouterLink, PageHeaderComponent, RowButtonBuilderComponent, EmailTemplateEditorComponent],
  templateUrl: './booking-settings.component.html',
  styleUrl: './booking-settings.component.css',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class BookingSettingsComponent implements OnInit {
  /** i18n section of the page (also the texts of the e-mail editor: `email_tpl_*`). */
  readonly section = 'booking-settings';

  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly alert = inject(AlertDialogService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly permissions = inject(PermissionService);
  private readonly resourceCache = inject(ResourceCacheService);
  private readonly emailStatus = inject(EmailTemplateStatusService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly destroyRef = inject(DestroyRef);

  /** The open tab (from the address). */
  tab: BookingSettingsTab = 'general';
  private readonly tabButtons = new RowButtonItems();

  /** The stored pause (null while loading). */
  stored: Required<BookingPause> | null = null;
  /** The form of the pause. */
  accepting = true;
  /** The message of the pause per language. */
  pauseTexts: Record<string, string> = {};
  saving = false;

  /** Languages of the reservations (the language bar of the message). */
  languages: RowButtonLanguage[] = FALLBACK_LANGUAGES;
  /** Language of the edited message. */
  lang = PRIMARY_LANG;
  readonly primaryLang = PRIMARY_LANG;
  private readonly langButtons = new RowButtonItems();

  /** The e-mail editor is open (in `emailLang`, null = Czech). */
  showEmailEditor = false;
  emailLang: string | null = null;
  /** Rows of the summary of the e-mail with the samples of the preview and the cancellation texts. */
  emailRows: EmailTemplateRow[] = [];

  /** The user may change the settings. */
  get canUpdate(): boolean { return this.permissions.hasPermission('booking-settings-update'); }
  /** The maintenance switch (core Applications page). */
  get canMaintain(): boolean { return this.permissions.hasPermission('booking-set-maintenance-mode'); }

  /** Unsaved pause or message. */
  get pauseDirty(): boolean {
    return !!this.stored && (this.accepting !== this.stored.is_accepting
      || JSON.stringify(filledTexts(this.pauseTexts)) !== JSON.stringify(filledTexts(this.stored.pause_message_i18n)));
  }

  /** Colour of the dot of the e-mails (orange / grey / none) - the same as the menu. */
  get emailTone(): 'attention' | 'preparing' | null {
    return this.emailStatus.toneOf(BOOKING_EMAIL_KIND);
  }

  /**
   * @description Text of the page section.
   * @param key Key in `booking-settings`.
   */
  t(key: string): string {
    return this.i18n.getValue(`${this.section}.${key}`);
  }

  /**
   * @description Tabs Obecné / Texty e-mailů; a dot = unsaved edits (Obecné) or texts of the
   *   e-mails missing (Texty e-mailů) - the same array while nothing changes.
   */
  get tabItems(): RowButton[] {
    return this.tabButtons.update([
      { value: 'general', label: this.t('tab_general'), icon: 'settings', dot: this.pauseDirty },
      { value: 'emails', label: this.t('tab_emails'), icon: 'mail', dot: !!this.emailTone },
    ]);
  }

  /** @description The language bar of the message: flag, code, a dot where the message is missing. */
  get langItems(): RowButton[] {
    return this.langButtons.update(languageRowButtons(this.languages, {
      inactiveTitle: this.i18n.getValue('shared.inactive_language_title'),
      count: code => (this.isPauseMissing(code) ? 1 : 0),
      title: code => (this.isPauseMissing(code) ? this.t('pause_missing_title') : ''),
    }));
  }

  /**
   * @description Opens a tab through the address (Back returns to the previous tab); the general
   *   tab has no parameter.
   * @param tab Tab to open.
   */
  switchTab(tab: string): void {
    if (tab === this.tab) return;
    this.router.navigate([], {
      relativeTo: this.route,
      queryParams: { tab: tab === 'emails' ? 'emails' : null },
      queryParamsHandling: 'merge',
    });
  }

  /**
   * @description Switches the language of the edited message.
   * @param code Language code.
   */
  switchLang(code: string): void {
    this.lang = code;
    this.cd.markForCheck();
  }

  /**
   * @description Whether the message is missing in a language (written in another one).
   * @param code Language code.
   */
  isPauseMissing(code: string = this.lang): boolean {
    const filled = filledTexts(this.pauseTexts);
    return !filled[code] && Object.keys(filled).length > 0;
  }

  /** @description Placeholder of the message: the Czech text in another language, otherwise an example. */
  get pausePlaceholder(): string {
    return (this.lang !== PRIMARY_LANG ? trimText(this.pauseTexts[PRIMARY_LANG]) : '') || this.t('field_pause_message_placeholder');
  }

  ngOnInit(): void {
    this.route.queryParamMap.pipe(takeUntilDestroyed(this.destroyRef)).subscribe(params => {
      this.tab = params.get('tab') === 'emails' ? 'emails' : 'general';
      this.cd.markForCheck();
    });
    this.loadLanguages();
    this.dataHandler.get<BookingPause>('booking/settings').subscribe({
      next: settings => this.apply(settings),
      error: () => { /* shown by the data handler */ },
    });
    this.openEmailEditorOfUrl();
  }

  /** @description Loads the languages of the reservations (a failure keeps Czech only). */
  private loadLanguages(): void {
    this.resourceCache.get('booking:languages', () => this.dataHandler.getQuietly<RowButtonLanguage[]>('languages/booking'), 60_000).subscribe({
      next: languages => {
        this.languages = languagesOf(languages, FALLBACK_LANGUAGES);
        this.cd.markForCheck();
      },
      error: () => { /* Czech only */ },
    });
  }

  /**
   * @description Puts the stored pause into the form.
   * @param pause The pause of the API.
   */
  private apply(pause: BookingPause | null): void {
    this.stored = { is_accepting: pause?.is_accepting !== false, pause_message_i18n: { ...(pause?.pause_message_i18n ?? {}) } };
    this.accepting = this.stored.is_accepting;
    this.pauseTexts = { ...this.stored.pause_message_i18n };
    this.cd.markForCheck();
  }

  /**
   * @description Saves the pause with its message; switching the reservations off asks first.
   */
  async savePause(): Promise<void> {
    if (!this.canUpdate || !this.pauseDirty || this.saving) return;
    if (!this.accepting && this.stored?.is_accepting && !(await this.confirm.open(this.t('pause_title'), this.t('pause_message_confirm'), {
      confirm: this.t('pause_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) return;
    this.saving = true;
    this.cd.markForCheck();
    this.dataHandler.put<BookingPause>('booking/settings', {
      is_accepting: this.accepting, pause_message_i18n: filledTexts(this.pauseTexts),
    }).subscribe({
      next: pause => {
        this.saving = false;
        this.apply(pause);
        this.emailStatus.refresh();
        this.alert.open(this.i18n.getValue('shared.success'), this.t(pause?.is_accepting === false ? 'paused_done' : 'saved_done'), 'success');
      },
      error: () => {
        this.saving = false;
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description Opens the e-mail editor with the rows of the summary (sample values of the
   *   preview - never sent or stored) and the texts of the cancellation (edited here, not in the
   *   preview).
   */
  openEmailEditor(): void {
    this.emailRows = [
      { key: 'label_event', sample: this.t('email_tpl_preview_event') },
      { key: 'label_when', sample: this.t('email_tpl_preview_when') },
      { key: 'label_location', sample: this.t('email_tpl_preview_location') },
      { key: 'label_persons', sample: '2' },
      { key: 'cancel_button', sample: '', section: 'email_tpl_section_cancel_link' },
      { key: 'cancel_deadline', sample: '' },
      { key: 'cancel_anytime', sample: '', preview: false },
      { key: 'cancel_subject', sample: '', preview: false, section: 'email_tpl_section_cancelled' },
      { key: 'cancel_title', sample: '', preview: false },
      { key: 'cancel_intro_client', sample: '', preview: false, multiline: true },
      { key: 'cancel_outro_client', sample: '', preview: false, multiline: true },
      { key: 'cancel_intro_admin', sample: '', preview: false, multiline: true },
      { key: 'cancel_outro_admin', sample: '', preview: false, multiline: true },
      { key: 'cancel_reason', sample: '', preview: false },
    ];
    this.showEmailEditor = true;
    this.cd.markForCheck();
  }

  /** @description Closes the e-mail editor (and asks again whether texts are missing). */
  closeEmailEditor(): void {
    this.showEmailEditor = false;
    this.emailLang = null;
    this.emailStatus.refresh();
    this.cd.markForCheck();
  }

  /**
   * @description `?email-template=<lang>` (a missing e-mail of a language clicked in the window
   *   Jazyky): opens the editor in that language - with the permission to edit it - and removes the
   *   parameter from the address (a reload does not open it again).
   */
  private openEmailEditorOfUrl(): void {
    const lang = this.route.snapshot?.queryParamMap?.get(EMAIL_TEMPLATE_QUERY);
    if (!lang) return;
    this.router.navigate([], { relativeTo: this.route, queryParams: { [EMAIL_TEMPLATE_QUERY]: null }, queryParamsHandling: 'merge', replaceUrl: true });
    if (!this.canUpdate) return;
    this.emailLang = lang;
    this.openEmailEditor();
  }

  /**
   * @description Asks the browser to confirm leaving the page with unsaved changes.
   * @param event The beforeunload event.
   */
  @HostListener('window:beforeunload', ['$event'])
  onBeforeUnload(event: BeforeUnloadEvent): void {
    if (this.pauseDirty) event.preventDefault();
  }

}
