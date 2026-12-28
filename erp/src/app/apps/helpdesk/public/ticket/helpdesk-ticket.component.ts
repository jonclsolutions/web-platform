/**
 * @file helpdesk-ticket.component.ts
 * @path src/app/apps/helpdesk/public/ticket/helpdesk-ticket.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One report of the client: its state, what he wrote, the answers and the form of his
 *   answer (with attachments). An answer to a resolved report opens it again - the form says so.
 * @dependencies HelpdeskPublicService, MultiFileUploadComponent, UploadRulesService.
 */

import { ChangeDetectionStrategy, Component, OnInit, inject, input, output, signal } from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { toSignal } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { MultiFileUploadComponent, MultiFileUploadTexts } from '../../../../shared/components/multi-file-upload/multi-file-upload.component';
import { UploadRulesService } from '../../../../shared/services/upload-rules.service';
import { DESCRIPTION_MAX, HelpdeskPublicService, PublicTicket, formatMoment, helpdeskErrorKey, uploaderTexts } from '../helpdesk-public.service';

@Component({
  selector: 'app-helpdesk-ticket',
  standalone: true,
  imports: [NgTemplateOutlet, FormsModule, MultiFileUploadComponent],
  templateUrl: './helpdesk-ticket.component.html',
  styleUrls: ['../helpdesk-theme.css', '../helpdesk-status.css', './helpdesk-ticket.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class HelpdeskTicketComponent implements OnInit {
  private readonly helpdesk = inject(HelpdeskPublicService);

  /** Number of the report. */
  readonly number = input.required<string>();
  /** Texts `tickets`, `report` and `errors` of the module. */
  readonly texts = input<Record<string, string> | null>(null);
  readonly reportTexts = input<Record<string, any> | null>(null);
  readonly errorTexts = input<Record<string, string> | null>(null);
  /** Translation code of the language. */
  readonly lang = input('cz');
  /** Written answer (kept by the page - leaving it asks first). */
  readonly written = output<string>();
  /** The entry ended meanwhile. */
  readonly expired = output<void>();

  readonly ticket = signal<PublicTicket | null>(null);
  /** Key of the reason the report is not shown (`errors`). */
  readonly loadError = signal<string | null>(null);
  readonly body = signal('');
  readonly sending = signal(false);
  /** Key of the refusal of the answer. */
  readonly errorKey = signal<string | null>(null);
  readonly sent = signal(false);
  /** The form of the files is drawn again after sending (it keeps its files itself). */
  readonly filesShown = signal(true);
  readonly rules = toSignal(inject(UploadRulesService).rules('helpdesk_ticket'), { initialValue: null });
  readonly bodyMax = DESCRIPTION_MAX;
  private files: File[] = [];

  ngOnInit(): void {
    this.load();
  }

  /** @description Loads the report. */
  load(): void {
    this.loadError.set(null);
    this.helpdesk.ticket(this.number()).subscribe({
      next: ticket => this.ticket.set(ticket),
      error: err => err?.status === 401 ? this.expired.emit() : this.loadError.set(err?.status === 404 ? 'ticket' : 'load'),
    });
  }

  /**
   * @description The written answer.
   * @param text Text.
   */
  write(text: string): void {
    this.body.set(text);
    this.sent.set(false);
    this.errorKey.set(null);
    this.written.emit(text);
  }

  /** @description Keeps the chosen files. */
  onFiles(files: File[]): void {
    this.files = files;
  }

  /** @description Sends the answer. */
  submit(): void {
    if (this.sending()) return;
    const body = this.body().trim();
    if (!body) return this.errorKey.set('answer');
    this.sending.set(true);
    this.errorKey.set(null);
    this.helpdesk.answer(this.number(), body, this.files).subscribe({
      next: ticket => {
        this.sending.set(false);
        this.ticket.set(ticket);
        this.write('');
        this.sent.set(true);
        this.files = [];
        this.filesShown.set(false);
        setTimeout(() => this.filesShown.set(true));
      },
      error: err => {
        this.sending.set(false);
        this.errorKey.set(helpdeskErrorKey(err));
      },
    });
  }

  /**
   * @description A date in the language of the page.
   * @param value ISO time.
   */
  when(value: string): string {
    return formatMoment(value, this.lang());
  }

  /** @description Texts of the uploader. */
  get uploaderTexts(): Partial<MultiFileUploadTexts> {
    return uploaderTexts(this.reportTexts()?.['uploader']);
  }
}
