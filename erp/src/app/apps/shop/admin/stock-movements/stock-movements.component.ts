/**
 * @file stock-movements.component.ts
 * @path src/app/apps/shop/admin/stock-movements/stock-movements.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The book of stock movements: every piece that came in or left, why, with which order or document and
 *   who entered it. Read only - a mistake is corrected by another movement on the page Stock.
 * @dependencies BaseDataComponent (list, filters), stock-movements.config.ts, API shop/stock/movements
 *   (permission shop-stock-view)
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { combineLatest } from 'rxjs';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { StockMovement, reasonLabel, signedPieces, stockItemName } from '../stock/stock.models';
import * as Config from './stock-movements.config';
import { ShopWarehousesService } from '../shared/shop-warehouses.service';

/**
 * @description Page `/admin/shop/stock-movements`.
 * @usage Lazy route of the e-shop administration.
 */
@Component({
  selector: 'app-shop-stock-movements',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, PageHeaderComponent],
  templateUrl: './stock-movements.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class StockMovementsComponent extends BaseDataComponent<any> implements Core.OnInit {
  protected override translationSection = 'shop-stock-movements';
  override apiEndpoint = 'shop/stock/movements';
  override filters: Core.FilterParams = { sort_by: 'id', sort_direction: 'desc' };

  tableCaption = '';
  columns: Core.ColumnDefinition[] = [];
  toolbarButtons: Core.Button[] = [];
  /** Exported rows have the readable values of the table. */
  readonly exportRowMap = (row: StockMovement) => this.mapListRow(row);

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
      this.columns = warehouses.withColumn(Config.createMovementColumns(this.i18n));
      this.filterColumns = warehouses.withFilter(Config.createMovementFilterColumns(this.i18n));
      this.detailsColumns = Config.createMovementDetailsColumns(this.i18n);
      this.toolbarButtons = Config.createMovementToolbarButtons(this.i18n);
      this.cd.markForCheck();
    });
  }

  /** @description Text of the section of the page. */
  public override t(key: string): string {
    return this.i18n.getValue(`shop-stock-movements.${key}`);
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
  }

  /** @description Runs an action of the page menu. */
  override handleToolbarAction(action: string): void {
    if (action === 'toggleFilters') this.toggleFilters();
    else if (action === 'exportActiveTable') this.exportActiveTable();
  }

  override refreshData(): void { this.forceFullRefresh(this.filters); }

  /** @description The row holds everything - the popup needs no other request. */
  override handleViewDetails(item: StockMovement): void {
    this.selectedItemForDetails = item;
    this.showDetails = true;
    this.cd.markForCheck();
  }

  /** @description Readable values: name with the variant, reason, signed pieces, the order / document / note. */
  protected override mapListRow(row: StockMovement): StockMovement {
    return {
      ...row,
      item_name: stockItemName(row),
      reason_label: reasonLabel(this.i18n, row.reason),
      pieces_label: signedPieces(row.pieces),
      source: [row.order_number, row.document, row.note].filter(Boolean).join(' · '),
    } as StockMovement;
  }
}
