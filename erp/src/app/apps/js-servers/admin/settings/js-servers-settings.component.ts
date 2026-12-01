/**
 * @file js-servers-settings.component.ts
 * @path src/app/apps/js-servers/admin/settings/js-servers-settings.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page "Nastavení" of JS Servery (/admin/js-servers/settings, sysadmin only): the own
 *   choice of the e-mails about the servers (a server silent for 30 minutes, a new failing check,
 *   one e-mail per problem and one when it is gone - for the signed-in account only) and how
 *   their delivery goes: how many sysadmins get them, how many e-mails wait for the next run,
 *   when the last evaluation ran, the rules. A warning when the evaluation stopped (the last run
 *   older than STALE_MINUTES - the scheduler of the central installation does not run).
 * @note The page refreshes itself every minute while the browser tab is visible (quietly - a
 *   failed refresh keeps what is shown); a failed save puts the checkbox back (the error is shown
 *   by the data handler).
 * @dependencies DataHandler (`js-servers/settings`), AdminLocalizationService (section
 *   `js-servers`), PageHeaderComponent, AdminDatePipe, js-servers.models, admin/shared-styles/status.css.
 */

import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { filter, timer } from 'rxjs';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { AdminDatePipe } from '../../../../admin/shared-date/admin-date.pipe';
import { AlertSettings, ageText, minutesSince } from '../js-servers.models';

@Component({
  selector: 'app-js-servers-settings',
  standalone: true,
  imports: [PageHeaderComponent, AdminDatePipe],
  templateUrl: './js-servers-settings.component.html',
  styleUrls: ['../../../../admin/shared-styles/welcome-links.css', '../../../../admin/shared-styles/status.css', './js-servers-settings.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class JsServersSettingsComponent implements OnInit {
  /** Interval of the quiet refresh (ms). */
  static readonly POLL_INTERVAL_MS = 60_000;
  /** The evaluation counts as stopped when its last run is older than this (API GAP_MINUTES). */
  static readonly STALE_MINUTES = 15;

  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly destroyRef = inject(DestroyRef);

  /** The settings (null until the first answer). */
  readonly settings = signal<AlertSettings | null>(null);
  readonly loadFailed = signal(false);
  /** The choice is being saved. */
  readonly saving = signal(false);
  /** Current time (ms) - the age of the last run. */
  readonly now = signal(Date.now());

  /** Minutes since the last run (null = unknown). */
  readonly lastRunMinutes = computed(() => minutesSince(this.settings()?.last_run_at ?? null, this.now()));
  /** The evaluation does not run (no run known or the last one too old). */
  readonly stale = computed(() => {
    const minutes = this.lastRunMinutes();
    return this.settings() !== null && (minutes === null || minutes > JsServersSettingsComponent.STALE_MINUTES);
  });

  /** @description Loads the settings, refreshes them every minute while the tab is visible. */
  ngOnInit(): void {
    this.load();
    timer(JsServersSettingsComponent.POLL_INTERVAL_MS, JsServersSettingsComponent.POLL_INTERVAL_MS)
      .pipe(filter(() => !document.hidden), takeUntilDestroyed(this.destroyRef))
      .subscribe(() => this.load(true));
  }

  /**
   * @description Loads the settings.
   * @param quiet Refresh: a failure keeps what is shown.
   */
  load(quiet = false): void {
    if (!quiet) this.loadFailed.set(false);
    this.dataHandler.getQuietly<AlertSettings>('js-servers/settings')
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: settings => {
          this.now.set(Date.now());
          this.settings.set(settings);
          this.loadFailed.set(false);
        },
        error: () => {
          if (!quiet || this.settings() === null) this.loadFailed.set(true);
        },
      });
  }

  /**
   * @description Switches the e-mails on / off for the own account; a failed save puts the
   *   checkbox back.
   * @param event Change of the checkbox.
   */
  onToggle(event: Event): void {
    const input = event.target as HTMLInputElement;
    const current = this.settings();
    if (current === null || this.saving()) {
      input.checked = !!current?.email;
      return;
    }
    this.saving.set(true);
    this.dataHandler.put<AlertSettings>('js-servers/settings', { email: input.checked })
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: settings => {
          this.now.set(Date.now());
          this.settings.set(settings);
          this.saving.set(false);
        },
        error: () => {
          input.checked = current.email;
          this.saving.set(false);
        },
      });
  }

  // ── texts ───────────────────────────────────────────────────────────────────

  /** @description Texts of the section `js-servers`. */
  get strings(): any {
    return this.i18n.getMergedSection('js-servers');
  }

  /**
   * @description The age of the last run ("před 3 min"), '' when unknown.
   */
  lastRunAge(): string {
    const minutes = this.lastRunMinutes();
    if (minutes === null) return '';
    const age = ageText(minutes);
    return this.fill(age.key, age.values);
  }

  /**
   * @description A text with its placeholders filled.
   * @param key Key inside `js-servers`.
   * @param values Values of the placeholders.
   */
  fill(key: string, values: Record<string, string | number>): string {
    return Object.entries(values).reduce((text, [name, value]) => text.split(`{${name}}`).join(String(value)), this.text(key) ?? '');
  }

  /**
   * @description One text of the section, null when it has none.
   * @param key Key inside `js-servers`.
   */
  text(key: string): string | null {
    const value = this.i18n.getValue(`js-servers.${key}`);
    return value && value !== 'Cannot load text' ? value : null;
  }
}
