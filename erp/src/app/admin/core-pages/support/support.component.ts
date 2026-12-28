/**
 * @file support.component.ts
 * @path src/app/admin/core-pages/support/support.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page Hlášení chyb (/admin/core/support, permission `core-support-manage`): the key of the
 *   button "Nahlásit chybu" of the account menu. The key is only stored - it is never shown again;
 *   "Vyzkoušet spojení" says whether the support accepts it and for which project.
 * @dependencies DataHandler (`core/support/settings`, `core/support/test`), SupportLinkService (shows /
 *   hides the item of the menu at once), ConfirmDialogService, AdminLocalizationService (section
 *   `support-settings`).
 */

import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { HttpErrorResponse } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { DataHandler } from '../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { ConfirmDialogService } from '../../../core/services/confirm-dialog.service';
import { PageHeaderComponent } from '../../components/page-header/page-header.component';
import { AdminDatePipe } from '../../shared-date/admin-date.pipe';
import { SupportLinkService } from './support-link.service';

/** A key as the support gives it (SupportLink::KEY_PATTERN of the API). */
export const SUPPORT_KEY_PATTERN = /^[a-z]{2,8}_[0-9a-f]{24}_[0-9a-f]{64}$/;

/** The settings - never the key itself. */
export interface SupportSettings {
  has_key: boolean;
  key_changed_at: string | null;
}

/** Result of the test. */
export interface SupportTest {
  result: 'ok' | 'refused' | 'unreachable' | 'no_key';
  project: string;
}

@Component({
  selector: 'app-support',
  standalone: true,
  imports: [FormsModule, PageHeaderComponent, AdminDatePipe],
  templateUrl: './support.component.html',
  styleUrls: ['../../shared-styles/welcome-links.css', '../../shared-styles/status.css', './support.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SupportComponent implements OnInit {
  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly link = inject(SupportLinkService);
  private readonly destroyRef = inject(DestroyRef);

  readonly settings = signal<SupportSettings | null>(null);
  readonly loadFailed = signal(false);
  readonly busy = signal(false);
  readonly key = signal('');
  /** Key of the message of the form (a wrong key / a failed save). */
  readonly error = signal<string | null>(null);
  readonly test = signal<SupportTest | null>(null);

  ngOnInit(): void {
    this.load();
  }

  /** @description Texts of the section `support-settings`. */
  get strings(): any {
    return this.i18n.getMergedSection('support-settings');
  }

  /** @description Loads the settings. */
  load(): void {
    this.loadFailed.set(false);
    this.dataHandler.getQuietly<SupportSettings>('core/support/settings').pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: settings => this.settings.set(settings),
      error: () => this.loadFailed.set(true),
    });
  }

  /** @description Stores the typed key and tries it at once. */
  save(): void {
    const key = this.key().trim();
    if (this.busy()) return;
    if (!SUPPORT_KEY_PATTERN.test(key)) return this.error.set('error_key');
    this.store(key, () => this.tryConnection());
  }

  /** @description Removes the key after a question - the item disappears from the menu. */
  async remove(): Promise<void> {
    if (this.busy() || !await this.confirm.open(this.strings.ask_remove_title, this.strings.ask_remove_text, { confirm: this.strings.ask_remove_confirm })) return;
    this.store(null);
  }

  /** @description Tries the stored key. */
  tryConnection(): void {
    if (this.busy()) return;
    this.busy.set(true);
    this.test.set(null);
    this.dataHandler.post<SupportTest>('core/support/test', {}).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: result => {
        this.busy.set(false);
        this.test.set(result);
      },
      error: () => this.busy.set(false),
    });
  }

  /**
   * @description Text of the result of the test.
   * @param test Result.
   */
  testText(test: SupportTest): string {
    return String(this.strings[`test_${test.result}`] ?? '').replace('{project}', test.project);
  }

  /**
   * @description Saves the key.
   * @param key The key, null = remove.
   * @param done What to do after it is saved.
   */
  private store(key: string | null, done?: () => void): void {
    this.busy.set(true);
    this.error.set(null);
    this.test.set(null);
    this.dataHandler.putQuietly<SupportSettings>('core/support/settings', { key }).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: settings => {
        this.busy.set(false);
        this.settings.set(settings);
        this.key.set('');
        this.link.load();
        done?.();
      },
      error: (error: HttpErrorResponse) => {
        this.busy.set(false);
        this.error.set(error.status === 422 ? 'error_key' : 'error_save');
      },
    });
  }
}
