/**
 * @file reviews.component.ts
 * @path src/app/apps/shop/admin/reviews/reviews.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reviews the buyers wrote: the list, the detail and deleting. They cannot be written or changed here.
 * @dependencies BaseDataComponent (list, filters, record popup, deleting), reviews.config.ts
 */

import { ChangeDetectionStrategy, Component } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import * as Config from './reviews.config';

/**
 * @description Page `/admin/shop/reviews`.
 * @usage Lazy route of the e-shop administration.
 */
@Component({
  selector: 'app-shop-reviews',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, PageHeaderComponent],
  templateUrl: './reviews.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ReviewsComponent extends BaseDataComponent<any> implements Core.OnInit {
  protected override translationSection = Config.SECTION;
  override apiEndpoint = 'shop/reviews';
  override filters: Core.FilterParams = { sort_by: 'id', sort_direction: 'desc' };

  tableCaption = '';
  columns: Core.ColumnDefinition[] = [];
  toolbarButtons: Core.Button[] = [];
  /** Exported rows have the readable values of the table. */
  readonly exportRowMap = (row: { rating: number }) => this.mapListRow(row);

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router
  ) {
    super(dataHandler, cd, genericTableService);
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createReviewButtons(this.i18n);
      this.columns = Config.createReviewColumns(this.i18n);
      this.filterColumns = Config.createReviewFilterColumns(this.i18n);
      this.detailsColumns = Config.createReviewDetailsColumns(this.i18n);
      this.toolbarButtons = Config.createReviewToolbarButtons(this.i18n);
      this.cd.markForCheck();
    });
  }

  /** @description Text of the section of the page. */
  public override t(key: string): string {
    return this.i18n.getValue(`${Config.SECTION}.${key}`);
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
    // Clickable rows: the record popup, also `?record=ID` of a link or a reload.
    this.watchRecordParam();
  }

  /** @description Runs an action of the page menu. */
  override handleToolbarAction(action: string): void {
    if (action === 'toggleFilters') this.toggleFilters();
    else if (action === 'exportActiveTable') this.exportActiveTable();
  }

  override refreshData(): void { this.forceFullRefresh(this.filters); }

  /** @description Rows with the stars as a text. */
  protected override mapListRow(row: { rating: number }): any {
    return { ...row, rating_text: `${row.rating} / 5` };
  }

  /** @description The same for the detail. */
  override getItemDetails(id: number | undefined): Core.Observable<any> {
    return super.getItemDetails(id).pipe(Core.map(row => this.mapListRow(row)));
  }
}
