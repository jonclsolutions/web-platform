/**
 * @file helpdesk-report.component.ts
 * @path src/app/apps/helpdesk/public/report/helpdesk-report.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The form of a report: what it is, how much it hinders the work (an error or something
 *   that does not match), the description, where and when, the version, the name and the attachments.
 *   Every missing value is shown at its field. What the browser adds is told before sending.
 * @note The values are an object of the page (`draft`), so they stay when the entry ends meanwhile.
 * @dependencies HelpdeskPublicService, MultiFileUploadComponent, UploadRulesService.
 */

import { ChangeDetectionStrategy, Component, ElementRef, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { toSignal } from '@angular/core/rxjs-interop';
import { MultiFileUploadComponent, MultiFileUploadTexts } from '../../../../shared/components/multi-file-upload/multi-file-upload.component';
import { UploadRulesService } from '../../../../shared/services/upload-rules.service';
import {
  DESCRIPTION_MAX, DESCRIPTION_MIN, HelpdeskEntry, HelpdeskPublicService, IMPACTS, ReportDraft, TICKET_TYPES, TYPES_WITH_IMPACT, TicketType, helpdeskErrorKey, uploaderTexts,
} from '../helpdesk-public.service';

/** Fields that may miss a value. */
export type ReportField = 'project' | 'type' | 'impact' | 'description' | 'name';

@Component({
  selector: 'app-helpdesk-report',
  standalone: true,
  imports: [FormsModule, RouterLink, MultiFileUploadComponent],
  templateUrl: './helpdesk-report.component.html',
  styleUrls: ['../helpdesk-theme.css', './helpdesk-report.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class HelpdeskReportComponent {
  private readonly helpdesk = inject(HelpdeskPublicService);
  private readonly host = inject(ElementRef<HTMLElement>);

  /** Who is in. */
  readonly entry = input.required<HelpdeskEntry>();
  /** Values of the form (an object of the page). */
  readonly draft = input.required<ReportDraft>();
  /** Texts `report` and `errors` of the module. */
  readonly texts = input<Record<string, any> | null>(null);
  readonly errorTexts = input<Record<string, string> | null>(null);
  /** Sent - the number of the report. */
  readonly sent = output<string>();
  /** The entry ended meanwhile. */
  readonly expired = output<void>();
  /** Another code or address. */
  readonly leave = output<void>();

  readonly rules = toSignal(inject(UploadRulesService).rules('helpdesk_ticket'), { initialValue: null });
  readonly types = TICKET_TYPES;
  readonly impacts = IMPACTS;
  readonly descriptionMax = DESCRIPTION_MAX;
  readonly sending = signal(false);
  /** Fields without a value. */
  readonly missing = signal<ReadonlySet<ReportField>>(new Set());
  /** Key of the refusal (`errors`). */
  readonly errorKey = signal<string | null>(null);
  private files: File[] = [];

  /** Whether the kind asks for the impact. */
  get asksImpact(): boolean {
    const type = this.draft().type;
    return type !== null && TYPES_WITH_IMPACT.includes(type);
  }

  /**
   * @description Sets a value and clears the message of its field.
   * @param field Field.
   * @param value Value.
   */
  set<K extends keyof ReportDraft>(field: K, value: ReportDraft[K]): void {
    this.draft()[field] = value;
    if (this.missing().has(field as ReportField)) {
      this.missing.update(fields => new Set([...fields].filter(name => name !== field)));
    }
  }

  /**
   * @description The kind of the report (an idea or a question has no impact).
   * @param type Kind.
   */
  setType(type: TicketType): void {
    this.set('type', type);
    if (!this.asksImpact) this.set('impact', null);
  }

  /** @description Keeps the chosen files. */
  onFiles(files: File[]): void {
    this.files = files;
  }

  /** @description Checks the values and sends the report. */
  submit(): void {
    if (this.sending()) return;
    const draft = this.draft();
    const missing = new Set<ReportField>();
    if (draft.project === null) missing.add('project');
    if (!draft.type) missing.add('type');
    if (this.asksImpact && !draft.impact) missing.add('impact');
    if (draft.description.trim().length < DESCRIPTION_MIN) missing.add('description');
    if (!draft.name.trim()) missing.add('name');
    this.missing.set(missing);
    this.errorKey.set(null);
    if (missing.size) {
      setTimeout(() => (this.host.nativeElement.querySelector('.hr-field--error :is(input, textarea, select)') as HTMLElement | null)?.focus());
      return;
    }
    this.sending.set(true);
    this.helpdesk.send(draft, this.files).subscribe({
      next: result => {
        this.sending.set(false);
        this.sent.emit(result.number);
      },
      error: err => {
        this.sending.set(false);
        const key = helpdeskErrorKey(err);
        if (key === 'expired') this.expired.emit(); else this.errorKey.set(key);
      },
    });
  }

  /** @description Texts of the uploader. */
  get uploaderTexts(): Partial<MultiFileUploadTexts> {
    return uploaderTexts(this.texts()?.['uploader']);
  }
}
