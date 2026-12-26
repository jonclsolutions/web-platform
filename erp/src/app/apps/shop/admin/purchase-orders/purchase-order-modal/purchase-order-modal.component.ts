/**
 * @file purchase-order-modal.component.ts
 * @path src/app/apps/shop/admin/purchase-orders/purchase-order-modal/purchase-order-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description An order that was sent to the supplier: what was ordered and what came, the expected day and the note, the receipt of the
 *   goods to the stock, printing and closing.
 * @dependencies AdminModalComponent, purchase-orders.models.ts, print-table.ts, API shop/purchase-orders/{id}
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { Observable, finalize } from 'rxjs';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { ConfirmDialogService } from '../../../../../core/services/confirm-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { printTable } from '../../../../../shared/utils/print-table';
import { stockItemName, validPieces } from '../../stock/stock.models';
import { PURCHASE_OPEN, PURCHASE_TONES, PurchaseItem, PurchaseOrder, dayText, euro, printedOrder } from '../purchase-orders.models';
import { AsksUnsavedDirective } from '../../../../../admin/shared-forms/asks-unsaved.directive';
import { ShopWarehousesService } from '../../shared/shop-warehouses.service';

/** Goods being received. */
export interface ReceivedLine {
  item: PurchaseItem;
  /** Pieces that came, null / 0 = none. */
  pieces: number | null;
  cost: number | null;
}

/**
 * @description Popup of a sent order.
 * @usage <app-purchase-order-modal [order]="order" [canUpdate]="true" [canReceive]="true" (closed)="…($event)" /> - emits true when something changed.
 */
@Component({
  selector: 'app-purchase-order-modal',
  standalone: true,
  imports: [AsksUnsavedDirective, FormsModule, AdminModalComponent],
  templateUrl: './purchase-order-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../../../../admin/shared-styles/badge.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css', '../purchase-modals.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class PurchaseOrderModalComponent implements OnInit {
  /** The order with its items. */
  @Input({ required: true }) order!: PurchaseOrder;
  /** The admin may change and close the order. */
  @Input() canUpdate = false;
  /** The admin may receive goods to the stock. */
  @Input() canReceive = false;
  @Output() closed = new EventEmitter<boolean>();

  expectedOn = '';
  note = '';
  /** Goods being received, null = the overview is shown. */
  received: ReceivedLine[] | null = null;
  document = '';
  updateCost = true;
  busy = false;
  private changed = false;

  readonly tones = PURCHASE_TONES;
  readonly nameOf = stockItemName;
  /** Places of the e-shop, [] = one warehouse only. */
  readonly places = inject(ShopWarehousesService).places;
  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);

  ngOnInit(): void {
    this.take(this.order);
  }

  /** @description Text of the section `shop-purchase-orders`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-purchase-orders.${key}`);
  }

  /** @description Takes the order over from the API. */
  private take(order: PurchaseOrder): void {
    this.order = order;
    this.expectedOn = order.expected_on ?? '';
    this.note = order.note ?? '';
    this.received = null;
  }

  /** @description Whether goods are still on the way. */
  get isOpen(): boolean {
    return PURCHASE_OPEN.includes(this.order.status);
  }

  /** @description A day in the language of the admin. */
  day(value: string | null): string {
    return dayText(this.i18n, value) || '–';
  }

  /** @description Date of a moment. */
  date(value: string | null): string {
    return value ? new Date(value).toLocaleDateString(this.i18n.getDateLocale()) : '–';
  }

  /** @description An amount in EUR. */
  money(amount: number | null): string {
    return amount === null ? '' : euro(this.i18n, amount);
  }

  /** @description "Came 4 of 10". */
  progressOf(item: PurchaseItem): string {
    return this.t('came').replace('{received}', String(item.received)).replace('{all}', String(item.quantity));
  }

  /** @description Prints the order for the supplier. */
  print(): void {
    printTable(printedOrder(this.order, this.i18n));
  }

  /** @description Whether the expected day or the note differ from the stored ones. */
  get edited(): boolean {
    return this.expectedOn !== (this.order.expected_on ?? '') || this.note.trim() !== (this.order.note ?? '');
  }

  /** @description Saves the expected day and the note. */
  save(): void {
    if (!this.edited) return;
    this.send(this.dataHandler.put<PurchaseOrder>(`shop/purchase-orders/${this.order.id}`, { expected_on: this.expectedOn || null, note: this.note.trim() || null }), 'saved_message');
  }

  /** @description Opens the receipt: the missing pieces are offered as received. */
  startReceipt(): void {
    this.document = '';
    this.received = (this.order.items ?? []).filter(item => item.missing > 0).map(item => ({ item, pieces: item.missing, cost: item.unit_cost }));
  }

  /** @description Whether something came and the numbers are right. */
  get receiptValid(): boolean {
    const lines = this.received ?? [];
    return lines.some(line => line.pieces) && lines.every(line => (!line.pieces || validPieces('receipt', line.pieces)) && (line.cost === null || (typeof line.cost === 'number' && line.cost >= 0)));
  }

  /** @description Receives the entered pieces to the stock; more pieces than ordered are asked about - a digit too many happens easily. */
  async receive(): Promise<void> {
    if (!this.receiptValid) return;
    const over = this.received!.filter(line => (line.pieces ?? 0) > line.item.missing);
    if (over.length) {
      const list = over.map(line => this.t('over_line').replace('{item}', stockItemName(line.item)).replace('{missing}', String(line.item.missing)).replace('{pieces}', String(line.pieces))).join('\n');
      if (!await this.confirm.open(this.t('over_title'), `${this.t('over_question')}\n${list}`, { confirm: this.t('btn_receive') })) return;
    }
    this.send(this.dataHandler.post<PurchaseOrder>(`shop/purchase-orders/${this.order.id}/receive`, {
      document: this.document.trim() || null, update_cost: this.updateCost, over_confirmed: over.length > 0,
      items: this.received!.filter(line => line.pieces).map(line => ({ id: line.item.id, pieces: line.pieces, unit_cost: line.cost })),
    }), 'received_message');
  }

  /** @description Asks and closes the order - the rest will not come. */
  async close(): Promise<void> {
    if (this.busy) return;
    const partial = this.order.status === 'partial';
    if (await this.confirm.open(this.t('btn_close'), this.t(partial ? 'close_question' : 'cancel_question'), { confirm: this.t('btn_close') })) {
      this.send(this.dataHandler.post<PurchaseOrder>(`shop/purchase-orders/${this.order.id}/close`, {}), 'saved_message');
    }
  }

  /** @description Sends a change; the window then shows the new state. */
  private send(request: Observable<PurchaseOrder>, message: string): void {
    if (this.busy) return;
    this.busy = true;
    request.pipe(takeUntilDestroyed(this.destroyRef), finalize(() => { this.busy = false; this.cd.markForCheck(); })).subscribe({
      next: order => {
        this.changed = true;
        this.take(order);
        this.alert.open(this.i18n.getValue('shared.success'), this.t(message), 'success');
      },
      // The message of the refusal is shown by the data handler.
      error: () => undefined,
    });
  }

  /** @description Closes the receipt, or the window. */
  dismiss(): void {
    if (this.received) this.received = null;
    else this.closed.emit(this.changed);
  }
}
