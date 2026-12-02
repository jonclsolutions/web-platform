/**
 * @file status-checks.component.ts
 * @path src/app/admin/components/status-checks/status-checks.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The results of one run of the system checks: one compact row per check, problems
 *   first - the state badge, the name, the sentence of the result and the limits of the check
 *   (muted). Shared by Core → Stav systému and the servers of JS Servery (a report of a server is
 *   a run of its system status). The checks that do not apply (`skip`) are no rows - one muted
 *   line under the list names them ("Netýká se: …"); the downloaded report keeps them all.
 * @note Only states, codes and safe values come in; the texts are built from the section
 *   `system-status` of the admin i18n (check_*, result_*, limit_*, status_*) - a check unknown to
 *   this version (a newer server) falls back to its key and "Výsledek: {code}".
 * @dependencies AdminLocalizationService, system-status.models (sortChecks, checkLabel, resultText,
 *   limitText), admin/shared-styles/status.css.
 */

import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { CheckStatus, SystemCheckResult, checkLabel, limitText, resultText, sortChecks } from '../../core-pages/system-status/system-status.models';

/** Fallback of the i18n service for a missing text. */
const MISSING_TEXT = 'Cannot load text';

@Component({
  selector: 'app-status-checks',
  standalone: true,
  templateUrl: './status-checks.component.html',
  styleUrls: ['../../shared-styles/status.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class StatusChecksComponent {
  private readonly i18n = inject(AdminLocalizationService);

  /** Results of the run. */
  readonly checks = input.required<readonly SystemCheckResult[]>();
  /** Limits of the checks (settings.thresholds of the API); none = no limit lines. */
  readonly thresholds = input<Record<string, number> | null>(null);

  /** The results that apply, problems first. */
  readonly sorted = computed(() => sortChecks(this.checks()).filter(check => check.status !== 'skip'));
  /** Names of the checks that do not apply - one line under the list ('' = none). */
  readonly skipped = computed(() => this.checks().filter(check => check.status === 'skip').map(check => this.label(check.key)).join(', '));

  /**
   * @description Name of a check.
   * @param key Key of the check.
   */
  label(key: string): string {
    return checkLabel(key, k => this.text(k));
  }

  /**
   * @description Sentence of a result.
   * @param check Result.
   */
  result(check: SystemCheckResult): string {
    return resultText(check, k => this.text(k), this.i18n.getDateLocale());
  }

  /**
   * @description Limits of a check (null without limits or without thresholds).
   * @param key Key of the check.
   */
  limit(key: string): string | null {
    const thresholds = this.thresholds();
    return thresholds ? limitText(key, thresholds, k => this.text(k), this.i18n.getDateLocale()) : null;
  }

  /**
   * @description Name of a state.
   * @param status State of a check.
   */
  statusLabel(status: CheckStatus): string {
    return this.text(`status_${status}`) ?? status;
  }

  /**
   * @description One text of the section `system-status`, null when it has none.
   * @param key Key inside the section.
   */
  private text(key: string): string | null {
    const value = this.i18n.getValue(`system-status.${key}`);
    return value && value !== MISSING_TEXT ? value : null;
  }
}
