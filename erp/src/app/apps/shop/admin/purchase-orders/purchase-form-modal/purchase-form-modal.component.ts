/**
 * @file purchase-form-modal.component.ts
 * @path src/app/apps/shop/admin/purchase-orders/purchase-form-modal/purchase-form-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A new order at a supplier or its draft: the supplier, the goods with the proposed pieces, the expected day; saved as a
 *   draft, or as an order that was sent.
 * @dependencies AdminModalComponent, purchase-orders.models.ts, API shop/purchase-orders (permission shop-purchases-update)
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import { AdminIconComponent } from '../../../../../admin/components/admin-icon/admin-icon.component';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { ConfirmDialogService } from '../../../../../core/services/confirm-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { stockItemName, validPieces } from '../../stock/stock.models';
import { PurchaseGoods, PurchaseOrder, dayAhead, euro, goodsKey } from '../purchase-orders.models';
import { AsksUnsavedDirective } from '../../../../../admin/shared-forms/asks-unsaved.directive';
import { WarehouseSelectComponent } from '../../shared/warehouse-select/warehouse-select.component';

/** A line of the order. */
export interface PurchaseLine {
  /** Key of the goods ("p5", "v12"), '' = not chosen yet. */
  item: string;
  quantity: number | null;
  /** Purchase price of a piece in EUR without VAT. */
  cost: number | null;
}

/** Most goods of one order - the same limit as the API. */
const MAX_LINES = 200;

/**
 * @description Popup of a new order or a draft.
 * @usage <app-purchase-form-modal [order]="draft" (closed)="…($event)" /> - no order = a new one; emits true when something changed.
 */
@Component({
  selector: 'app-purchase-form-modal',
  standalone: true,
  imports: [AsksUnsavedDirective, FormsModule, AdminModalComponent, AdminIconComponent, WarehouseSelectComponent],
  templateUrl: './purchase-form-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../../../../admin/shared-styles/badge.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css', '../purchase-modals.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class PurchaseFormModalComponent implements OnInit {
  /** The draft with its items, null = a new order. */
  @Input() order: PurchaseOrder | null = null;
  @Output() closed = new EventEmitter<boolean>();

  suppliers: { id: number; name: string }[] = [];
  supplierId = '';
  /** Goods of the supplier with their names, null = not loaded. */
  choices: { key: string; label: string }[] | null = null;
  lines: PurchaseLine[] = [];
  expectedOn = '';
  /** Where the goods come, null = the main warehouse. */
  warehouseId: number | null = null;
  note = '';
  /** The lines were filled in by the e-shop, not by the admin. */
  proposed = false;
  saving = false;

  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);
  private readonly goods = new Map<string, PurchaseGoods>();

  ngOnInit(): void {
    this.dataHandler.getCollection<{ id: number; name: string }>('shop/purchase-orders/suppliers').pipe(takeUntilDestroyed(this.destroyRef)).subscribe(suppliers => {
      this.suppliers = suppliers;
      this.cd.markForCheck();
    });
    if (!this.order) return;
    this.supplierId = String(this.order.supplier_id ?? '');
    this.expectedOn = this.order.expected_on ?? '';
    this.note = this.order.note ?? '';
    this.warehouseId = this.order.warehouse?.id ?? null;
    this.lines = (this.order.items ?? []).map(item => ({ item: goodsKey(item), quantity: item.quantity, cost: item.unit_cost }));
    this.loadGoods(false);
  }

  /** @description Text of the section `shop-purchase-orders`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-purchase-orders.${key}`);
  }

  /**
   * @description Loads the goods of the chosen supplier.
   * @param propose The lines are filled with the proposed goods and the expected day by the longest delivery time.
   */
  loadGoods(propose = true): void {
    this.goods.clear();
    this.choices = null;
    this.proposed = false;
    if (propose) this.lines = [];
    const supplierId = this.supplierId;
    if (!supplierId) return;
    this.dataHandler.getCollection<PurchaseGoods>(`shop/purchase-orders/goods?supplier_id=${supplierId}`).pipe(takeUntilDestroyed(this.destroyRef)).subscribe(goods => {
      if (supplierId !== this.supplierId) return; // another supplier was chosen meanwhile
      goods.forEach(item => this.goods.set(goodsKey(item), item));
      this.choices = goods.map(item => ({ key: goodsKey(item), label: stockItemName(item) + (item.supplier_code || item.sku ? ` (${item.supplier_code || item.sku})` : '') }));
      if (propose) {
        const proposed = goods.filter(item => item.proposed > 0).slice(0, MAX_LINES);
        this.lines = proposed.map(item => ({ item: goodsKey(item), quantity: item.proposed, cost: item.unit_cost }));
        const days = Math.max(...proposed.map(item => item.delivery_days ?? 0), 0);
        this.expectedOn = days ? dayAhead(days) : '';
        this.proposed = proposed.length > 0;
        if (!this.lines.length) this.addLine();
      }
      this.cd.markForCheck();
    });
  }

  /** @description Adds an empty line. */
  addLine(): void {
    if (this.lines.length < MAX_LINES) this.lines = [...this.lines, { item: '', quantity: null, cost: null }];
  }

  /** @description Removes a line. */
  removeLine(index: number): void {
    this.lines = this.lines.filter((_, i) => i !== index);
  }

  /** @description Goods were chosen: their price and the smallest quantity are filled in. */
  onGoodsChange(line: PurchaseLine): void {
    const goods = this.goods.get(line.item);
    line.cost = goods?.unit_cost ?? null;
    line.quantity = goods ? goods.proposed || goods.min_quantity || line.quantity : line.quantity;
  }

  /** @description What is known about the goods of a line ("In stock 2, on the way 0, warn at 5, at least 12"). */
  hintOf(line: PurchaseLine): string {
    const goods = this.goods.get(line.item);
    if (!goods) return '';
    const text = this.t('goods_hint').replace('{available}', String(goods.available)).replace('{coming}', String(goods.on_the_way)).replace('{level}', String(goods.warning_level));
    return goods.min_quantity ? `${text} ${this.t('goods_min').replace('{min}', String(goods.min_quantity))}` : text;
  }

  /** @description Whether goods are on more lines. */
  isRepeated(line: PurchaseLine): boolean {
    return line.item !== '' && this.lines.filter(other => other.item === line.item).length > 1;
  }

  /** @description Whether the order can be saved. */
  get valid(): boolean {
    return !!this.supplierId && this.choices !== null && this.lines.length > 0 && this.lines.every(line => this.goods.has(line.item) && !this.isRepeated(line)
      && validPieces('receipt', line.quantity) && (line.cost === null || (typeof line.cost === 'number' && line.cost >= 0)));
  }

  /** @description Price of the whole order. */
  get total(): string {
    return euro(this.i18n, this.lines.reduce((sum, line) => sum + (line.quantity ?? 0) * (line.cost ?? 0), 0));
  }

  /**
   * @description Saves the order.
   * @param ordered True = it was sent to the supplier.
   */
  save(ordered: boolean): void {
    if (this.saving || !this.valid) return;
    this.saving = true;
    const body = {
      supplier_id: Number(this.supplierId), ordered, expected_on: this.expectedOn || null, warehouse_id: this.warehouseId, note: this.note.trim() || null,
      items: this.lines.map(line => {
        const goods = this.goods.get(line.item)!;
        return { product_id: goods.product_id, variant_id: goods.variant_id, quantity: line.quantity, unit_cost: line.cost };
      }),
    };
    const request = this.order
      ? this.dataHandler.put<PurchaseOrder>(`shop/purchase-orders/${this.order.id}`, body)
      : this.dataHandler.post<PurchaseOrder>('shop/purchase-orders', body);
    request.pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: () => {
        this.alert.open(this.i18n.getValue('shared.success'), this.t(ordered ? 'ordered_message' : 'draft_message'), 'success');
        this.closed.emit(true);
      },
      // The message of the refusal is shown by the data handler; the entered lines stay.
      error: () => undefined,
    });
  }

  /** @description Asks and deletes the draft. */
  async remove(): Promise<void> {
    if (!this.order || this.saving) return;
    if (!await this.confirm.open(this.t('btn_delete'), this.t('delete_question'), { confirm: this.t('btn_delete') })) return;
    this.saving = true;
    this.dataHandler.delete(`shop/purchase-orders/${this.order.id}`).pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: () => this.closed.emit(true),
      error: () => undefined,
    });
  }
}
