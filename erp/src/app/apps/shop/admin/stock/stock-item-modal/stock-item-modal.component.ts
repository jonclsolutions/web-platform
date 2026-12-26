/**
 * @file stock-item-modal.component.ts
 * @path src/app/apps/shop/admin/stock/stock-item-modal/stock-item-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window of one item of the stock: the pieces for sale / set aside / in the warehouse, the last
 *   movements and - with the permission - a correction or a write-off with its note.
 * @dependencies AdminModalComponent, stock.models.ts, API shop/stock/item, shop/stock/movements
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminDatePipe } from '../../../../../admin/shared-date/admin-date.pipe';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { ITEM_REASONS, STOCK_REASON_TONES, StockItem, StockMovement, StockPlace, reasonLabel, signedPieces, stockItemName, validPieces } from '../stock.models';
import { AsksUnsavedDirective } from '../../../../../admin/shared-forms/asks-unsaved.directive';
import { ShopWarehousesService } from '../../shared/shop-warehouses.service';
import { WarehouseSelectComponent } from '../../shared/warehouse-select/warehouse-select.component';

/**
 * @description Popup of an item of the stock.
 * @usage <app-stock-item-modal [item]="row" [canUpdate]="true" (closed)="…($event)" /> - emits true when a movement was saved.
 */
@Component({
  selector: 'app-stock-item-modal',
  standalone: true,
  imports: [AsksUnsavedDirective, FormsModule, AdminModalComponent, AdminDatePipe, WarehouseSelectComponent],
  templateUrl: './stock-item-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../../../../admin/shared-styles/badge.css', '../../shared-styles/list-page.css', '../stock-modals.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class StockItemModalComponent implements OnInit {
  /** Row of the overview; the numbers are loaded again when the window opens. */
  @Input({ required: true }) item!: StockItem;
  /** The admin may enter movements. */
  @Input() canUpdate = false;
  /** The window should close; true = the stock was changed. */
  @Output() closed = new EventEmitter<boolean>();

  /** Last movements, null = loading. */
  movements: StockMovement[] | null = null;
  /** Pieces by the place, [] = one warehouse only. */
  places: StockPlace[] = [];
  /** Chosen place, null = the main one. */
  warehouseId: number | null = null;
  readonly reasons = ITEM_REASONS;
  readonly tones = STOCK_REASON_TONES;
  readonly signed = signedPieces;
  reason = 'correction';
  pieces: number | null = null;
  note = '';
  saving = false;

  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly warehouses = inject(ShopWarehousesService);
  private readonly alert = inject(AlertDialogService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);

  ngOnInit(): void {
    const variant = this.item.variant_id ? `&variant_id=${this.item.variant_id}` : '';
    this.dataHandler.get<{ row: StockItem; places?: StockPlace[]; movements: StockMovement[] }>(`shop/stock/item?product_id=${this.item.product_id}${variant}`)
      .pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
        next: data => {
          this.item = data.row;
          this.movements = data.movements;
          this.places = data.places ?? [];
          this.cd.markForCheck();
        },
        error: () => this.closed.emit(false),
      });
  }

  /** @description Text of the section `shop-stock`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-stock.${key}`);
  }

  /** @description Name of the goods with the variant. */
  get name(): string {
    return stockItemName(this.item);
  }

  /** @description Translated name of a reason. */
  label(reason: string): string {
    return reasonLabel(this.i18n, reason);
  }

  /** @description Warehouse, order, document and note of a movement in one line. */
  sourceOf(movement: StockMovement): string {
    return [this.places.length ? movement.warehouse?.name : null, movement.order_number, movement.document, movement.note].filter(Boolean).join(' · ');
  }

  /** @description Change of the stock by the entered movement (a write-off always takes pieces out), 0 = nothing valid. */
  get change(): number {
    if (!validPieces(this.reason, this.pieces)) return 0;
    return this.reason === 'correction' ? this.pieces! : -this.pieces!;
  }

  /** @description Pieces for sale and in the warehouse where the movement happens. */
  get there(): { available: number; physical: number } {
    // The places come in the order they are used, the choice starts with the main one.
    const main = (this.warehouses.mine.find(place => place.is_main) ?? this.warehouses.mine[0])?.id;
    const place = this.places.find(item => item.id === (this.warehouseId ?? main));
    return place ? { available: place.available, physical: place.available + place.reserved } : this.item;
  }

  /** @description Pieces set aside for orders cannot be taken out - only the ones for sale. */
  get tooMany(): boolean {
    return this.there.available + this.change < 0;
  }

  /** @description Whether the movement can be saved. */
  get valid(): boolean {
    return this.change !== 0 && !this.tooMany && this.note.trim() !== '';
  }

  /** @description Saves the movement; success closes the window with a message. */
  save(): void {
    if (this.saving || !this.valid) return;
    this.saving = true;
    this.dataHandler.post<StockMovement[]>('shop/stock/movements', {
      reason: this.reason, warehouse_id: this.warehouseId, note: this.note.trim(),
      items: [{ product_id: this.item.product_id, variant_id: this.item.variant_id, pieces: this.pieces }],
    }).pipe(finalize(() => { this.saving = false; this.cd.markForCheck(); })).subscribe({
      next: () => {
        this.alert.open(this.i18n.getValue('shared.success'), this.t('movement_saved_message'), 'success');
        this.closed.emit(true);
      },
      error: err => {
        // Sold meanwhile: more pieces should be taken than there are - nothing was saved.
        if (err?.error?.error_code === 'SHOP_OUT_OF_STOCK') {
          this.alert.open(this.i18n.getValue('shared.error'), this.t('stock_error_message').replace('{item}', err.error.item).replace('{available}', String(err.error.available)), 'danger');
        }
      }
    });
  }
}
