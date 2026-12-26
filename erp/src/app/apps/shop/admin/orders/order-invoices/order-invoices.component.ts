/**
 * @file order-invoices.component.ts
 * @path src/app/apps/shop/admin/orders/order-invoices/order-invoices.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Card of the detail of an order with its issued documents: the PDF, sending, issuing the missing one and issuing again with the present data of the
 *   customer.
 * @dependencies ShopInvoicesService, ConfirmDialogService
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, EventEmitter, Input, Output, inject } from '@angular/core';
import { Observable, finalize } from 'rxjs';

import { AdminDatePipe } from '../../../../../admin/shared-date/admin-date.pipe';
import { AdminIconComponent } from '../../../../../admin/components/admin-icon/admin-icon.component';
import { ConfirmDialogService } from '../../../../../core/services/confirm-dialog.service';
import { ShopInvoice, ShopInvoicesService } from '../../shared/shop-invoices.service';
import { Order } from '../orders.interface';

/**
 * @description Documents of an order.
 * @usage <app-order-invoices [order]="order" (changed)="reload()" />
 */
@Component({
  selector: 'app-order-invoices',
  standalone: true,
  imports: [AdminDatePipe, AdminIconComponent],
  templateUrl: './order-invoices.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../orders.component.css', './order-invoices.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class OrderInvoicesComponent {
  @Input({ required: true }) order!: Order;
  /** A document was issued or sent. */
  @Output() changed = new EventEmitter<void>();

  busy = false;

  readonly invoices = inject(ShopInvoicesService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly cd = inject(ChangeDetectorRef);

  /** @description Text of the section of the invoices. */
  t(key: string): string {
    return this.invoices.t(key);
  }

  /** @description Issues the missing document. */
  issue(): void {
    this.run(this.invoices.issue(this.order.id!));
  }

  /** @description Cancels the documents and issues new ones, after a question. */
  async issueAgain(): Promise<void> {
    if (await this.confirm.open(this.t('again_title'), this.t('again_text'), { confirm: this.t('again_confirm') })) this.run(this.invoices.issue(this.order.id!, true));
  }

  /** @description Sends a document to the customer. */
  send(invoice: ShopInvoice): void {
    this.run(this.invoices.send(invoice));
  }

  /** @description One request at a time; the order is loaded again after it. */
  private run(request: Observable<unknown>): void {
    if (this.busy) return;
    this.busy = true;
    this.cd.markForCheck();
    request.pipe(finalize(() => { this.busy = false; this.cd.markForCheck(); })).subscribe({
      next: () => this.changed.emit(),
      // The message of the refusal is shown by the data handler.
      error: () => undefined,
    });
  }
}
