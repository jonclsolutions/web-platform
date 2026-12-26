/**
 * @file stocktakes.component.ts
 * @path src/app/apps/shop/admin/stocktakes/stocktakes.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Stock-takings: the list with their progress; a row opens the counting, "Add" starts a new one.
 * @dependencies BaseDataComponent (list, filters), stocktakes.config.ts, StocktakeModalComponent, StocktakeStartModalComponent,
 *   API shop/stocktakes (permissions shop-stock-view / -update)
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { combineLatest } from 'rxjs';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { StocktakeModalComponent } from './stocktake-modal/stocktake-modal.component';
import { StocktakeStartModalComponent } from './stocktake-start-modal/stocktake-start-modal.component';
import { Stocktake } from './stocktakes.models';
import * as Config from './stocktakes.config';
import { ShopWarehousesService } from '../shared/shop-warehouses.service';

/**
 * @description Page `/admin/shop/stocktakes`.
 * @usage Lazy route of the e-shop administration.
 */
@Component({
  selector: 'app-shop-stocktakes',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, PageHeaderComponent, StocktakeModalComponent, StocktakeStartModalComponent],
  templateUrl: './stocktakes.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class StocktakesComponent extends BaseDataComponent<any> implements Core.OnInit {
  protected override translationSection = 'shop-stocktakes';
  override apiEndpoint = 'shop/stocktakes';
  override filters: Core.FilterParams = { sort_by: 'id', sort_direction: 'desc' };

  tableCaption = '';
  columns: Core.ColumnDefinition[] = [];
  toolbarButtons: Core.Button[] = [];
  /** Exported rows have the readable values of the table. */
  readonly exportRowMap = (row: Stocktake) => this.mapListRow(row);
  /** Stock-taking whose window is open. */
  openedId: number | null = null;
  /** The window of a new stock-taking is open. */
  showStart = false;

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
      this.columns = warehouses.withColumn(Config.createStocktakeColumns(this.i18n));
      this.filterColumns = warehouses.withFilter(Config.createStocktakeFilterColumns(this.i18n));
      this.detailsColumns = Config.createStocktakeDetailsColumns(this.i18n);
      this.toolbarButtons = Config.createStocktakeToolbarButtons(this.i18n, this.canUpdate);
      this.cd.markForCheck();
    });
  }

  /** @description Whether the admin may count and close. */
  get canUpdate(): boolean {
    return this.permissionService.hasPermission('shop-stock-update');
  }

  /** @description Text of the section of the page. */
  public override t(key: string): string {
    return this.i18n.getValue(`shop-stocktakes.${key}`);
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
  }

  /** @description Runs an action of the page menu. */
  override handleToolbarAction(action: string): void {
    if (action === 'toggleFilters') this.toggleFilters();
    else if (action === 'exportActiveTable') this.exportActiveTable();
    else if (action === 'handleCreateFormOpened' && this.canUpdate) { this.showStart = true; this.cd.markForCheck(); }
  }

  override refreshData(): void { this.forceFullRefresh(this.filters); }

  /** @description Rows get the translated state and the progress ("12 / 40"). */
  protected override mapListRow(row: Stocktake): Stocktake {
    return { ...row, status_label: this.t(`status_${row.status}`), progress: `${row.counted_count} / ${row.items_count}` } as Stocktake;
  }

  /** @description Opens the window of a stock-taking. */
  openStocktake(stocktake: Stocktake): void {
    this.openedId = stocktake.id;
    this.cd.markForCheck();
  }

  /** @description Closes the window of a stock-taking; `changed` = its numbers in the list are old. */
  closeStocktake(changed: boolean): void {
    this.openedId = null;
    if (changed) this.refreshData();
    this.cd.markForCheck();
  }

  /** @description Closes the window of a new stock-taking; a started one opens at once. */
  startClosed(id: number | null): void {
    this.showStart = false;
    if (id) {
      this.openedId = id;
      this.refreshData();
    }
    this.cd.markForCheck();
  }
}
