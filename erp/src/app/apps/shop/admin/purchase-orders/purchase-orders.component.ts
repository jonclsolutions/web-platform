/**
 * @file purchase-orders.component.ts
 * @path src/app/apps/shop/admin/purchase-orders/purchase-orders.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Orders at the suppliers: the list; a draft opens its form, a sent order its window with the receipt of the goods.
 * @note `?preset=late` (link of the notification) shows the orders whose goods did not come by the expected day.
 * @dependencies BaseDataComponent, purchase-orders.config.ts, PurchaseFormModalComponent, PurchaseOrderModalComponent, API
 *   shop/purchase-orders (permissions shop-purchases-view / -update, receipt shop-stock-update)
 */

import { ChangeDetectionStrategy, Component, DestroyRef, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { combineLatest } from 'rxjs';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { PurchaseFormModalComponent } from './purchase-form-modal/purchase-form-modal.component';
import { PurchaseOrderModalComponent } from './purchase-order-modal/purchase-order-modal.component';
import { PurchaseOrder, dayText, euro } from './purchase-orders.models';
import * as Config from './purchase-orders.config';
import { ShopWarehousesService } from '../shared/shop-warehouses.service';

/**
 * @description Page `/admin/shop/purchase-orders`.
 * @usage Lazy route of the e-shop administration.
 */
@Component({
  selector: 'app-shop-purchase-orders',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, PageHeaderComponent, PurchaseFormModalComponent, PurchaseOrderModalComponent],
  templateUrl: './purchase-orders.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class PurchaseOrdersComponent extends BaseDataComponent<any> implements Core.OnInit {
  protected override translationSection = 'shop-purchase-orders';
  protected override readonly linkPresets = ['late'];
  override apiEndpoint = 'shop/purchase-orders';
  override filters: Core.FilterParams = { sort_by: 'id', sort_direction: 'desc' };

  tableCaption = '';
  columns: Core.ColumnDefinition[] = [];
  toolbarButtons: Core.Button[] = [];
  /** Exported rows have the readable values of the table. */
  readonly exportRowMap = (row: PurchaseOrder) => this.mapListRow(row);
  /** The opened order with its items. */
  opened: PurchaseOrder | null = null;
  /** The window of a new order is open. */
  creating = false;
  private readonly destroy = inject(DestroyRef);

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router
  ) {
    super(dataHandler, cd, genericTableService);
    const warehouses = inject(ShopWarehousesService);
    combineLatest([this.i18n.translations$, warehouses.places$]).pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.columns = warehouses.withColumn(Config.createPurchaseColumns(this.i18n));
      this.filterColumns = warehouses.withFilter(Config.createPurchaseFilterColumns(this.i18n));
      this.detailsColumns = Config.createPurchaseDetailsColumns(this.i18n);
      this.toolbarButtons = Config.createPurchaseToolbarButtons(this.i18n, this.canUpdate);
      this.cd.markForCheck();
    });
  }

  /** @description Whether the admin may order. */
  get canUpdate(): boolean {
    return this.permissionService.hasPermission('shop-purchases-update');
  }

  /** @description Whether the admin may receive goods to the stock. */
  get canReceive(): boolean {
    return this.permissionService.hasPermission('shop-stock-update');
  }

  /** @description Text of the section of the page. */
  public override t(key: string): string {
    return this.i18n.getValue(`shop-purchase-orders.${key}`);
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
  }

  /** @description Runs an action of the page menu. */
  override handleToolbarAction(action: string): void {
    if (action === 'toggleFilters') this.toggleFilters();
    else if (action === 'exportActiveTable') this.exportActiveTable();
    else if (action === 'handleCreateFormOpened' && this.canUpdate) { this.creating = true; this.cd.markForCheck(); }
  }

  override refreshData(): void { this.forceFullRefresh(this.filters); }

  /** @description Rows get the translated state, the received pieces ("4 / 10"), the day and the price. */
  protected override mapListRow(row: PurchaseOrder): PurchaseOrder {
    return {
      ...row, status_label: this.t(`status_${row.status}`), progress: `${row.received_pieces} / ${row.pieces}`,
      expected_label: dayText(this.i18n, row.expected_on), cost_label: euro(this.i18n, row.total_cost),
    } as PurchaseOrder;
  }

  /** @description Loads an order and opens its window. */
  openOrder(order: PurchaseOrder): void {
    this.dataHandler.get<PurchaseOrder>(`shop/purchase-orders/${order.id}`).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: full => { this.opened = full; this.cd.markForCheck(); },
      // The message is shown by the data handler.
      error: () => undefined,
    });
  }

  /** @description Closes the windows; `changed` = the list is loaded again. */
  closeWindows(changed: boolean): void {
    this.opened = null;
    this.creating = false;
    if (changed) this.refreshData();
    this.cd.markForCheck();
  }
}
