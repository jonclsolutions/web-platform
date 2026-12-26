/**
 * @file stock-receipt-modal.component.ts
 * @path src/app/apps/shop/admin/stock/stock-receipt-modal/stock-receipt-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Receipt of goods: several items of one delivery with their pieces and purchase prices, the number of
 *   the document and a note. The same window moves goods from one warehouse to another. All items are saved together or none of them.
 * @dependencies AdminModalComponent, stock.models.ts, API shop/stock (goods), shop/stock/movements, shop/stock/transfers
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { Observable, finalize, map } from 'rxjs';
import { AdminIconComponent } from '../../../../../admin/components/admin-icon/admin-icon.component';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { PermissionService } from '../../../../../core/auth/services/permission.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { GoodsPickerComponent, PickedGoods } from '../../shared/goods-picker/goods-picker.component';
import { findByCode } from '../../shared/scan';
import { ScanAnswer, ScanFieldComponent } from '../../shared/scan-field/scan-field.component';
import { StockItem, stockItemName, validPieces } from '../stock.models';
import { AsksUnsavedDirective } from '../../../../../admin/shared-forms/asks-unsaved.directive';
import { ShopWarehousesService } from '../../shared/shop-warehouses.service';
import { WarehouseSelectComponent } from '../../shared/warehouse-select/warehouse-select.component';

/** A line of the receipt. */
export interface ReceiptLine {
  /** Key of the goods ("p5", "v12"), '' = not chosen yet. */
  item: string;
  pieces: number | null;
  /** Purchase price of a piece in EUR without VAT. */
  cost: number | null;
}

/** A receipt from a supplier, or a transfer between two warehouses. */
export type ReceiptMode = 'receipt' | 'transfer';

/** Most items of one receipt - the same limit as the API. */
const MAX_LINES = 200;

/** Goods offered for a typed text. */
const OFFERED = 20;

/** Offered goods. */
interface ReceiptGoods extends PickedGoods { item: StockItem; }

/**
 * @description Popup of a receipt of goods.
 * @usage <app-stock-receipt-modal mode="transfer" (closed)="…($event)" /> - emits true when the goods were received / moved.
 */
@Component({
  selector: 'app-stock-receipt-modal',
  standalone: true,
  imports: [AsksUnsavedDirective, FormsModule, AdminModalComponent, AdminIconComponent, GoodsPickerComponent, ScanFieldComponent, WarehouseSelectComponent],
  templateUrl: './stock-receipt-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../shared-styles/list-page.css', '../stock-modals.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class StockReceiptModalComponent implements OnInit {
  @Input() mode: ReceiptMode = 'receipt';
  /** The window should close; true = goods were received. */
  @Output() closed = new EventEmitter<boolean>();

  /** Where the goods come (null = the main warehouse) and, of a transfer, where they are taken. */
  warehouseId: number | null = null;
  fromId: number | null = null;
  lines: ReceiptLine[] = [{ item: '', pieces: null, cost: null }];
  document = '';
  note = '';
  /** The purchase prices are saved to the products as well. */
  updateCost = true;
  saving = false;

  readonly i18n = inject(AdminLocalizationService);
  /** Whether the person sees the purchase prices. */
  private readonly mayCosts = inject(PermissionService).hasPermission('shop-costs-view');
  /** Goods may be moved also from the places the account does not work in. */
  readonly movesAnywhere = inject(PermissionService).hasPermission('shop-stock-transfers');
  private readonly dataHandler = inject(DataHandler);
  private readonly warehouses = inject(ShopWarehousesService);
  private readonly alert = inject(AlertDialogService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);
  /** Goods of the lines. */
  private readonly items = new Map<string, StockItem>();
  /** Goods of the read codes. */
  private readonly codes = new Map<string, StockItem | null | 'ambiguous'>();

  /** @description A transfer starts with the main warehouse (or the first one of the account) and the first other place. */
  ngOnInit(): void {
    if (this.mode !== 'transfer') return;
    const mine = this.warehouses.mine;
    this.fromId = (mine.find(place => place.is_main) ?? mine[0])?.id ?? null;
    this.warehouseId = this.warehouses.places.find(place => place.id !== this.fromId)?.id ?? null;
  }

  /** @description Whether the purchase prices are entered: with the permission, at a receipt. */
  get seesCosts(): boolean {
    return this.mayCosts && this.mode === 'receipt';
  }

  /** @description Text of a receipt, or the one of a transfer. */
  m(key: string): string {
    return this.t(`${this.mode}_${key}`);
  }

  /** @description A transfer needs two different places. */
  get samePlace(): boolean {
    return this.mode === 'transfer' && this.fromId === this.warehouseId;
  }

  /** @description Which goods are offered: of a transfer the ones in the place they are taken from, of a receipt all. */
  private get offer(): string {
    const place = this.mode === 'transfer' ? this.fromId : this.warehouseId;
    return `&purpose=${this.mode}${place ? `&warehouse_id=${place}` : ''}`;
  }

  /** @description Goods of the picker for a typed text with the pieces in the place. */
  readonly searchGoods = (text: string): Observable<ReceiptGoods[]> =>
    this.dataHandler.getInBackground<StockItem[]>(`shop/stock?per_page=${OFFERED}${this.offer}&search=${encodeURIComponent(text)}`)
      .pipe(map(items => items.map(item => ({ item, label: this.labelOf(item), note: this.t('picker_pieces').replace('{pieces}', String(item.available)) }))));

  /** @description Name of the goods with the code. */
  private labelOf(item: StockItem): string {
    return stockItemName(item) + (item.sku ? ` (${item.sku})` : '');
  }

  /** @description Name of the goods of a line, '' = not chosen yet. */
  nameOf(line: ReceiptLine): string {
    const item = this.items.get(line.item);
    return item ? this.labelOf(item) : '';
  }

  /** @description The goods of a line were chosen. */
  choose(line: ReceiptLine, goods: ReceiptGoods): void {
    this.items.set(goods.item.id, goods.item);
    line.item = goods.item.id;
  }

  /** @description Text of the section `shop-stock`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-stock.${key}`);
  }

  /** Answer to the last read code. */
  answer: ScanAnswer | null = null;

  /** @description A read code is looked up once; the next reading of it needs no request. */
  scan(code: string): void {
    const key = `${this.fromId ?? ''}:${code}`; // another place has other goods
    const known = this.codes.get(key);
    if (known !== undefined) { this.addScanned(code, known); return; }
    this.dataHandler.getInBackground<StockItem[]>(`shop/stock?per_page=2${this.offer}&code=${encodeURIComponent(code)}`).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: items => {
        const item = findByCode(items, code);
        this.codes.set(key, item);
        this.addScanned(code, item);
      },
      error: () => this.addScanned(code, null),
    });
  }

  /** @description A read code adds a piece to its line, or a new line with one piece. */
  private addScanned(code: string, item: StockItem | null | 'ambiguous'): void {
    this.cd.markForCheck();
    if (!item || item === 'ambiguous') { this.answer = { ok: false, text: this.t(item ? 'scan_ambiguous' : 'scan_unknown').replace('{code}', code) }; return; }
    this.items.set(item.id, item);
    let line = this.lines.find(other => other.item === item.id);
    if (line) line.pieces = (line.pieces ?? 0) + 1;
    else {
      const empty = this.lines.find(other => other.item === '' && other.pieces === null);
      if (!empty && this.lines.length >= MAX_LINES) { this.answer = { ok: false, text: this.t('scan_full').replace('{count}', String(MAX_LINES)) }; return; }
      line = { item: item.id, pieces: 1, cost: null };
      if (empty) Object.assign(empty, line); else this.lines = [...this.lines, line];
    }
    this.answer = { ok: true, text: this.t('scan_added').replace('{name}', stockItemName(item)).replace('{pieces}', String(line.pieces)) };
  }

  /** @description Adds an empty line. */
  addLine(): void {
    if (this.lines.length < MAX_LINES) this.lines = [...this.lines, { item: '', pieces: null, cost: null }];
  }

  /** @description Removes a line; the last one stays. */
  removeLine(index: number): void {
    if (this.lines.length > 1) this.lines = this.lines.filter((_, i) => i !== index);
  }

  /** @description Whether goods are on more lines - pieces would be received twice by mistake. */
  isRepeated(line: ReceiptLine): boolean {
    return line.item !== '' && this.lines.filter(other => other.item === line.item).length > 1;
  }

  /** @description Whether a line can be saved. */
  private isValid(line: ReceiptLine): boolean {
    return this.items.has(line.item) && !this.isRepeated(line) && validPieces('receipt', line.pieces)
      && (line.cost === null || (typeof line.cost === 'number' && line.cost >= 0));
  }

  /** @description Whether the receipt can be saved. */
  get valid(): boolean {
    return !this.samePlace && this.lines.every(line => this.isValid(line));
  }

  /** @description Saves the receipt; success closes the window with a message. */
  save(): void {
    if (this.saving || !this.valid) return;
    this.saving = true;
    const goods = this.lines.map(line => ({ item: this.items.get(line.item)!, line })).map(({ item, line }) => ({ product_id: item.product_id, variant_id: item.variant_id, pieces: line.pieces, unit_cost: line.cost }));
    const papers = { document: this.document.trim() || null, note: this.note.trim() || null };
    const request = this.mode === 'transfer'
      ? this.dataHandler.post('shop/stock/transfers', { from: this.fromId, to: this.warehouseId, ...papers, items: goods.map(({ product_id, variant_id, pieces }) => ({ product_id, variant_id, pieces })) })
      : this.dataHandler.post('shop/stock/movements', { reason: 'receipt', warehouse_id: this.warehouseId, ...papers, update_cost: this.updateCost, items: goods });
    request.pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: () => {
        this.alert.open(this.i18n.getValue('shared.success'), this.m('saved_message'), 'success');
        this.closed.emit(true);
      },
      // The other refusals are shown by the data handler; the entered lines stay.
      error: err => {
        if (err?.error?.error_code === 'SHOP_OUT_OF_STOCK') {
          this.alert.open(this.i18n.getValue('shared.error'), this.t('transfer_error_message').replace('{item}', err.error.item).replace('{available}', String(err.error.available)), 'danger');
        }
      },
    });
  }
}
