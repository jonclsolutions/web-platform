/**
 * @file stocktake-modal.component.ts
 * @path src/app/apps/shop/admin/stocktakes/stocktake-modal/stocktake-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The counting: every number is saved at once, so several people can count and nothing is lost; closing writes
 *   the differences to the stock.
 * @note Whoever counts does not see what the system expects until the number is entered. The entered numbers are
 *   compared with the stock of that moment, so orders may go on.
 * @dependencies AdminModalComponent, ConfirmDialogService, stocktakes.models.ts, API shop/stocktakes/{id}
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, ElementRef, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import { AdminModalComponent } from '../../../../../admin/components/admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../../core/services/alert-dialog.service';
import { ConfirmDialogService } from '../../../../../core/services/confirm-dialog.service';
import { DataHandler } from '../../../../../core/services/data-handler.service';
import { PrintedTable, printTable } from '../../../../../shared/utils/print-table';
import { findByCode } from '../../shared/scan';
import { ScanAnswer, ScanFieldComponent } from '../../shared/scan-field/scan-field.component';
import { signedPieces, stockItemName } from '../../stock/stock.models';
import { Stocktake, StocktakeItem, StocktakeView, visibleItems } from '../stocktakes.models';

/** Items added to the page at once - a long list would slow a phone down. */
const PAGE = 100;

/** Goods that stopped the closing. */
interface Refused { item: string; missing: number; available: number; }

/**
 * @description Popup of a stock-taking.
 * @usage <app-stocktake-modal [stocktakeId]="3" [canUpdate]="true" (closed)="…($event)" /> - emits true when something changed.
 */
@Component({
  selector: 'app-stocktake-modal',
  standalone: true,
  imports: [FormsModule, AdminModalComponent, ScanFieldComponent],
  templateUrl: './stocktake-modal.component.html',
  styleUrls: ['../../../../../admin/shared-styles/modal.css', '../../../../../admin/shared-styles/badge.css', '../../shared-styles/list-page.css', '../../stock/stock-modals.css', './stocktake-modal.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class StocktakeModalComponent implements OnInit {
  @Input({ required: true }) stocktakeId!: number;
  /** The admin may count and close. */
  @Input() canUpdate = false;
  /** The window should close; true = something changed. */
  @Output() closed = new EventEmitter<boolean>();

  /** The stock-taking, null = loading. */
  stocktake: Stocktake | null = null;
  items: StocktakeItem[] = [];
  /** Items of the chosen view and search. */
  shown: StocktakeItem[] = [];
  /** How many of them are on the page. */
  limit = PAGE;
  view: StocktakeView = 'all';
  search = '';
  /** Goods that stopped the closing. */
  refused: Refused[] = [];
  /** Ids of the items being saved. */
  readonly pending = new Set<number>();
  busy = false;
  private changed = false;

  readonly nameOf = stockItemName;
  readonly signed = signedPieces;
  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);

  ngOnInit(): void {
    this.dataHandler.get<Stocktake>(`shop/stocktakes/${this.stocktakeId}`).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: stocktake => this.take(stocktake),
      error: () => this.closed.emit(false),
    });
  }

  /** @description Text of the section `shop-stocktakes`. */
  t(key: string): string {
    return this.i18n.getValue(`shop-stocktakes.${key}`);
  }

  /** @description Takes the stock-taking over from the API. */
  private take(stocktake: Stocktake): void {
    this.stocktake = stocktake;
    this.items = stocktake.items ?? [];
    this.filter();
  }

  /** @description Chooses the shown items again (another view or search). */
  filter(): void {
    this.shown = visibleItems(this.items, this.view, this.search);
    this.limit = PAGE;
    this.cd.markForCheck();
  }

  /** @description Shows further items. */
  showMore(): void {
    this.limit += PAGE;
  }

  /** @description Whether numbers can be entered. */
  get editable(): boolean {
    return this.canUpdate && this.stocktake?.status === 'open';
  }

  /** @description Counted items. */
  get counted(): number {
    return this.items.filter(item => item.counted !== null).length;
  }

  /** @description Counted items with a difference. */
  get differences(): number {
    return this.items.filter(item => !!item.difference).length;
  }

  /** @description "Counted 12 of 40, differences: 3". */
  get progress(): string {
    return this.t('progress').replace('{counted}', String(this.counted)).replace('{all}', String(this.items.length)).replace('{differences}', String(this.differences));
  }

  /**
   * @description Saves the entered number of an item; an empty field = not counted. A wrong or refused number returns
   *   to the stored one.
   * @param item The item.
   * @param input Its field.
   */
  save(item: StocktakeItem, input: HTMLInputElement): void {
    const text = input.value.trim();
    const counted = text === '' ? null : Number(text);
    const back = () => { input.value = item.counted === null ? '' : String(item.counted); };
    // An unreadable number leaves the value of the field empty.
    if (input.validity?.badInput || (counted !== null && (!Number.isInteger(counted) || counted < 0))) { back(); return; }
    if (counted === item.counted) return;

    this.pending.add(item.id);
    this.dataHandler.put<StocktakeItem>(`shop/stocktakes/${this.stocktakeId}/items/${item.id}`, { counted })
      .pipe(finalize(() => { this.pending.delete(item.id); this.cd.markForCheck(); })).subscribe({
        next: saved => {
          Object.assign(item, saved);
          this.changed = true;
          this.refused = [];
        },
        error: back,
      });
  }

  /** Answer to the last read code. */
  answer: ScanAnswer | null = null;
  /** Pieces read faster than they are saved, by the item. */
  private readonly scanned = new Map<number, number>();

  /** @description A read code adds one found piece to the goods. */
  scan(code: string): void {
    const item = findByCode(this.items, code);
    if (!item || item === 'ambiguous') { this.answer = { ok: false, text: this.t(item ? 'scan_ambiguous' : 'scan_unknown').replace('{code}', code) }; return; }
    const pieces = (this.scanned.get(item.id) ?? item.counted ?? 0) + 1;
    this.scanned.set(item.id, pieces);
    this.answer = { ok: true, text: this.t('scan_counted').replace('{name}', stockItemName(item)).replace('{pieces}', String(pieces)) };
    if (!this.pending.has(item.id)) this.saveScanned(item);
  }

  /** @description Saves the read pieces of an item; the ones read meanwhile follow. */
  private saveScanned(item: StocktakeItem): void {
    const counted = this.scanned.get(item.id)!;
    this.pending.add(item.id);
    this.dataHandler.put<StocktakeItem>(`shop/stocktakes/${this.stocktakeId}/items/${item.id}`, { counted }).subscribe({
      next: saved => {
        Object.assign(item, saved);
        this.changed = true;
        this.refused = [];
        this.pending.delete(item.id);
        if (this.scanned.get(item.id) === counted) this.scanned.delete(item.id);
        else this.saveScanned(item);
        this.cd.markForCheck();
      },
      error: () => {
        this.scanned.delete(item.id);
        this.pending.delete(item.id);
        this.answer = { ok: false, text: this.t('scan_failed').replace('{name}', stockItemName(item)).replace('{pieces}', String(item.counted ?? 0)) };
        this.cd.markForCheck();
      },
    });
  }

  /** @description Enter goes to the field of the next item (leaving the field saves it). */
  next(event: Event): void {
    event.preventDefault();
    const inputs = Array.from(this.host.nativeElement.querySelectorAll<HTMLInputElement>('.count-input'));
    const input = event.target as HTMLInputElement;
    const following = inputs[inputs.indexOf(input) + 1];
    if (following) { following.focus(); following.select(); } else input.blur();
  }

  /**
   * @description Prints the shown items: an open stock-taking as a sheet with an empty column for the found pieces, a finished one as its
   *   record with the differences and the place for the signatures.
   */
  print(): void {
    if (this.stocktake) printTable(this.printed(this.stocktake));
  }

  /** @description The printed list of the shown items. */
  printed(stocktake: Stocktake): PrintedTable {
    const open = stocktake.status === 'open';
    const date = (value: string | null) => (value ? new Date(value).toLocaleString(this.i18n.getDateLocale(), { dateStyle: 'medium', timeStyle: 'short' }) : '');
    return {
      title: stocktake.name,
      intro: [
        `${this.t('col_created_at')}: ${date(stocktake.created_at)}` + (stocktake.closed_at ? `, ${this.t('col_closed_at')}: ${date(stocktake.closed_at)}` : ''),
        open ? '' : `${this.t('col_status')}: ${this.t('status_' + stocktake.status)}. ${this.progress}`,
        stocktake.note ?? '',
      ],
      headers: [this.t('print_goods'), this.t('print_code'), ...(open ? [] : [this.t('print_expected')]), this.t('print_counted'), ...(open ? [] : [this.t('col_differences')])],
      rows: this.shown.map(item => [
        this.nameOf(item), item.sku ?? '', ...(open ? [] : [item.expected ?? '']), open ? '' : item.counted ?? '–',
        ...(open ? [] : [item.difference ? this.signed(item.difference) : item.counted === null ? '' : '0']),
      ]),
      outro: [this.t('print_signature')],
    };
  }

  /** @description Asks and writes the differences to the stock. */
  async close(): Promise<void> {
    if (this.busy || this.pending.size || !this.counted) return;
    const rest = this.items.length - this.counted;
    const message = this.t('close_question').replace('{differences}', String(this.differences)) + (rest ? ' ' + this.t('close_uncounted').replace('{rest}', String(rest)) : '');
    if (await this.confirm.open(this.t('btn_close'), message, { confirm: this.t('btn_close') })) this.finish('close', 'closed_message');
  }

  /** @description Asks and gives the stock-taking up. */
  async cancel(): Promise<void> {
    if (this.busy || this.pending.size) return;
    if (await this.confirm.open(this.t('btn_cancel'), this.t('cancel_question'), { confirm: this.t('btn_cancel'), cancel: this.t('btn_keep') })) this.finish('cancel', 'canceled_message');
  }

  /** @description Closes or cancels; missing pieces promised to customers are listed in the window. */
  private finish(action: 'close' | 'cancel', message: string): void {
    this.busy = true;
    this.dataHandler.post<Stocktake>(`shop/stocktakes/${this.stocktakeId}/${action}`, {}).pipe(finalize(() => { this.busy = false; this.cd.markForCheck(); })).subscribe({
      next: () => {
        this.alert.open(this.i18n.getValue('shared.success'), this.t(message), 'success');
        this.closed.emit(true);
      },
      error: err => { this.refused = err?.error?.error_code === 'SHOP_STOCKTAKE_RESERVED' ? err.error.items : []; },
    });
  }

  /** @description Closes the window; the entered numbers are stored already. */
  dismiss(): void {
    this.closed.emit(this.changed);
  }
}
