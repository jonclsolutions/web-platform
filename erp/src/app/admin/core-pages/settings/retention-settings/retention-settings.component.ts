/**
 * @file retention-settings.component.ts
 * @path src/app/admin/core-pages/settings/retention-settings/retention-settings.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "Data retention" tab of the legal documents page (core/edit-legal; until 2026-11 a
 * tab of the core settings; GDPR Art. 5(1)(e) storage limitation, VT-10): the retention period of every kind of personal data (job applications, inquiries,
 * leads, web orders, projects, cookie consents), the result of the last clean-up and an
 * immediate run of the clean-up that otherwise runs every night (`retention:purge`).
 * @note The period runs from the last change of a record; "off" keeps the records until they are
 * deleted by hand (a kind of data that failed is reported, the others are still cleaned). Editing and running need `core-legal-config-update`, otherwise the values are
 * read-only. A destructive run is always confirmed first.
 * @note The security monitoring keeps its records for its own period (Security monitoring →
 * Overview); an account that sees it gets a link there.
 * @note Audit logs (2026-11-30, LG-01 / LG-05): at least 365 days, never off. A shorter period
 * deletes their history - only a sysadmin or an account with `core-logs-delete` gets the shorter
 * choices, the save first shows how many log rows go (GET impact) and the API asks for the
 * password; the immediate clean-up names the log rows it deletes and asks for the password too
 * (the step-up prompt of app.config.ts).
 * @dependencies
 * - DataHandler: `core/retention_settings` (GET / PUT), `…/impact` (GET) and `…/purge` (POST).
 * - ResourceCacheService: the settings are kept 3 min (switching tabs / pages makes no request);
 *   a save and a clean-up drop them.
 * - AdminLocalizationService: texts of the section `retention-settings`; a language switch
 *   re-renders the tab (OnPush).
 * - RouterLink, AuthService: the link to the retention of the security monitoring (sysadmin /
 *   `core-security-view`).
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, OnInit, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { DatePipe } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { StickyBarDirective } from '../../../../shared/directives/sticky-bar.directive';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { ResourceCacheService } from '../../../../core/services/resource-cache.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { AuthService } from '../../../../core/auth/auth.service';
import { RouterLink } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { AdminDatePipe } from '../../../shared-date/admin-date.pipe';

/** @description One retention setting of the API (core_retention_settings). */
export interface RetentionSetting {
  data_key: string;
  /** Period in days; null = automatic deletion off. */
  retention_days: number | null;
  last_run_at: string | null;
  last_deleted_count: number | null;
}

/** @description Answer of the immediate clean-up. */
interface PurgeResult {
  deleted: Record<string, number | null>;
  /** Kinds of data whose clean-up failed (details in the server log); the others were cleaned. */
  failed?: string[];
  settings: RetentionSetting[];
}

/** @description Periods offered in the select (days); null = off. A custom value of the API is added. */
export const RETENTION_OPTIONS: (number | null)[] = [null, 30, 90, 180, 365, 730, 1095, 1825, 3650];

/** @description Kind of data of the audit logs (core + applications). */
export const AUDIT_LOGS_KEY = 'audit_logs';

/** @description Shortest period of the audit logs (CoreRetentionSetting::AUDIT_LOGS_MIN_DAYS of the API). */
export const AUDIT_LOGS_MIN_DAYS = 365;

/** @description What a period of the audit logs deletes now (GET core/retention_settings/impact). */
interface AuditLogImpact {
  retention_days: number | null;
  deleted_count: number;
}

/** Key of the cached settings (ResourceCacheService, default 3 min) - dropped after a save / clean-up. */
export const RETENTION_CACHE_KEY = 'core:retention_settings';

@Component({
  selector: 'app-retention-settings',
  standalone: true,
  imports: [AdminDatePipe, FormsModule, DatePipe, StickyBarDirective, RouterLink],
  templateUrl: './retention-settings.component.html',
  styleUrl: './retention-settings.component.css',
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class RetentionSettingsComponent implements OnInit {
  private dataHandler = inject(DataHandler);
  private resourceCache = inject(ResourceCacheService);
  private i18n = inject(AdminLocalizationService);
  private alert = inject(AlertDialogService);
  private confirm = inject(ConfirmDialogService);
  private permissions = inject(PermissionService);
  private cd = inject(ChangeDetectorRef);

  settings: RetentionSetting[] = [];
  loading = true;
  loadError = false;
  saving = false;
  purging = false;

  /** Whether the user may change the periods and run the clean-up. */
  readonly canEdit = this.permissions.hasPermission('core-legal-config-update');
  /** The account sees the security monitoring - the link to its own retention is offered. */
  readonly canViewSecurity = inject(AuthService).getUserRole() === 'sysadmin' || this.permissions.hasPermission('core-security-view');
  /** The account may shorten the period of the audit logs (it deletes their history). */
  readonly canDeleteLogs = inject(AuthService).getUserRole() === 'sysadmin' || this.permissions.hasPermission('core-logs-delete');

  /** The stored periods by kind of data - a lower choice shortens the period. */
  private stored: Record<string, number | null> = {};

  constructor() {
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => this.cd.markForCheck());
  }

  /** @description Translated text of the section `retention-settings`. */
  t(key: string): string {
    return this.i18n.getValue(`retention-settings.${key}`);
  }

  ngOnInit(): void {
    this.load();
  }

  /** @description Loads the settings. */
  load(): void {
    this.loading = true;
    this.loadError = false;
    this.cd.markForCheck();
    this.resourceCache.get(RETENTION_CACHE_KEY, () => this.dataHandler.get<RetentionSetting[]>('core/retention_settings')).subscribe({
      next: (rows) => { this.settings = this.copy(rows); this.loading = false; this.cd.markForCheck(); },
      error: () => { this.loading = false; this.loadError = true; this.cd.markForCheck(); }
    });
  }

  /**
   * @description Periods of the select of one setting - the standard ones plus its own value
   * when the API holds another one.
   * @param setting Setting of the row.
   * @returns Days (null = off).
   */
  optionsFor(setting: RetentionSetting): (number | null)[] {
    const custom = setting.retention_days;
    const all = RETENTION_OPTIONS.includes(custom)
      ? RETENTION_OPTIONS
      : [null, ...[...RETENTION_OPTIONS.filter((d): d is number => d !== null), custom as number].sort((x, y) => x - y)];
    if (setting.data_key !== AUDIT_LOGS_KEY) return all;
    // The audit logs: at least a year, never off; shorter than stored only with core-logs-delete.
    const stored = this.stored[AUDIT_LOGS_KEY];
    const floor = !this.canDeleteLogs && typeof stored === 'number' ? Math.max(stored, AUDIT_LOGS_MIN_DAYS) : AUDIT_LOGS_MIN_DAYS;
    return all.filter((d): d is number => d !== null && (d >= floor || d === custom));
  }

  /** @description Whether the period of the audit logs cannot be shortened by this account (hint). */
  isLogsLocked(setting: RetentionSetting): boolean {
    return setting.data_key === AUDIT_LOGS_KEY && this.canEdit && !this.canDeleteLogs;
  }

  /**
   * @description Readable period: "off", a translated standard period or "{n} days".
   * @param days Days (null = off).
   * @returns Text of the option.
   */
  periodLabel(days: number | null): string {
    if (days === null) return this.t('option_off');
    return RETENTION_OPTIONS.includes(days) ? this.t(`option_${days}`) : this.t('option_days').replace('{n}', String(days));
  }

  /**
   * @description Stores all periods. A shorter period of the audit logs first says how many log
   *   rows go and saves only after the confirmation (the API then asks for the password).
   */
  async save(): Promise<void> {
    if (this.saving || !this.canEdit) return;
    const logs = this.settings.find(row => row.data_key === AUDIT_LOGS_KEY);
    const storedLogs = this.stored[AUDIT_LOGS_KEY];
    if (logs && typeof logs.retention_days === 'number' && typeof storedLogs === 'number' && logs.retention_days < storedLogs) {
      const impact = await this.loadLogImpact(logs.retention_days);
      if (impact === null) return;
      const confirmed = await this.confirm.open(
        this.t('logs_shorten_title'),
        this.t('logs_shorten_message').replace('{count}', this.count(impact.deleted_count)).replace('{days}', String(logs.retention_days)),
        { confirm: this.t('logs_shorten_confirm') }
      );
      if (!confirmed) return;
    }
    this.saving = true;
    this.cd.markForCheck();
    const payload = { settings: this.settings.map(s => ({ data_key: s.data_key, retention_days: s.retention_days })) };
    this.dataHandler.put<RetentionSetting[]>('core/retention_settings', payload).subscribe({
      next: (rows) => {
        this.resourceCache.invalidate(RETENTION_CACHE_KEY);
        this.settings = this.copy(rows);
        this.saving = false;
        this.alert.open(this.t('saved_title'), this.t('saved_message'), 'success');
        this.cd.markForCheck();
      },
      error: () => { this.saving = false; this.cd.markForCheck(); }
    });
  }

  /**
   * @description Runs the clean-up at once with the STORED periods (unsaved edits are not used),
   * after a confirmation; shows how many records were deleted.
   */
  async purgeNow(): Promise<void> {
    if (this.purging || !this.canEdit) return;
    // How many log rows go now (by the stored period) - named in the confirmation.
    const impact = await this.loadLogImpact(null);
    const logsNote = impact && impact.deleted_count > 0
      ? ' ' + this.t('purge_confirm_logs').replace('{count}', this.count(impact.deleted_count)).replace('{days}', String(impact.retention_days ?? ''))
      : '';
    const confirmed = await this.confirm.open(this.t('purge_confirm_title'), this.t('purge_confirm_message') + logsNote);
    if (!confirmed) return;

    this.purging = true;
    this.cd.markForCheck();
    this.dataHandler.post<PurgeResult>('core/retention_settings/purge', {}).subscribe({
      next: (res) => {
        // The rows carry the time of the last clean-up.
        this.resourceCache.invalidate(RETENTION_CACHE_KEY);
        this.purging = false;
        this.settings = this.copy(res?.settings ?? this.settings);
        const total = Object.values(res?.deleted ?? {}).reduce<number>((sum, n) => sum + (n ?? 0), 0);
        const failed = Array.isArray(res?.failed) ? res.failed : [];
        if (failed.length) {
          // Some kinds failed: say which (label of the row, else the key) - the rest was cleaned.
          const names = failed.map(key => this.keyLabel(key)).join(', ');
          this.alert.open(this.t('purge_failed_title'),
            this.t('purge_failed_message').replace('{keys}', names).replace('{count}', String(total)), 'warning');
        } else {
          this.alert.open(this.t('purge_done_title'), this.t('purge_done_message').replace('{count}', String(total)), 'success');
        }
        this.cd.markForCheck();
      },
      error: () => { this.purging = false; this.cd.markForCheck(); }
    });
  }

  /**
   * @description How many log rows a period of the audit logs would delete now.
   * @param days The period, null = the stored one.
   * @returns The impact, null when it could not be loaded (the data handler shows the error).
   */
  private async loadLogImpact(days: number | null): Promise<AuditLogImpact | null> {
    const query = days === null ? '' : `?retention_days=${days}`;
    try {
      return await firstValueFrom(this.dataHandler.get<AuditLogImpact>(`core/retention_settings/impact${query}`));
    } catch {
      return null;
    }
  }

  /**
   * @description A number with the thousands separator of the admin language.
   * @param value Number.
   */
  private count(value: number): string {
    try {
      return new Intl.NumberFormat(this.i18n.getDateLocale()).format(value);
    } catch {
      return String(value);
    }
  }

  /** @description Label of a kind of data; the key itself when it has no label (e.g. portal sessions). */
  private keyLabel(key: string): string {
    const label = this.t(`key_${key}`);
    return label && label !== `retention-settings.key_${key}` ? label : key;
  }

  /** @description Copies the rows, so the form edits never change the API answer. */
  private copy(rows: RetentionSetting[] | null | undefined): RetentionSetting[] {
    const copied = (rows ?? []).map(r => ({ ...r }));
    // Every answer of the API is the stored state.
    this.stored = Object.fromEntries(copied.map(row => [row.data_key, row.retention_days]));
    return copied;
  }
}
