/**
 * @file server-credentials.component.ts
 * @path src/app/apps/js-servers/admin/server-credentials/server-credentials.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window showing the key of a server ONCE (after adding it or making a new key): the
 *   three lines for the `.env` of the server with a copy button, where they go and what follows
 *   (restart of the containers, the first report within 10 minutes). The key is never shown again -
 *   the window says so and closing it is the end of it (a lost key = make a new one).
 * @note The key lives only in this window (an input of the parent, dropped when it closes); it is
 *   never stored in the browser.
 * @dependencies AdminLocalizationService (section `js-servers`), AdminModalComponent,
 *   admin/shared-styles/modal.css.
 */

import { ChangeDetectionStrategy, Component, inject, input, output, signal } from '@angular/core';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AdminModalComponent } from '../../../../admin/components/admin-modal/admin-modal.component';
import { ServerWithCredentials } from '../js-servers.models';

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

  /** null = not copied yet; true copied; false the browser refused (copy by hand). */
  readonly copied = signal<boolean | null>(null);

  /** @description Texts of the section `js-servers`. */
  get strings(): any {
    return this.i18n.getMergedSection('js-servers');
  }

  /** @description Copies the `.env` lines to the clipboard. */
  async copy(): Promise<void> {
    try {
      await navigator.clipboard.writeText(this.result().credentials.env);
      this.copied.set(true);
    } catch {
      this.copied.set(false);
    }
  }
}
