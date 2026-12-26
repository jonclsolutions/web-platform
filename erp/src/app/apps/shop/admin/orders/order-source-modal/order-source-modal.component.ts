/**
 * @file order-source-modal.component.ts
 * @path src/app/apps/shop/admin/orders/order-source-modal/order-source-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Sends goods of an order from another warehouse than the e-shop proposed: which pieces and from where. The pieces return for sale in the first one.
 * @dependencies AdminModalComponent, WarehouseSelectComponent, API shop/orders/{id}/sources (permission shop-orders-update)
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { ShopWarehousesService } from '../../shared/shop-warehouses.service';
import { Order, OrderSource } from '../orders.interface';

/**
 * @description Popup of the change of the warehouse.
 * @usage <app-order-source-modal [order]="order" [source]="order.sources[0]" (closed)="…($event)" /> - emits the changed order, null = given up.
 */
@Component({
  selector: 'app-order-source-modal',
  standalone: true,
  imports: [FormsModule, AdminModalComponent],
  templateUrl: './order-source-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class OrderSourceModalComponent implements OnInit {
  @Input({ required: true }) order!: Order;
  /** Where the goods wait now. */
  @Input({ required: true }) source!: OrderSource;
  @Output() closed = new EventEmitter<Order | null>();

  /** Goods that wait there, with the pieces to be sent from elsewhere. */
  lines: { id: number; name: string; waiting: number; pieces: number | null }[] = [];
  /** The other places. */
  places: { id: number; name: string }[] = [];
  to: number | null = null;
  saving = false;

  readonly i18n = inject(AdminLocalizationService);
  private readonly warehouses = inject(ShopWarehousesService);
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);
  private readonly cd = inject(ChangeDetectorRef);

  ngOnInit(): void {
    this.lines = this.source.items.map(({ id, pieces }) => {
      const item = this.order.items?.find(line => line.id === id);
      return { id, name: [item?.product_name, item?.variant_name].filter(Boolean).join(' – '), waiting: pieces, pieces };
    });
    this.places = this.warehouses.places.filter(place => place.id !== this.source.id);
    this.to = this.places[0]?.id ?? null;
  }

  /** @description Text of the section `shop-orders`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-orders.${key}`);
  }

  /** @description Whether the pieces of a line are a whole number that waits there. */
  isValid(line: { waiting: number; pieces: number | null }): boolean {
    return typeof line.pieces === 'number' && Number.isInteger(line.pieces) && line.pieces >= 0 && line.pieces <= line.waiting;
  }

  /** @description Whether the change can be saved. */
  get valid(): boolean {
    return this.to !== null && this.lines.every(line => this.isValid(line)) && this.lines.some(line => line.pieces! > 0);
  }

  /** @description Saves the change; the changed order goes to the page. */
  save(): void {
    if (this.saving || !this.valid) return;
    this.saving = true;
    this.dataHandler.post<Order>(`shop/orders/${this.order.id}/sources`, { from: this.source.id, to: this.to, items: this.lines.map(({ id, pieces }) => ({ id, pieces })) })
      .pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
        next: order => {
          this.alert.open(this.i18n.getValue('shared.success'), this.t('source_saved'), 'success');
          this.closed.emit(order);
        },
        // The other refusals are shown by the data handler.
        error: err => {
          if (err?.error?.error_code === 'SHOP_OUT_OF_STOCK') {
            this.alert.open(this.i18n.getValue('shared.error'), this.t('source_short').replace('{item}', err.error.item).replace('{available}', String(err.error.available)), 'danger');
          }
        }
      });
  }
}
