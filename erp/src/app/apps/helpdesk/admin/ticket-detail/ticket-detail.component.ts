/**
 * @file ticket-detail.component.ts
 * @path src/app/apps/helpdesk/admin/ticket-detail/ticket-detail.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Detail of a report (/admin/helpdesk/tickets/:id): what the client wrote with the
 *   attachments, the answers and the internal notes, the form of an answer / a note, and the side
 *   card - the state, the priority, who reports and about what. Resolving asks first (the client gets
 *   an e-mail). A written text is not lost by leaving the page without a question.
 * @note An account that only reads sees neither the form nor the selects; deletion has its own
 *   permission and asks for the own password (the interceptor of the admin).
 * @dependencies DataHandler (`helpdesk/tickets/{id}…`), AdminLocalizationService (sections
 *   `helpdesk-ticket`, `helpdesk-tickets`), PermissionService, ConfirmDialogService,
 *   MultiFileUploadComponent, UploadRulesService, unsavedTextsGuard (LeaveConfirmable).
 */

import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { HttpErrorResponse } from '@angular/common/http';
import { NgTemplateOutlet } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Observable } from 'rxjs';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { GenericTableService } from '../../../../core/services/generic-table.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { AdminIconComponent } from '../../../../admin/components/admin-icon/admin-icon.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { LeaveConfirmable } from '../../../../admin/components/translation-editor/unsaved-texts.guard';
import { AdminDatePipe } from '../../../../admin/shared-date/admin-date.pipe';
import { MultiFileUploadComponent, MultiFileUploadTexts } from '../../../../shared/components/multi-file-upload/multi-file-upload.component';
import { UploadRulesService } from '../../../../shared/services/upload-rules.service';
import { Button } from '../../../../shared/interfaces/button';
import { HelpdeskTicket, MESSAGE_MAX, TICKET_PRIORITIES, TICKET_STATUSES, TicketPriority, TicketStatus } from '../helpdesk.models';

@Component({
  selector: 'app-helpdesk-ticket-detail',
  standalone: true,
  imports: [NgTemplateOutlet, FormsModule, RouterLink, PageHeaderComponent, AdminIconComponent, ActionMenuBuilderComponent, AdminDatePipe, MultiFileUploadComponent],
  templateUrl: './ticket-detail.component.html',
  styleUrls: ['../../../../admin/shared-styles/welcome-links.css', '../../../../admin/shared-styles/status.css', './ticket-detail.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class TicketDetailComponent implements OnInit, LeaveConfirmable {
  private readonly dataHandler = inject(DataHandler);
  private readonly table = inject(GenericTableService);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly permissions = inject(PermissionService);
  private readonly router = inject(Router);
  private readonly destroyRef = inject(DestroyRef);

  /** Id of the report (route). */
  readonly id = String(inject(ActivatedRoute).snapshot.paramMap.get('id'));
  readonly ticket = signal<HelpdeskTicket | null>(null);
  /** The report does not exist (404). */
  readonly notFound = signal(false);
  readonly loadFailed = signal(false);
  /** A request is running. */
  readonly busy = signal(false);

  /** The form: an internal note, or an answer to the client. */
  readonly internal = signal(false);
  readonly body = signal('');
  /** State after sending an answer ('' = as it is). */
  readonly nextStatus = signal<TicketStatus | ''>('');
  /** The form of the files is drawn again after sending (it keeps its files itself). */
  readonly filesShown = signal(true);
  private files: File[] = [];

  readonly rules = toSignal(inject(UploadRulesService).rules('helpdesk_ticket'), { initialValue: null });
  readonly statuses = TICKET_STATUSES;
  readonly priorities = TICKET_PRIORITIES;
  readonly bodyMax = MESSAGE_MAX;

  ngOnInit(): void {
    this.load();
  }

  /** @description Loads the report. */
  load(): void {
    this.dataHandler.getQuietly<HelpdeskTicket>(`helpdesk/tickets/${this.id}`).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: ticket => {
        this.ticket.set(ticket);
        this.loadFailed.set(false);
      },
      error: (error: HttpErrorResponse) => (error.status === 404 ? this.notFound : this.loadFailed).set(true),
    });
  }

  /** Whether the user handles the reports. */
  get canManage(): boolean {
    return this.permissions.hasPermission('helpdesk-tickets-manage');
  }

  /** @description Items of the "⋯" menu (none without the permission). */
  get actions(): Button[] {
    return this.permissions.hasPermission('helpdesk-tickets-delete') ? [{ action: 'delete', label: this.strings.action_delete, class: 'danger' }] : [];
  }

  /**
   * @description An item of the "⋯" menu.
   * @param action delete (anything else is ignored).
   */
  async onAction(action: string): Promise<void> {
    if (action !== 'delete' || this.busy() || !await this.asks('delete')) return;
    this.run(this.dataHandler.delete(`helpdesk/tickets/${this.id}`), () => {
      this.body.set('');
      this.files = [];
      this.router.navigate(['/admin/helpdesk/tickets']);
    });
  }

  /**
   * @description Changes the state; resolving asks first. A refused change puts the select back.
   * @param status The state.
   * @param select The select.
   */
  async setStatus(status: TicketStatus, select?: HTMLSelectElement): Promise<void> {
    const ticket = this.ticket();
    if (!ticket || status === ticket.status) return;
    if (this.busy() || (status === 'resolved' && !await this.asks('resolve'))) {
      if (select) select.value = ticket.status;
      return;
    }
    this.save({ status }, select, ticket.status);
  }

  /**
   * @description Changes the priority.
   * @param priority The priority.
   * @param select The select.
   */
  setPriority(priority: TicketPriority, select?: HTMLSelectElement): void {
    const ticket = this.ticket();
    if (ticket && !this.busy()) this.save({ priority }, select, ticket.priority);
  }

  /** @description Keeps the chosen files. */
  onFiles(files: File[]): void {
    this.files = files;
  }

  /** @description Sends the answer / saves the note. */
  send(): void {
    const body = this.body().trim();
    if (!body || this.busy()) return;
    const form = new FormData();
    form.append('body', body);
    form.append('is_internal', this.internal() ? '1' : '0');
    if (!this.internal() && this.nextStatus()) form.append('status', this.nextStatus());
    this.files.forEach(file => form.append('attachments[]', file));
    this.run(this.dataHandler.upload<HelpdeskTicket>(`helpdesk/tickets/${this.id}/messages`, form), ticket => {
      this.ticket.set(ticket);
      this.body.set('');
      this.nextStatus.set('');
      this.files = [];
      this.filesShown.set(false);
      setTimeout(() => this.filesShown.set(true));
    });
  }

  /** @description Leaving with a written text or chosen files asks first. */
  confirmLeave(): boolean | Promise<boolean> {
    return !this.body().trim() && !this.files.length ? true : this.asks('discard');
  }

  /** @description Texts of the section `helpdesk-ticket`. */
  get strings(): any {
    return this.i18n.getMergedSection('helpdesk-ticket');
  }

  /**
   * @description Name of a value (state, kind, impact, priority).
   * @param key Key in `helpdesk-tickets`.
   */
  label(key: string): string {
    return this.i18n.getValue(`helpdesk-tickets.${key}`);
  }

  /** @description Line under the number: the project and the client. */
  get subtitle(): string {
    const ticket = this.ticket();
    return ticket?.project_name ? [ticket.project_name, ticket.client].filter(Boolean).join(' · ') : this.label('general');
  }

  /** @description Texts of the uploader (shared by the admin forms). */
  get uploaderTexts(): Partial<MultiFileUploadTexts> {
    const text = (key: string) => this.i18n.getValue(`file-upload.${key}`);
    return {
      limitsHint: this.strings.files_limits, dropzoneLabel: text('dropzone_label'), errorMaxFiles: text('error_max_files'), errorFileTooLarge: text('error_file_too_large'),
      errorTotalSizeExceeded: text('error_total_size_exceeded'), totalLabel: text('total_label'), totalNewSuffix: text('total_new_suffix'), errorFileType: text('error_file_type'),
      allowedTypesHint: text('allowed_types_hint'),
    };
  }

  /**
   * @description Saves the state / the priority.
   * @param change The change.
   * @param select The select (put back on a failure).
   * @param previous Its previous value.
   */
  private save(change: { status?: TicketStatus; priority?: TicketPriority }, select: HTMLSelectElement | undefined, previous: string): void {
    this.run(this.dataHandler.put<HelpdeskTicket>(`helpdesk/tickets/${this.id}`, change), ticket => this.ticket.set(ticket), () => {
      if (select) select.value = previous;
    });
  }

  /**
   * @description Asks before an action (texts `ask_<what>_title` / `_text` / `_confirm`).
   * @param what Action.
   */
  private asks(what: string): Promise<boolean> {
    return this.confirm.open(this.strings[`ask_${what}_title`], this.strings[`ask_${what}_text`], { confirm: this.strings[`ask_${what}_confirm`] });
  }

  /**
   * @description Runs a request (a failure is shown by the data handler); the list drops its cache.
   * @param request Request.
   * @param done What to do with its answer.
   * @param failed What to do after a failure.
   */
  private run<T>(request: Observable<T>, done: (answer: T) => void, failed?: () => void): void {
    this.busy.set(true);
    request.pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: answer => {
        this.busy.set(false);
        this.table.invalidateEndpoint('helpdesk/tickets');
        done(answer);
      },
      error: () => {
        this.busy.set(false);
        failed?.();
      },
    });
  }
}
