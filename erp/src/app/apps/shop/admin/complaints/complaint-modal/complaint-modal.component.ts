/**
 * @file complaint-modal.component.ts
 * @path src/app/apps/shop/admin/complaints/complaint-modal/complaint-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A complaint: what the customer claims, how much time is left, its settlement with the confirmation for the customer, and the
 *   printed confirmation.
 * @dependencies AdminModalComponent, complaints.models.ts, print-table.ts, API shop/complaints/{id}/resolve (permission shop-orders-update)
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, EventEmitter, Input, Output, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import { RouterLink } from '@angular/router';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { printTable } from '../../../../../shared/utils/print-table';
import { dayText } from '../../purchase-orders/purchase-orders.models';
import { COMPLAINT_TONES, Complaint, RESOLUTIONS, complaintState, printedComplaint } from '../complaints.models';
import { AsksUnsavedDirective } from '../../../../../admin/shared-forms/asks-unsaved.directive';

/** What the window asks the page for. */
export interface ComplaintClosing { changed: boolean; edit?: boolean; }

/**
 * @description Popup of a complaint.
 * @usage <app-complaint-modal [complaint]="complaint" [canUpdate]="true" (closed)="…($event)" /> - `edit` = open its form.
 */
@Component({
  selector: 'app-complaint-modal',
  standalone: true,
  imports: [AsksUnsavedDirective, FormsModule, RouterLink, AdminModalComponent],
  templateUrl: './complaint-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../../../../admin/shared-styles/badge.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css', '../../purchase-orders/purchase-modals.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ComplaintModalComponent {
  /** The complaint of the detail. */
  @Input({ required: true }) complaint!: Complaint;
  @Input() canUpdate = false;
  @Output() closed = new EventEmitter<ComplaintClosing>();

  readonly resolutions = RESOLUTIONS;
  readonly tones = COMPLAINT_TONES;
  readonly stateOf = complaintState;
  /** The form of the settlement is shown. */
  resolving = false;
  resolution = '';
  statement = '';
  repairDays: number | null = null;
  takeStock = true;
  notify = true;
  saving = false;
  /** Something was changed in this window. */
  changed = false;

  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);
  private readonly cd = inject(ChangeDetectorRef);

  /** @description Text of the section `shop-complaints`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-complaints.${key}`);
  }

  /** @description A day in the language of the admin. */
  day(value: string): string {
    return dayText(this.i18n, value);
  }

  /** @description Date of the settlement. */
  get resolvedOn(): string {
    return this.complaint.resolved_at ? new Date(this.complaint.resolved_at).toLocaleDateString(this.i18n.getDateLocale()) : '';
  }

  /** @description "12 days left", "3 days over". */
  get left(): string {
    const days = this.complaint.days_left ?? 0;
    return this.t(days < 0 ? 'days_over' : 'days_left').replace('{days}', String(Math.abs(days)));
  }

  /** @description Whether goods can be taken from the stock: a replacement of goods of the e-shop. */
  get offersStock(): boolean {
    return this.resolution === 'replacement' && this.complaint.product_id !== null;
  }

  /** @description Whether the settlement can be saved: a rejection has its reasons, a repair its duration. */
  get valid(): boolean {
    if (!this.resolution || (this.resolution === 'rejected' && !this.statement.trim())) return false;
    return this.resolution !== 'repair' || (Number.isInteger(this.repairDays) && this.repairDays! >= 0);
  }

  /** @description The customer was promised money, which has not been sent from the order yet. */
  get owesMoney(): boolean {
    const money = this.complaint.order_money;
    return ['refund', 'discount'].includes(this.complaint.resolution ?? '') && !!money && money.paid > 0 && money.refunded === 0;
  }

  /** @description Money returned from the order, '' = none. */
  get returned(): string {
    const money = this.complaint.order_money;
    return money?.refunded ? new Intl.NumberFormat(this.i18n.getDateLocale(), { style: 'currency', currency: money.currency }).format(money.refunded) : '';
  }

  /** @description Prints the confirmation of the receipt or of the settlement. */
  print(): void {
    printTable(printedComplaint(this.complaint, this.i18n));
  }

  /** @description Settles the complaint; the window then shows how. */
  resolve(): void {
    if (this.saving || !this.valid) return;
    this.saving = true;
    const notify = this.notify && !!this.complaint.email;
    this.dataHandler.post<Complaint>(`shop/complaints/${this.complaint.id}/resolve`, {
      resolution: this.resolution, statement: this.statement.trim() || null, notify,
      ...(this.resolution === 'repair' ? { repair_days: this.repairDays } : {}), ...(this.offersStock ? { take_stock: this.takeStock } : {}),
    }).pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: complaint => {
        this.complaint = complaint;
        this.changed = true;
        this.resolving = false;
        this.alert.open(this.i18n.getValue('shared.success'), this.t(notify ? 'resolved_notified' : 'resolved_message'), 'success');
      },
      error: err => {
        if (err?.error?.error_code === 'SHOP_OUT_OF_STOCK') {
          this.alert.open(this.i18n.getValue('shared.error'), this.t('stock_error').replace('{available}', String(err.error.available)), 'danger');
        }
      },
    });
  }

  /** @description Closes the form of the settlement, or the window. */
  dismiss(): void {
    if (this.resolving) this.resolving = false;
    else this.closed.emit({ changed: this.changed });
  }
}
