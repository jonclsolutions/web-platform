/**
 * @file record-authorship.component.ts
 * @path src/app/admin/components/record-history/record-authorship.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Who created a record and who changed it last (issue #82) - one line above its
 *   values in the detail and the record popup: "Vytvořil … · time", "Naposledy upravil … · time"
 *   (an admin by his e-mail, otherwise "Systém", "Veřejnost", "Neznámé") and the button
 *   "Historie" that opens the history of the record (RecordHistoryComponent).
 * @usage `<app-record-authorship [item]="record" [fieldLabels]="…" [fieldOptions]="…" />` - shown
 *   only for a record whose API answer has the author (`created_by_type`, WithAuthorship of the
 *   API); the button only when it has a history (`history_type`).
 * @dependencies AdminLocalizationService, AdminIconComponent, RecordHistoryComponent, record-history.ts.
 */
import { ChangeDetectionStrategy, ChangeDetectorRef, Component, Input, inject } from '@angular/core';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { AdminIconComponent } from '../admin-icon/admin-icon.component';
import { RecordHistoryComponent } from './record-history.component';
import { FieldOptions, RECORD_HISTORY_SECTION, actorLabel, historyTime } from './record-history';

/** Fields naming a record (the first filled one) - under the title of its history. */
const NAME_KEYS = ['name', 'title', 'subject_name', 'client_name', 'full_name', 'role_name', 'thema', 'code', 'order_number', 'user_email', 'email'];

@Component({
  selector: 'app-record-authorship',
  standalone: true,
  imports: [AdminIconComponent, RecordHistoryComponent],
  templateUrl: './record-authorship.component.html',
  styleUrl: './record-authorship.component.css',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class RecordAuthorshipComponent {
  /** The record as the API answered it (with `created_by_*`, `updated_by_*`, `history_type`). */
  @Input() item: any;
  /** Name of the record under the title of its history ('' = "#id · name" of the record). */
  @Input() recordName = '';
  /** Labels of the record's fields on its page (field → label) - names in its history. */
  @Input() fieldLabels: Record<string, string> = {};
  /** Choices of its select fields - values by their labels in its history. */
  @Input() fieldOptions: FieldOptions = {};

  readonly i18n = inject(AdminLocalizationService);
  private readonly cd = inject(ChangeDetectorRef);

  /** The history of the record is open. */
  historyOpen = false;

  /** @description The record has an author (an admin answer of a model with one). */
  get visible(): boolean {
    return !!this.item && typeof this.item.created_by_type === 'string';
  }

  /** @description History type of the record when it has a history (and an id). */
  get historyType(): string | null {
    const type = this.item?.history_type;
    return typeof type === 'string' && type !== '' && this.item?.id != null ? type : null;
  }

  /**
   * @description Text of the section `record-history`.
   * @param key Key in the section.
   */
  text(key: string): string {
    return this.i18n.getValue(`${RECORD_HISTORY_SECTION}.${key}`);
  }

  /**
   * @description Who created / changed it last.
   * @param prefix `created_by` | `updated_by`.
   */
  who(prefix: 'created_by' | 'updated_by'): string {
    return actorLabel(this.item?.[`${prefix}_type`], this.item?.[`${prefix}_label`], this.i18n);
  }

  /**
   * @description When it was created / changed last by its last author ('' unknown).
   * @param field `created_at` | `updated_by_at` (not `updated_at` - it moves also with what the
   *   application changes by itself, audit 2026-12-03 #1). A record from before the authors
   *   ("Neznámé", no `updated_by_at`) shows its `updated_at` - the detail hides that column, so
   *   the time of its last change would be nowhere (3rd round #31).
   */
  when(field: 'created_at' | 'updated_by_at'): string {
    const legacy = field === 'updated_by_at' && !this.item?.['updated_by_at'] && this.item?.['updated_by_type'] === 'unknown';
    return historyTime(this.item?.[legacy ? 'updated_at' : field], this.i18n);
  }

  /**
   * @description What the history is of - under its title: the given name, else "#id · name" of
   *   the record (audit 2026-12-03 #9).
   */
  get subheading(): string {
    if (this.recordName) return this.recordName;
    const name = NAME_KEYS.map(key => this.item?.[key]).find(value => typeof value === 'string' && value !== '');
    return [`#${this.item?.id}`, name].filter(Boolean).join(' · ');
  }

  /** @description Opens the history. */
  openHistory(): void {
    this.historyOpen = true;
    this.cd.markForCheck();
  }

  /** @description Closes the history. */
  closeHistory(): void {
    this.historyOpen = false;
    this.cd.markForCheck();
  }
}
