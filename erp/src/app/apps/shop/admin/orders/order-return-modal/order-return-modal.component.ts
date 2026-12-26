/**
 * @file order-return-modal.component.ts
 * @path src/app/apps/shop/admin/orders/order-return-modal/order-return-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Receiving goods a customer returned: for every line of a sent order how many pieces go back to the
 *   stock and how many are written off as damaged. The state of the order can be set to "returned" with it.
 * @dependencies AdminModalComponent, API shop/orders/{id}, shop/orders/{id}/return (permission shop-orders-update)
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { Order } from '../orders.interface';
import { ON_SITE_STATES, returnablePieces } from '../orders.models';
import { AsksUnsavedDirective } from '../../../../../admin/shared-forms/asks-unsaved.directive';
import { WarehouseSelectComponent } from '../../shared/warehouse-select/warehouse-select.component';

/** A line of the order with the entered pieces. */
export interface ReturnLine {
  id: number;
  name: string;
  /** Pieces the customer still has. */
  held: number;
  restock: number | null;
  discard: number | null;
}

/**
 * @description Popup of a return of goods.
 * @usage <app-order-return-modal [orderId]="5" (closed)="…($event)" /> - emits true when the goods were received.
 */
@Component({
  selector: 'app-order-return-modal',
  standalone: true,
  imports: [AsksUnsavedDirective, FormsModule, AdminModalComponent, WarehouseSelectComponent],
  templateUrl: './order-return-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class OrderReturnModalComponent implements OnInit {
  @Input({ required: true }) orderId!: number;
  /** The window should close; true = goods were received. */
  @Output() closed = new EventEmitter<boolean>();

  /** The order, null = loading. */
  order: Order | null = null;
  lines: ReturnLine[] = [];
  note = '';
  /** Where the goods came, null = where they were sent from. */
  warehouseId: number | null = null;
  /** Set the state to "returned"; follows the entered pieces until the admin changes it. */
  setReturned: boolean | null = null;
  saving = false;

  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);

  ngOnInit(): void {
    this.dataHandler.get<Order>(`shop/orders/${this.orderId}`).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: order => {
        this.order = order;
        this.lines = (order.items ?? []).filter(item => returnablePieces(order, item) > 0).map(item => ({
          id: item.id!, name: item.variant_name ? `${item.product_name} – ${item.variant_name}` : item.product_name,
          held: returnablePieces(order, item), restock: 0, discard: 0,
        }));
        this.cd.markForCheck();
      },
      error: () => this.closed.emit(false),
    });
  }

  /** @description Text of the section `shop-orders`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-orders.${key}`);
  }

  /** @description Whether the pieces of a line are whole numbers the customer can have. */
  isValid(line: ReturnLine): boolean {
    const whole = (value: number | null) => typeof value === 'number' && Number.isInteger(value) && value >= 0;
    return whole(line.restock) && whole(line.discard) && line.restock! + line.discard! <= line.held;
  }

  /** @description Received pieces of all lines. */
  get received(): number {
    return this.lines.reduce((sum, line) => sum + (this.isValid(line) ? line.restock! + line.discard! : 0), 0);
  }

  /** @description Whether nothing stays with the customer. */
  get complete(): boolean {
    return this.lines.every(line => this.isValid(line) && line.restock! + line.discard! === line.held);
  }

  /** @description Whether the state can be set to "returned"; an order whose rest is still to be sent stays open. */
  get canSetReturned(): boolean {
    return !!this.order && this.order.status !== 'returned' && !ON_SITE_STATES.includes(this.order.status);
  }

  /** @description Whether the state is set to "returned": the choice of the admin, else only for a complete return. */
  get returned(): boolean {
    return this.canSetReturned && (this.setReturned ?? this.complete);
  }

  /** @description Whether the return can be saved. */
  get valid(): boolean {
    return this.received > 0 && this.lines.every(line => this.isValid(line));
  }

  /** @description Everything came back undamaged. */
  fillAll(): void {
    this.lines.forEach(line => { line.restock = line.held; line.discard = 0; });
  }

  /** @description Saves the return; success closes the window with a message. */
  save(): void {
    if (this.saving || !this.valid) return;
    this.saving = true;
    this.dataHandler.post<Order>(`shop/orders/${this.orderId}/return`, {
      items: this.lines.map(({ id, restock, discard }) => ({ id, restock, discard })),
      note: this.note.trim() || null, ...(this.warehouseId ? { warehouse_id: this.warehouseId } : {}),
      set_returned: this.returned,
    }).pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: () => {
        this.alert.open(this.i18n.getValue('shared.success'), this.t('return_saved_message'), 'success');
        this.closed.emit(true);
      },
      // The message of the refusal is shown by the data handler; the entered pieces stay.
      error: () => undefined,
    });
  }
}
