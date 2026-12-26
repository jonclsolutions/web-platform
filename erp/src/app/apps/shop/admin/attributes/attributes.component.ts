/**
 * @file attributes.component.ts
 * @path src/app/apps/shop/admin/attributes/attributes.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description List of the attributes the variants differ in (colour, size) and their values.
 * @dependencies BaseDataComponent, AttributeModalComponent, attributes.config, API shop/attributes, permissions shop-products-*
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { ResourceCacheService } from '../../../../core/services/resource-cache.service';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { AttributeClosing, AttributeModalComponent } from './attribute-modal/attribute-modal.component';
import { ATTRIBUTES_CACHE_KEY, ShopAttribute } from './attributes.models';
import * as Config from './attributes.config';

/**
 * @description Page `/admin/shop/attributes`.
 * @usage Lazy route of the e-shop administration.
 */
@Component({
  selector: 'app-shop-attributes',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, PageHeaderComponent, AttributeModalComponent],
  templateUrl: './attributes.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class AttributesComponent extends BaseDataComponent<any> implements Core.OnInit {
  protected override translationSection = 'shop-attributes';
  override apiEndpoint = 'shop/attributes';
  override filters: Core.FilterParams = { sort_by: 'id', sort_direction: 'asc' };

  tableCaption = '';
  columns: Core.ColumnDefinition[] = [];
  toolbarButtons: Core.Button[] = [];
  /** Exported rows have the readable values of the table. */
  readonly exportRowMap = (row: ShopAttribute) => this.mapListRow(row);
  /** The opened attribute, `new` = a new one. */
  opened: ShopAttribute | 'new' | null = null;
  private readonly cache = inject(ResourceCacheService);

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router
  ) {
    super(dataHandler, cd, genericTableService);
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.columns = Config.createAttributeColumns(this.i18n);
      this.filterColumns = Config.createAttributeFilterColumns(this.i18n);
      this.detailsColumns = Config.createAttributeDetailsColumns(this.i18n);
      this.toolbarButtons = Config.createAttributeToolbarButtons(this.i18n, this.permissionService.hasPermission('shop-products-create'));
      this.cd.markForCheck();
    });
  }

  /** @description Text of the section of the page. */
  public override t(key: string): string {
    return this.i18n.getValue(`shop-attributes.${key}`);
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
  }

  /** @description Runs an action of the page menu. */
  override handleToolbarAction(action: string): void {
    if (action === 'toggleFilters') this.toggleFilters();
    else if (action === 'exportActiveTable') this.exportActiveTable();
    else if (action === 'handleCreateFormOpened') this.open('new');
  }

  /** @description Reloads the list; the form of a product offers the attributes as they are now. */
  override refreshData(): void {
    this.cache.invalidate(ATTRIBUTES_CACHE_KEY);
    this.forceFullRefresh(this.filters);
  }

  /** @description Rows get their values in one text. */
  protected override mapListRow(row: ShopAttribute): any {
    return { ...row, values_label: row.values.map(value => value.name).join(', ') };
  }

  /** @description Opens the window of an attribute. */
  open(attribute: ShopAttribute | 'new'): void {
    this.opened = attribute;
    this.cd.markForCheck();
  }

  /** @description Closes the window; after a change the list is loaded again. */
  close(closing: AttributeClosing): void {
    this.opened = null;
    if (closing.saved || closing.deleted) this.refreshData();
    this.cd.markForCheck();
  }
}
