/**
 * @file order-parcel-modal.component.ts
 * @path src/app/apps/shop/admin/orders/order-parcel-modal/order-parcel-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window of a parcel of an order sent in more parts: its number, or taking it back when it was entered by mistake.
 * @dependencies AdminModalComponent, DataHandler (PUT / DELETE shop/orders/{id}/shipments/{shipment})
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Observable, finalize } from 'rxjs';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { ConfirmDialogService } from '../../../../../core/services/confirm-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { printTable } from '../../../../../shared/utils/print-table';
import { PACKING_URL, PackingData, packingSlip } from '../packing.models';
import { Order, OrderShipment } from '../orders.interface';

/**
 * @description Popup of a parcel.
 * @usage <app-order-parcel-modal [order]="order" [parcel]="parcel" (closed)="…($event)" /> - emits the changed order, null = given up.
 */
@Component({
  selector: 'app-order-parcel-modal',
  standalone: true,
  imports: [FormsModule, AdminModalComponent],
  templateUrl: './order-parcel-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class OrderParcelModalComponent implements OnInit {
  @Input({ required: true }) order!: Order;
  @Input({ required: true }) parcel!: OrderShipment;
  @Output() closed = new EventEmitter<Order | null>();

  trackingNumber = '';
  saving = false;

  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly cd = inject(ChangeDetectorRef);

  ngOnInit(): void {
    this.trackingNumber = this.parcel.tracking_number ?? '';
  }

  /** @description Prints the packing slip of the parcel. */
  printSlip(): void {
    this.dataHandler.post<PackingData>(PACKING_URL, { ids: [this.order.id!] }).subscribe(data =>
      data.orders.forEach(order => printTable(packingSlip(order, data.company, this.i18n.getDateLocale(), this.parcel.id))));
  }

  /** @description Text of the section `shop-orders`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-orders.${key}`);
  }

  /** @description Goods of a finished or canceled order cannot wait again. */
  get canTakeBack(): boolean {
    return !!this.order.partly_sent || this.order.status === 'shipped';
  }

  private get url(): string {
    return `shop/orders/${this.order.id}/shipments/${this.parcel.id}`;
  }

  /** @description Saves the number. */
  save(): void {
    if (this.saving) return;
    this.send(this.dataHandler.putWithMeta<Order>(this.url, { tracking_number: this.trackingNumber.trim() || null }), 'parcel_saved');
  }

  /** @description Takes the parcel back after a question. */
  async takeBack(): Promise<void> {
    if (this.saving || !await this.confirm.open(this.t('parcel_take_back'), this.t('parcel_take_back_confirm'), { confirm: this.t('parcel_take_back') })) return;
    this.send(this.dataHandler.deleteWithMeta<Order>(this.url), 'parcel_taken_back');
  }

  /** @description Waits for the answer; the changed order goes to the page. */
  private send(request: Observable<{ data: Order | null }>, message: string): void {
    this.saving = true;
    this.cd.markForCheck();
    request.pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: ({ data }) => {
        this.alert.open(this.i18n.getValue('shared.success'), this.t(message), 'success');
        this.closed.emit(data);
      },
      // The message of the refusal is shown by the data handler.
      error: () => undefined,
    });
  }
}
