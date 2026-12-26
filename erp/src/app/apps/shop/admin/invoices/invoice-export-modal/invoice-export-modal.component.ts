/**
 * @file invoice-export-modal.component.ts
 * @path src/app/apps/shop/admin/invoices/invoice-export-modal/invoice-export-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window of the export of the documents for the accountant: the period (the last month first) and what to put in.
 * @dependencies AdminModalComponent, ShopInvoicesService (GET shop/invoices/export)
 */

import { ChangeDetectionStrategy, Component, EventEmitter, Output, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';

import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { monthDays } from '../../shared/month-days';
import { InvoiceExportContent, ShopInvoicesService } from '../../shared/shop-invoices.service';

/**
 * @description Popup of the export.
 * @usage <app-invoice-export-modal (closed)="…" />
 */
@Component({
  selector: 'app-invoice-export-modal',
  standalone: true,
  imports: [FormsModule, AdminModalComponent],
  templateUrl: './invoice-export-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css', '../invoice-settings-modal/invoice-settings-modal.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class InvoiceExportModalComponent {
  @Output() closed = new EventEmitter<void>();

  readonly i18n = inject(AdminLocalizationService);
  private readonly invoices = inject(ShopInvoicesService);

  readonly contents: InvoiceExportContent[] = ['csv', 'isdoc', 'all'];
  readonly running = signal(false);
  period = monthDays(-1);
  content: InvoiceExportContent = 'csv';

  /** @description Text of the section. */
  t(key: string): string {
    return this.invoices.t(key);
  }

  /** @description Fills in a whole month. */
  choose(shift: number): void {
    this.period = monthDays(shift);
  }

  /** @description Whether the period makes sense. */
  get valid(): boolean {
    return !!this.period.from && !!this.period.to && this.period.from <= this.period.to;
  }

  /** @description Downloads the file; the window closes only when it has come. */
  save(): void {
    if (!this.valid || this.running()) return;
    this.running.set(true);
    this.invoices.export(this.period.from, this.period.to, this.content).subscribe(isSaved => {
      this.running.set(false);
      if (isSaved) this.closed.emit();
    });
  }
}
