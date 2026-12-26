/**
 * @file order-bulk-step-modal.component.ts
 * @path src/app/apps/shop/admin/orders/order-bulk-step-modal/order-bulk-step-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One step for the selected orders: the step, whether the buyers get their e-mails and the result - an order that cannot do
 *   the step (any more) is left out and listed.
 * @dependencies AdminModalComponent, API shop/orders/advance (permission shop-orders-update)
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, EventEmitter, Input, Output, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { MAILED_STEPS } from '../orders.models';

/** Steps offered for more orders (OrderProgress::BULK of the API). */
export const BULK_STEPS = ['pay', 'confirm', 'process', 'ship', 'deliver'];

/** Result of the API. */
export interface BulkStepResult { done: number; notified: number; refused: { id: number; order_number: string; reason: 'state' | 'withdrawn' }[]; unpaid: { id: number; order_number: string }[]; }

/**
 * @description Popup of a step for more orders.
 * @usage <app-order-bulk-step-modal [ids]="[1, 2]" (closed)="…($event)" /> - emits true when an order changed.
 */
@Component({
  selector: 'app-order-bulk-step-modal',
  standalone: true,
  imports: [FormsModule, AdminModalComponent],
  templateUrl: './order-bulk-step-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class OrderBulkStepModalComponent {
  /** Selected orders. */
  @Input({ required: true }) ids: number[] = [];
  @Output() closed = new EventEmitter<boolean>();

  readonly steps = BULK_STEPS;
  step = '';
  paid = false;
  notify = false;
  saving = false;
  /** Result of the step, null = not done yet. */
  result: BulkStepResult | null = null;

  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly cd = inject(ChangeDetectorRef);

  /** @description Text of the section `shop-orders`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-orders.${key}`);
  }

  /** @description Whether the buyers can be told about the chosen step. */
  get canNotify(): boolean {
    return MAILED_STEPS.includes(this.step);
  }

  /** @description Another step: its e-mail is offered ticked, as in the window of one order. */
  onStepChange(): void {
    this.notify = this.canNotify;
    this.paid = false;
  }

  /** @description Text of the result ("Changed: 5, e-mails: 5"). */
  get summary(): string {
    return this.t('bulk_result').replace('{done}', String(this.result?.done ?? 0)).replace('{notified}', String(this.result?.notified ?? 0));
  }

  /** @description Numbers of the orders that were left out for a reason, '' = none. */
  refused(reason: 'state' | 'withdrawn'): string {
    return (this.result?.refused ?? []).filter(order => order.reason === reason).map(order => order.order_number).join(', ');
  }

  /** @description Numbers of the orders that were sent although their (whole) money has not come, '' = none. */
  get sentUnpaid(): string {
    return (this.result?.unpaid ?? []).map(order => order.order_number).join(', ');
  }

  /** @description Does the step; the window then shows the result. */
  save(): void {
    if (this.saving || !this.step || this.result) return;
    this.saving = true;
    this.dataHandler.post<BulkStepResult>('shop/orders/advance', {
      ids: this.ids, step: this.step, notify: this.notify, ...(this.step === 'deliver' ? { paid: this.paid } : {}),
    }).pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: result => { this.result = result; },
      // The message of the refusal is shown by the data handler.
      error: () => undefined,
    });
  }

  /** @description Closes the window; the list is loaded again when something changed. */
  dismiss(): void {
    this.closed.emit(!!this.result?.done);
  }
}
