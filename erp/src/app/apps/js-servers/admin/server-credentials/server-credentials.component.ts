/**
 * @file server-credentials.component.ts
 * @path src/app/apps/js-servers/admin/server-credentials/server-credentials.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window showing the key of a server ONCE (after adding it or making a new key) with
 *   the way to connect the server: 1. copy the command and run it on the own computer (not on the
 *   server) - deploy.sh report-to waits for the lines; 2. copy the three STATUS_REPORT_* lines and
 *   paste them there; 3. Enter and Ctrl+D - the script writes .env, restarts the containers and
 *   sends the first report. The command first, so copying the lines does not replace it in the
 *   clipboard. A short note says it can be done by hand. The key is never shown again - the window
 *   says so (a lost key = make a new one).
 * @note The key lives only in this window (an input of the parent, dropped when it closes); it is
 *   never stored in the browser.
 * @note Closed by "Hotovo"; Escape or ✕ first ask in the footer (a closed window = a new key with
 *   the password): back to the key, or close without it - a second Escape / ✕ closes too.
 * @dependencies AdminLocalizationService (section `js-servers`), AdminModalComponent,
 *   admin/shared-styles/modal.css.
 */

import { ChangeDetectionStrategy, Component, computed, inject, input, output, signal } from '@angular/core';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AdminModalComponent } from '../../../../admin/components/admin-modal/admin-modal.component';
import { ServerWithCredentials, reportToCommand } from '../js-servers.models';

@Component({
  selector: 'app-js-server-credentials',
  standalone: true,
  imports: [AdminModalComponent],
  templateUrl: './server-credentials.component.html',
  styleUrls: ['../../../../admin/shared-styles/modal.css', './server-credentials.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ServerCredentialsComponent {
  private readonly i18n = inject(AdminLocalizationService);

  /** The server and its key. */
  readonly result = input.required<ServerWithCredentials>();
  /** The window was closed. */
  readonly closed = output<void>();

  /** What was copied last and whether the browser allowed it (null = nothing yet). */
  readonly copied = signal<{ what: 'command' | 'env'; ok: boolean } | null>(null);

  /** Escape / ✕ was pressed: the footer asks whether to close without the key. */
  readonly askingToClose = signal(false);
  /** The command of the server (run on the own computer). */
  readonly command = computed(() => reportToCommand(this.result().server.domain));

  /** @description Texts of the section `js-servers`. */
  get strings(): any {
    return this.i18n.getMergedSection('js-servers');
  }

  /**
   * @description Escape or ✕: the first time asks (see the class note), the second time closes.
   */
  requestClose(): void {
    if (this.askingToClose()) {
      this.closed.emit();
      return;
    }
    this.askingToClose.set(true);
  }

  /**
   * @description Copies the command or the `.env` lines to the clipboard.
   * @param what 'command' or 'env'.
   */
  async copy(what: 'command' | 'env'): Promise<void> {
    try {
      await navigator.clipboard.writeText(what === 'command' ? this.command() : this.result().credentials.env);
      this.copied.set({ what, ok: true });
    } catch {
      this.copied.set({ what, ok: false });
    }
  }
}
