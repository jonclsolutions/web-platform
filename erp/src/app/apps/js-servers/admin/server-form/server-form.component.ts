/**
 * @file server-form.component.ts
 * @path src/app/apps/js-servers/admin/server-form/server-form.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window of adding or editing a server of JS Servery: the name of the client /
 *   installation, its domain and the own note of the administrators (issue #89 - optional, an
 *   empty one is sent as null and clears the stored one). The domain is checked here by the same rule as the API (a host
 *   name only - no https://, port or path) and lower-cased, a domain with diacritics turned into
 *   its ASCII form (asciiDomain - pekárna.cz → xn--pekrna-rta.cz); an answer 422 of the API (the domain
 *   is already registered, the limit of servers) is shown under the form. Adding answers the new
 *   server with its key (`saved` gives it on - the page shows the key once).
 * @dependencies DataHandler (`js-servers/servers`), AdminLocalizationService (section `js-servers`),
 *   AdminModalComponent, js-servers.models, admin/shared-styles/modal.css.
 */

import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, inject, input, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { HttpErrorResponse } from '@angular/common/http';
import { Observable } from 'rxjs';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AdminModalComponent } from '../../../../admin/components/admin-modal/admin-modal.component';
import { DOMAIN_PATTERN, asciiDomain, JsServer, ServerWithCredentials } from '../js-servers.models';

/** Longest name (the API: 120). */
export const NAME_MAX = 120;

/** Most characters of the note (API ServerRequest::NOTE_MAX). */
export const NOTE_MAX = 1000;

@Component({
  selector: 'app-js-server-form',
  standalone: true,
  imports: [FormsModule, AdminModalComponent],
  templateUrl: './server-form.component.html',
  styleUrls: ['../../../../admin/shared-styles/modal.css', './server-form.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ServerFormComponent implements OnInit {
  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly destroyRef = inject(DestroyRef);

  /** The server being edited; none = adding a new one. */
  readonly server = input<JsServer | null>(null);
  /** Added: the server with its key; edited: the server. */
  readonly saved = output<ServerWithCredentials | JsServer>();
  /** The window was closed without saving. */
  readonly closed = output<void>();

  readonly name = signal('');
  readonly domain = signal('');
  readonly note = signal('');
  readonly saving = signal(false);
  /** Message under the form (a check of the form or the answer of the API). */
  readonly error = signal<string | null>(null);
  readonly nameMax = NAME_MAX;
  readonly noteMax = NOTE_MAX;
  /** Id of the form (the submit button in the footer). */
  readonly formId = 'js-server-form';

  /** @description Fills the form with the server being edited. */
  ngOnInit(): void {
    const server = this.server();
    if (server) {
      this.name.set(server.name);
      this.domain.set(server.domain);
      this.note.set(server.note ?? '');
    }
  }

  /** @description Texts of the section `js-servers`. */
  get strings(): any {
    return this.i18n.getMergedSection('js-servers');
  }

  /**
   * @description Saves the form - adds a server (POST) or edits it (PUT).
   * @param event Submit event of the form.
   */
  submit(event?: Event): void {
    event?.preventDefault();
    if (this.saving()) return;
    const name = this.name().trim();
    const domain = asciiDomain(this.domain());
    // an empty note is null - the stored one is cleared
    const note = this.note().trim() || null;
    if (!name) return this.error.set(this.strings.error_name_required);
    if (!DOMAIN_PATTERN.test(domain)) return this.error.set(this.strings.error_domain_invalid);

    const editing = this.server();
    this.saving.set(true);
    this.error.set(null);
    const request: Observable<ServerWithCredentials | JsServer> = editing
      ? this.dataHandler.putQuietly<JsServer>(`js-servers/servers/${editing.id}`, { name, domain, note })
      : this.dataHandler.postQuietly<ServerWithCredentials>('js-servers/servers', { name, domain, note });
    request.pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: result => {
        this.saving.set(false);
        this.saved.emit(result);
      },
      error: (error: HttpErrorResponse) => {
        this.saving.set(false);
        this.error.set(this.messageOf(error));
      },
    });
  }

  /** @description Closes the window (not while saving). */
  close(): void {
    if (!this.saving()) this.closed.emit();
  }

  /**
   * @description Text of a refused save.
   * @param error Error of the API.
   */
  private messageOf(error: HttpErrorResponse): string {
    if (error.status === 422 && error.error?.error_code === 'SERVER_LIMIT') return this.strings.error_limit;
    if (error.status === 422 && error.error?.errors?.domain) return this.strings.error_domain_taken;
    if (error.status === 422 && error.error?.errors?.name) return this.strings.error_name_invalid;
    if (error.status === 422 && error.error?.errors?.note) return this.strings.error_note_invalid;
    return this.strings.error_save;
  }
}
