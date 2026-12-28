/**
 * @file project-form.component.ts
 * @path src/app/apps/helpdesk/admin/project-form/project-form.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window of adding or editing a project of the Helpdesk: the name, the client, the
 *   kind, the domain (optional - an app has none), the people who may report and the internal note.
 *   Checked here by the rules of the API; a refused save is shown under the form. The contacts are
 *   sent as the whole list, an empty row is left out.
 * @dependencies DataHandler (`helpdesk/projects`), AdminLocalizationService (sections
 *   `helpdesk-project`, `helpdesk-projects`), AdminModalComponent, helpdesk.models.
 */

import { ChangeDetectionStrategy, Component, DestroyRef, ElementRef, OnInit, inject, input, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { HttpErrorResponse } from '@angular/common/http';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { AdminModalComponent } from '../../../../admin/components/admin-modal/admin-modal.component';
import { AdminIconComponent } from '../../../../admin/components/admin-icon/admin-icon.component';
import {
  CONTACTS_MAX, DOMAIN_PATTERN, EMAIL_PATTERN, HelpdeskProject, LINE_MAX, NOTE_MAX, PROJECT_TYPES, ProjectContact, ProjectType, asciiDomain,
} from '../helpdesk.models';

@Component({
  selector: 'app-helpdesk-project-form',
  standalone: true,
  imports: [FormsModule, AdminModalComponent, AdminIconComponent],
  templateUrl: './project-form.component.html',
  styleUrls: ['../../../../admin/shared-styles/modal.css', './project-form.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ProjectFormComponent implements OnInit {
  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly host = inject(ElementRef<HTMLElement>);
  private readonly confirm = inject(ConfirmDialogService);

  /** The project being edited; none = adding a new one. */
  readonly project = input<HelpdeskProject | null>(null);
  /** The saved project. */
  readonly saved = output<HelpdeskProject>();
  /** The window was closed without saving. */
  readonly closed = output<void>();

  readonly name = signal('');
  readonly client = signal('');
  readonly type = signal<ProjectType>('web');
  readonly domain = signal('');
  readonly note = signal('');
  readonly contacts = signal<ProjectContact[]>([]);
  readonly saving = signal(false);
  /** Message under the form (a check of the form or the answer of the API). */
  readonly error = signal<string | null>(null);

  readonly types = PROJECT_TYPES;
  readonly lineMax = LINE_MAX;
  readonly noteMax = NOTE_MAX;
  readonly contactsMax = CONTACTS_MAX;
  /** The values the window opened with. */
  private original = '';
  /** Id of the form (the submit button in the footer). */
  readonly formId = 'helpdesk-project-form';

  /** @description Fills the form with the project being edited. */
  ngOnInit(): void {
    const project = this.project();
    if (!project) {
      this.original = this.snapshot();
      return;
    }
    this.name.set(project.name);
    this.client.set(project.client);
    this.type.set(project.type);
    this.domain.set(project.domain ?? '');
    this.note.set(project.note ?? '');
    this.contacts.set((project.contacts ?? []).map(contact => ({ ...contact })));
    this.original = this.snapshot();
  }

  /** @description Texts of the section `helpdesk-project`. */
  get strings(): any {
    return this.i18n.getMergedSection('helpdesk-project');
  }

  /**
   * @description Name of a kind of a project.
   * @param type Kind.
   */
  typeLabel(type: ProjectType): string {
    return this.i18n.getValue(`helpdesk-projects.type_${type}`);
  }

  /** @description Adds an empty contact and moves to its name. */
  addContact(): void {
    if (this.contacts().length >= CONTACTS_MAX) return;
    this.contacts.update(list => [...list, { name: '', email: '' }]);
    this.focusLater('.hpf-contact:last-of-type input');
  }

  /**
   * @description Changes a value of a contact.
   * @param index Row.
   * @param patch The changed value.
   */
  setContact(index: number, patch: Partial<ProjectContact>): void {
    this.contacts.update(list => list.map((contact, i) => i === index ? { ...contact, ...patch } : contact));
  }

  /**
   * @description Removes a contact (the focus goes to the button of adding).
   * @param index Row.
   */
  removeContact(index: number): void {
    this.contacts.update(list => list.filter((_, i) => i !== index));
    this.focusLater('.hpf-add');
  }

  /**
   * @description Saves the form - adds a project (POST) or edits it (PUT).
   * @param event Submit event of the form.
   */
  submit(event?: Event): void {
    event?.preventDefault();
    if (this.saving()) return;
    const body = {
      name: this.name().trim(),
      client: this.client().trim(),
      type: this.type(),
      domain: asciiDomain(this.domain()) || null,
      note: this.note().trim() || null,
      contacts: this.contacts().map(c => ({ name: c.name.trim(), email: c.email.trim().toLowerCase() })).filter(c => c.name || c.email),
    };
    const problem = this.problemOf(body);
    if (problem) return this.error.set(problem);

    const editing = this.project();
    this.saving.set(true);
    this.error.set(null);
    const request = editing
      ? this.dataHandler.putQuietly<HelpdeskProject>(`helpdesk/projects/${editing.id}`, body)
      : this.dataHandler.postQuietly<HelpdeskProject>('helpdesk/projects', body);
    request.pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: project => {
        this.saving.set(false);
        this.saved.emit(project);
      },
      error: (error: HttpErrorResponse) => {
        this.saving.set(false);
        this.error.set(error.status === 422 ? (error.error?.error_code === 'PROJECT_LIMIT' ? this.strings.error_limit : this.strings.error_invalid) : this.strings.error_save);
      },
    });
  }

  /** @description Closes the window (not while saving); written values are thrown away only after a question. */
  async close(): Promise<void> {
    if (this.saving()) return;
    if (this.snapshot() !== this.original
      && !await this.confirm.open(this.strings.ask_discard_title, this.strings.ask_discard_text, { confirm: this.strings.ask_discard_confirm })) return;
    this.closed.emit();
  }

  /** @description The values as one text (a change of anything is seen). */
  private snapshot(): string {
    return JSON.stringify([this.name(), this.client(), this.type(), this.domain(), this.note(), this.contacts()]);
  }

  /**
   * @description Moves the focus after the page is drawn.
   * @param selector Element of the window.
   */
  private focusLater(selector: string): void {
    setTimeout(() => ((this.host.nativeElement.querySelector(selector) ?? document.querySelector(selector)) as HTMLElement | null)?.focus());
  }

  /**
   * @description The first problem of the values, null = none.
   * @param body Values to send.
   */
  private problemOf(body: { name: string; client: string; domain: string | null; contacts: ProjectContact[] }): string | null {
    if (!body.name) return this.strings.error_name;
    if (!body.client) return this.strings.error_client;
    if (body.domain && !DOMAIN_PATTERN.test(body.domain)) return this.strings.error_domain;
    if (body.contacts.some(contact => !contact.name || !EMAIL_PATTERN.test(contact.email))) return this.strings.error_contact;
    if (new Set(body.contacts.map(contact => contact.email)).size !== body.contacts.length) return this.strings.error_contact_twice;
    return null;
  }
}
