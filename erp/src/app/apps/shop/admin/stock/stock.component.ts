/**
 * @file stock.component.ts
 * @path src/app/apps/shop/admin/stock/stock.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Stock of everything that is sold: pieces for sale, set aside for orders and in the warehouse. A
 *   row opens the window of the item (last movements, correction, write-off); a receipt and a transfer between warehouses have their own window.
 * @note `?preset=low_stock` shows only the goods to be ordered.
 * @dependencies BaseDataComponent (list, filters), stock.config.ts, StockItemModalComponent, StockReceiptModalComponent,
 *   API shop/stock (permissions shop-stock-view / -update)
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { combineLatest } from 'rxjs';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { StockItemModalComponent } from './stock-item-modal/stock-item-modal.component';
import { ReceiptMode, StockReceiptModalComponent } from './stock-receipt-modal/stock-receipt-modal.component';
import { StockItem } from './stock.models';
import * as Config from './stock.config';
import { ShopWarehousesService } from '../shared/shop-warehouses.service';

/**
 * @description Page `/admin/shop/stock`.
 * @usage Lazy route of the e-shop administration.
 */
@Component({
  selector: 'app-shop-stock',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, PageHeaderComponent, StockItemModalComponent, StockReceiptModalComponent],
  templateUrl: './stock.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class StockComponent extends BaseDataComponent<any> implements Core.OnInit {
  protected override translationSection = 'shop-stock';
  protected override readonly linkPresets = ['low_stock'];
  override apiEndpoint = 'shop/stock';
  override filters: Core.FilterParams = { sort_by: 'product_name', sort_direction: 'asc' };

  tableCaption = '';
  columns: Core.ColumnDefinition[] = [];
  toolbarButtons: Core.Button[] = [];
  /** Exported rows have the readable values of the table. */
  readonly exportRowMap = (row: StockItem) => this.mapListRow(row);
  /** Item whose window is open. */
  openedItem: StockItem | null = null;
  /** The window of a receipt or of a transfer between two places is open. */
  receiptMode: ReceiptMode | null = null;

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router
  ) {
    super(dataHandler, cd, genericTableService);
    const warehouses = inject(ShopWarehousesService);
    combineLatest([this.i18n.translations$, warehouses.places$]).pipe(takeUntilDestroyed()).subscribe(([, places]) => {
      this.tableCaption = this.t('table_header');
      this.columns = Config.createStockColumns(this.i18n);
      this.filterColumns = warehouses.withFilter(Config.createStockFilterColumns(this.i18n));
      this.detailsColumns = Config.createStockDetailsColumns(this.i18n);
      this.toolbarButtons = Config.createStockToolbarButtons(this.i18n, this.canUpdate, this.canTransfer && places.length > 0);
      this.cd.markForCheck();
    });
  }

  /** @description Whether the admin may enter movements. */
  get canUpdate(): boolean {
    return this.permissionService.hasPermission('shop-stock-update');
  }

  /** @description Whether the admin may move goods between warehouses. */
  get canTransfer(): boolean {
    return this.canUpdate || this.permissionService.hasPermission('shop-stock-transfers');
  }

  /** @description Text of the section of the page. */
  public override t(key: string): string {
    return this.i18n.getValue(`shop-stock.${key}`);
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
  }

  /** @description Runs an action of the page menu. */
  override handleToolbarAction(action: string): void {
    if (action === 'toggleFilters') this.toggleFilters();
    else if (action === 'exportActiveTable') this.exportActiveTable();
    else if ((action === 'openReceipt' && this.canUpdate) || (action === 'openTransfer' && this.canTransfer)) {
      this.receiptMode = action === 'openReceipt' ? 'receipt' : 'transfer';
      this.cd.markForCheck();
    }
  }

  override refreshData(): void { this.forceFullRefresh(this.filters); }

  /** @description Rows get their state: not on sale, sold out, to be ordered, fine. */
  protected override mapListRow(row: StockItem): StockItem {
    const state = !row.is_active ? 'inactive' : row.available <= 0 ? 'sold_out' : row.low ? 'low' : 'ok';
    return { ...row, state, state_label: this.t(`state_${state}`) };
  }

  /** @description Opens the window of an item. */
  openItem(item: StockItem): void {
    this.openedItem = item;
    this.cd.markForCheck();
  }

  /** @description Closes the windows; `changed` = a movement was saved, the list is loaded again. */
  closeWindows(changed: boolean): void {
    this.openedItem = null;
    this.receiptMode = null;
    if (changed) this.refreshData();
    this.cd.markForCheck();
  }
}
