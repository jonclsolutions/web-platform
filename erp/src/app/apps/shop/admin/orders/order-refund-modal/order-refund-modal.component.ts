/**
 * @file order-refund-modal.component.ts
 * @path src/app/apps/shop/admin/orders/order-refund-modal/order-refund-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window that returns the money of an online payment to the card of the buyer, whole or a part.
 * @note The API asks for the password of the admin (PasswordConfirmationInterceptor) - money leaves the shop here.
 * @dependencies AdminModalComponent, DataHandler (POST shop/orders/{id}/payments/{payment}/refund)
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { Order, OrderPayment } from '../orders.interface';

/**
 * @description Popup of a refund.
 * @usage <app-order-refund-modal [order]="order" [payment]="payment" (closed)="…($event)" /> - emits the changed order, null = given up.
 */
@Component({
  selector: 'app-order-refund-modal',
  standalone: true,
  imports: [FormsModule, AdminModalComponent],
  templateUrl: './order-refund-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class OrderRefundModalComponent implements OnInit {
  @Input({ required: true }) order!: Order;
  @Input({ required: true }) payment!: OrderPayment;
  /** Offered amount, null = all that is left. */
  @Input() offered: number | null = null;
  @Output() closed = new EventEmitter<Order | null>();

  amount: number | null = null;
  note = '';
  notify = false;
  saving = false;

  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);
  private readonly cd = inject(ChangeDetectorRef);

  ngOnInit(): void {
    this.amount = this.offered ?? this.payment.refundable;
    this.notify = !!this.order.contact?.email;
  }

  /** @description Text of the section `shop-orders`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-orders.${key}`);
  }

  /** @description Whether the amount can be returned: a positive one with at most two decimals and not more than is left. */
  get valid(): boolean {
    const cents = Math.round((this.amount ?? 0) * 100);
    return cents >= 1 && cents <= Math.round(this.payment.refundable * 100) && Math.abs(cents - (this.amount ?? 0) * 100) < 1e-6;
  }

  /** @description An amount in the currency of the payment. */
  money(value: number): string {
    return new Intl.NumberFormat(this.i18n.getDateLocale(), { style: 'currency', currency: this.payment.currency, minimumFractionDigits: 2 }).format(value);
  }

  /** @description Returns the money; the changed order goes to the page. */
  save(): void {
    if (this.saving || !this.valid) return;
    this.saving = true;
    this.dataHandler.post<Order>(`shop/orders/${this.order.id}/payments/${this.payment.id}/refund`, { amount: this.amount, note: this.note.trim() || null, notify: this.notify })
      .pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
        next: order => {
          const pending = order.payments?.find(payment => payment.id === this.payment.id)?.refunds?.[0]?.status === 'pending';
          this.alert.open(this.i18n.getValue('shared.success'), this.t(pending ? 'refund_pending_message' : 'refund_done_message'), 'success');
          this.closed.emit(order);
        },
        // The message of the refusal is shown by the data handler.
        error: () => undefined,
      });
  }
}
