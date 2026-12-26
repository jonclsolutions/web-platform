/**
 * @file order-step-modal.component.ts
 * @path src/app/apps/shop/admin/orders/order-step-modal/order-step-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A step of an order (paid, confirmed, sent, handed over, canceled …): its details - the parcel number, the reason,
 *   the cash paid at the handover - and whether the buyer gets an e-mail about it.
 * @dependencies AdminModalComponent, API shop/orders/{id}/advance (permission shop-orders-update)
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { hasCode } from '../../shared/scan';
import { ScanAnswer, ScanFieldComponent } from '../../shared/scan-field/scan-field.component';
import { ShopWarehousesService } from '../../shared/shop-warehouses.service';
import { Order, OrderSource } from '../orders.interface';
import { MAILED_STEPS, orderStepKey, sentPieces } from '../orders.models';

/**
 * @description Popup of a step of an order.
 * @usage <app-order-step-modal [order]="order" step="ship" (closed)="…($event)" /> - emits the changed order, null = given up.
 */
@Component({
  selector: 'app-order-step-modal',
  standalone: true,
  imports: [FormsModule, AdminModalComponent, ScanFieldComponent],
  templateUrl: './order-step-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class OrderStepModalComponent implements OnInit {
  /** The order as the API returned it. */
  @Input({ required: true }) order!: Order;
  /** One of its `steps`. */
  @Input({ required: true }) step!: string;
  @Output() closed = new EventEmitter<Order | null>();

  trackingNumber = '';
  /** Warehouse the parcel leaves from, null = all goods (every warehouse its own parcel). */
  warehouseId: number | null = null;
  /** Only a part of the goods is sent. */
  onlyPart = false;
  /** Goods that have not left yet, with the pieces of this parcel. */
  lines: { id: number; name: string; sku: string | null; ean: string | null; waiting: number; quantity: number | null; scanned: number }[] = [];
  /** Answer to the last read code. */
  answer: ScanAnswer | null = null;
  reason = '';
  /** Money returned by hand (refund). */
  amount: number | null = null;
  paid = false;
  /** The goods are sent although the buyer has withdrawn from the contract. */
  withdrawnConfirmed = false;
  notify = false;
  saving = false;

  readonly i18n = inject(AdminLocalizationService);
  private readonly warehouses = inject(ShopWarehousesService);
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);
  private readonly cd = inject(ChangeDetectorRef);

  ngOnInit(): void {
    this.trackingNumber = this.order.tracking_number ?? '';
    // Goods from more warehouses leave one parcel after another; a limited account sends only its own.
    this.warehouseId = this.places.length > 1 ? (this.offeredPlaces[0] ?? this.places[0]).id : null;
    this.fillLines();
    this.paid = this.asksForMoney;
    this.amount = this.leftToReturn;
    this.notify = this.canNotify;
  }

  /** @description Warehouses with goods to be sent; [] = one, or the buyer comes to the store. */
  get places(): OrderSource[] {
    return this.asksForNumber ? this.order.sources ?? [] : [];
  }

  /** @description The ones the account takes care of. */
  get offeredPlaces(): OrderSource[] {
    return this.places.filter(place => this.warehouses.places.find(item => item.id === place.id)?.mine !== false);
  }

  /** @description The account may send the goods of all the places at once. */
  get sendsAll(): boolean {
    return this.offeredPlaces.length === this.places.length;
  }

  /** @description Another warehouse sends: other goods, the check by the scanner starts again. */
  choosePlace(id: number | null): void {
    this.warehouseId = id;
    this.answer = null;
    this.fillLines();
  }

  /** @description Goods that wait - in the chosen warehouse, or in all of them. */
  private fillLines(): void {
    const there = this.places.find(place => place.id === this.warehouseId)?.items;
    this.lines = (this.order.items ?? []).map(item => ({
      id: item.id!, name: [item.product_name, item.variant_name].filter(Boolean).join(' – '), sku: item.sku ?? null, ean: item.ean ?? null,
      waiting: there ? there.find(line => line.id === item.id)?.pieces ?? 0 : item.quantity - sentPieces(this.order, item), quantity: 0, scanned: 0,
    })).filter(line => line.waiting > 0);
  }

  /** @description Text of the section `shop-orders`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-orders.${key}`);
  }

  /** @description Key of the texts of the step (the pickup in the store has its own). */
  get key(): string {
    return orderStepKey(this.step, this.order);
  }

  /** @description A parcel has a number, goods waiting in the store do not. */
  get asksForNumber(): boolean {
    return this.step === 'ship' && !this.order.store_pickup;
  }

  /** @description Goods sent by a carrier can go in more parts - when there is something to divide. */
  get canDivide(): boolean {
    return this.asksForNumber && this.lines.reduce((sum, line) => sum + line.waiting, 0) > 1;
  }

  /** @description Whether the pieces of a line are a whole number that still waits. */
  isValid(line: { waiting: number; quantity: number | null }): boolean {
    return typeof line.quantity === 'number' && Number.isInteger(line.quantity) && line.quantity >= 0 && line.quantity <= line.waiting;
  }

  /** @description Whether the step can be done: a part needs at least one piece. */
  get valid(): boolean {
    if (!this.validAmount) return false;
    if (this.isWithdrawn && !this.withdrawnConfirmed) return false;
    // Goods that did not pass the started check do not leave by mistake.
    if (!this.onlyPart) return !this.checking || !this.missing;
    return (this.lines.every(line => this.isValid(line)) && this.lines.some(line => line.quantity! > 0));
  }

  /** @description Goods with a code can be checked by a scanner before they leave. */
  get canScan(): boolean {
    return this.step === 'ship' && this.lines.some(line => line.sku || line.ean);
  }

  /** @description Whether the check of the whole parcel has started. */
  get checking(): boolean {
    return !this.onlyPart && this.lines.some(line => line.scanned > 0);
  }

  /** @description Pieces that have not been read yet. */
  get missing(): number {
    return this.lines.reduce((sum, line) => sum + line.waiting - line.scanned, 0);
  }

  /** @description A read code adds a piece to its line; foreign goods and a piece too many are refused. */
  scan(code: string): void {
    const rows = this.lines.filter(line => hasCode(line, code));
    const pieces = (line: OrderStepModalComponent['lines'][number]) => (this.onlyPart ? line.quantity ?? 0 : line.scanned);
    const line = rows.find(row => pieces(row) < row.waiting);
    if (!line) {
      this.answer = { ok: false, text: this.t(rows.length ? 'scan_too_many' : 'scan_foreign').replace('{code}', code).replace('{name}', rows[0]?.name ?? '') };
      return;
    }
    if (this.onlyPart) line.quantity = pieces(line) + 1; else line.scanned++;
    this.answer = { ok: true, text: this.t('scan_ok').replace('{name}', line.name).replace('{pieces}', String(pieces(line))).replace('{all}', String(line.waiting)) };
  }

  /** @description Only a part is sent: the pieces read so far are offered. */
  togglePart(only: boolean): void {
    this.onlyPart = only;
    this.answer = null;
    if (only) this.lines.filter(line => line.scanned).forEach(line => { line.quantity = line.scanned; });
  }

  /** @description Gives the check up. */
  resetScan(): void {
    this.lines.forEach(line => { line.scanned = 0; });
    this.answer = null;
  }

  /** @description Goods of a partly sent order come back to the stock only in part. */
  get cancelsRest(): boolean {
    return this.step === 'cancel' && !!this.order.partly_sent;
  }

  /** @description Text about the step. */
  get hint(): string {
    if (this.cancelsRest) return this.t('step_hint_cancel_part');
    if (this.needsReturn) return this.t('step_hint_cancel_sent');
    return this.t(this.onlyPart ? 'step_hint_ship_part' : `step_hint_${this.key}`).replace('{amount}', this.money(this.order.amount_due ?? 0))
      .replace('{returned}', this.money(this.order.refunded_amount ?? 0)).replace('{left}', this.money(this.leftToReturn));
  }

  /** @description The buyer does not want the goods that are about to be sent. */
  get isWithdrawn(): boolean {
    return this.step === 'ship' && !!this.order.withdrawal_open;
  }

  /** @description The changed price of a paid order is not paid as a whole. */
  get leavesPartUnpaid(): boolean {
    return ['ship', 'deliver'].includes(this.step) && (this.order.amount_due ?? 0) > 0;
  }

  /** @description Money of the order the shop still has. */
  get leftToReturn(): number {
    return Math.round(((this.order.paid_amount ?? this.order.final_amount ?? 0) - (this.order.refunded_amount ?? 0)) * 100) / 100;
  }

  /** @description Whether the returned amount is money the shop has. */
  get validAmount(): boolean {
    return this.step !== 'refund' || (typeof this.amount === 'number' && this.amount > 0 && this.amount <= this.leftToReturn);
  }

  /** @description An amount in the currency of the order. */
  money(value: number): string {
    return new Intl.NumberFormat(this.i18n.getDateLocale(), { style: 'currency', currency: this.order.currency ?? 'EUR', minimumFractionDigits: 2 }).format(Math.abs(value));
  }

  /** @description Goods would leave without the money although the buyer does not pay at the handover. */
  get leavesUnpaid(): boolean {
    return ['ship', 'deliver'].includes(this.step) && !this.order.paid_at_handover && !!this.order.steps?.includes('pay');
  }

  /** @description Cash on delivery / in the store arrives with the handover. */
  get asksForMoney(): boolean {
    return this.step === 'deliver' && !!this.order.paid_at_handover && !!this.order.steps?.includes('pay');
  }

  /** @description Whether there is an e-mail about the step and an address to send it to. */
  get canNotify(): boolean {
    return MAILED_STEPS.includes(this.step) && !!this.order.contact?.email;
  }

  /** @description Goods on the way do not come back to the stock by the cancellation. */
  get needsReturn(): boolean {
    return this.step === 'cancel' && this.order.status === 'shipped';
  }

  /** @description Does the step; the changed order goes to the page. */
  save(): void {
    if (this.saving || !this.valid) return;
    this.saving = true;
    this.dataHandler.post<Order>(`shop/orders/${this.order.id}/advance`, {
      step: this.step, notify: this.notify,
      ...(this.asksForNumber ? { tracking_number: this.trackingNumber.trim() || null } : {}),
      ...(this.warehouseId ? { warehouse_id: this.warehouseId } : {}),
      ...(this.onlyPart ? { items: this.lines.map(({ id, quantity }) => ({ id, quantity })) } : {}),
      ...(this.step === 'refund' ? { amount: this.amount } : {}),
      ...(this.step === 'cancel' ? { reason: this.reason.trim() || null } : {}),
      ...(this.asksForMoney ? { paid: this.paid } : {}),
      ...(this.isWithdrawn ? { withdrawn_confirmed: true } : {}),
    }).pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: order => {
        this.alert.open(this.i18n.getValue('shared.success'), this.t(this.notify ? 'step_saved_notified' : 'step_saved'), 'success');
        this.closed.emit(order);
      },
      // The message of the refusal is shown by the data handler.
      error: () => undefined,
    });
  }
}
