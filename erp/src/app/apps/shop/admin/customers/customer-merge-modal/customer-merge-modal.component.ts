/**
 * @file customer-merge-modal.component.ts
 * @path src/app/apps/shop/admin/customers/customer-merge-modal/customer-merge-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One person with more records: offers the similar ones, finds others by a text and merges the chosen one into the opened customer.
 * @dependencies AdminModalComponent, DataHandler (GET shop/customers/{id}/merge-candidates, POST /merge), modal.css
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { DataHandler } from '../../../../../core/services/data-handler.service';

/** A record that may be the same person. */
export interface MergeCandidate {
  id: number;
  full_name: string;
  email: string;
  phone: string | null;
  city: string | null;
  orders_count: number;
  /** What it has in common with the customer. */
  reasons: ('phone' | 'ico' | 'name')[];
}

/**
 * @description Popup of merging a customer.
 * @usage <app-customer-merge-modal [customer]="row" (closed)="…($event)" /> - emits true after a merge.
 */
@Component({
  selector: 'app-customer-merge-modal',
  standalone: true,
  imports: [FormsModule, AdminModalComponent],
  templateUrl: './customer-merge-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../../../../admin/shared-styles/badge.css', './customer-merge-modal.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class CustomerMergeModalComponent implements OnInit {
  /** The customer that stays. */
  @Input({ required: true }) customer!: { id: number; first_name?: string; last_name?: string; email?: string };
  @Output() closed = new EventEmitter<boolean>();

  search = '';
  /** Text the shown records were found by, '' = the similar ones. */
  searched = '';
  candidates: MergeCandidate[] = [];
  chosenId: number | null = null;
  loading = false;
  failed = false;
  saving = false;

  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly cd = inject(ChangeDetectorRef);

  ngOnInit(): void {
    this.load();
  }

  /** @description Text of the section `shop-customers`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-customers.${key}`);
  }

  /** @description Name and e-mail of the customer that stays. */
  get kept(): string {
    return [[this.customer.first_name, this.customer.last_name].filter(Boolean).join(' '), this.customer.email].filter(Boolean).join(' · ');
  }

  /** @description Contact of an offered record. */
  contactOf(row: MergeCandidate): string {
    return [row.email, row.phone, row.city].filter(Boolean).join(' · ');
  }

  /** @description What happens to the chosen record, '' = none is chosen. */
  get warning(): string {
    const row = this.candidates.find(candidate => candidate.id === this.chosenId);
    return row ? this.t('merge_warning').replace('{other}', `${row.full_name} (${row.email})`).replace('{kept}', this.kept) : '';
  }

  /** @description Loads the similar records, or the ones found by the text. */
  load(): void {
    const text = this.search.trim();
    this.loading = true;
    this.failed = false;
    this.chosenId = null;
    this.dataHandler.get<MergeCandidate[]>(`shop/customers/${this.customer.id}/merge-candidates${text ? '?search=' + encodeURIComponent(text) : ''}`)
      .pipe(finalize(() => { this.loading = false; this.cd.markForCheck(); })).subscribe({
        next: rows => { this.candidates = rows ?? []; this.searched = text; },
        error: () => { this.candidates = []; this.failed = true; },
      });
  }

  /** @description Merges the chosen record; the interceptor asks for the password first. */
  save(): void {
    if (this.saving || !this.chosenId) return;
    this.saving = true;
    this.dataHandler.post(`shop/customers/${this.customer.id}/merge`, { customer_id: this.chosenId })
      .pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
        next: () => this.closed.emit(true),
        // The message of the refusal is shown by the data handler.
        error: () => undefined,
      });
  }
}
