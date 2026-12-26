/**
 * @file order-packing-modal.component.ts
 * @path src/app/apps/shop/admin/orders/order-packing-modal/order-packing-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window of the packing of the selected orders: which of them are packed now, the printed picking list and packing slips. Orders that should wait are not ticked.
 * @dependencies packing.models.ts, print-table.ts, AdminModalComponent
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import type { BadgeTones } from '../../../../../admin/components/builders/badge-tones';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { printTable } from '../../../../../shared/utils/print-table';
import { PACKING_URL, PackedOrder, PackingData, packingSlip, pickingList, waitingPieces } from '../packing.models';

/** Most orders of one request (AdvanceOrdersRequest::MAX of the API). */
const MAX_ORDERS = 100;

/**
 * @description Popup of the packing.
 * @usage <app-order-packing-modal [ids]="[1, 2]" (closed)="…" />
 */
@Component({
  selector: 'app-order-packing-modal',
  standalone: true,
  imports: [AdminModalComponent],
  templateUrl: './order-packing-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../../../../admin/shared-styles/badge.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css', './order-packing-modal.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class OrderPackingModalComponent implements OnInit {
  /** Selected orders. */
  @Input({ required: true }) ids: number[] = [];
  @Output() closed = new EventEmitter<void>();

  /** The orders, null = loading. */
  data: PackingData | null = null;
  /** Ids of the orders that are packed. */
  readonly chosen = new Set<number>();
  readonly tones: BadgeTones = { ready: 'success', unpaid: 'warning', due: 'warning', withdrawn: 'danger', nothing: 'neutral' };
  readonly piecesOf = waitingPieces;

  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);

  ngOnInit(): void {
    this.dataHandler.post<PackingData>(PACKING_URL, { ids: this.ids.slice(0, MAX_ORDERS) }).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: data => {
        this.data = data;
        data.orders.filter(order => order.state === 'ready').forEach(order => this.chosen.add(order.id));
        this.cd.markForCheck();
      },
      // The message is shown by the data handler.
      error: () => this.closed.emit(),
    });
  }

  /** @description Text of the section `shop-orders`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-orders.${key}`);
  }

  /** @description Orders above the limit are left out - and told. */
  get tooMany(): string {
    return this.ids.length > MAX_ORDERS ? this.t('pack_too_many').replace('{count}', String(MAX_ORDERS)) : '';
  }

  /** @description Ticks an order or leaves it out. */
  toggle(order: PackedOrder): void {
    if (!this.chosen.delete(order.id)) this.chosen.add(order.id);
  }

  /** @description The ticked orders. */
  private get packed(): PackedOrder[] {
    return (this.data?.orders ?? []).filter(order => this.chosen.has(order.id));
  }

  /** @description Prints the picking list. */
  printList(): void {
    if (this.packed.length) printTable(pickingList(this.packed, this.i18n));
  }

  /** @description Prints a slip for every order, each on its own page. */
  printSlips(): void {
    printTable(...this.packed.map(order => packingSlip(order, this.data!.company, this.i18n.getDateLocale())));
  }
}
