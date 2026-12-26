/**
 * @file manufacturers.component.ts
 * @path src/app/apps/shop/admin/manufacturers/manufacturers.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manufacturers of the goods: what the EU rules on product safety want on the page of a product.
 *   The responsible person is asked for only when the manufacturer is outside the EU.
 * @dependencies BaseDataComponent, manufacturers.config, ResourceCacheService (the choice in the form of a product),
 *   API shop/manufacturers, permissions shop-products-*
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { ResourceCacheService } from '../../../../core/services/resource-cache.service';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import * as Config from './manufacturers.config';

@Component({
  selector: 'app-manufacturers',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, PageHeaderComponent],
  templateUrl: './manufacturers.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ManufacturersComponent extends BaseDataComponent<any> implements Core.OnInit {
  protected override translationSection: string = Config.SECTION;
  override apiEndpoint: string = 'shop/manufacturers';

  tableCaption = '';
  manufacturerColumns: Core.ColumnDefinition[] = [];
  trashManufacturerColumns: Core.ColumnDefinition[] = [];
  /** Fields of the open form (without the responsible person for a manufacturer in the EU). */
  shownFields: Core.InputDefinition[] = [];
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
      this.buttons = Config.createManufacturerButtons(this.i18n);
      this.formFields = Config.createManufacturerFormFields(this.i18n);
      this.showPerson(false);
      this.manufacturerColumns = Config.createManufacturerColumns(this.i18n);
      this.trashManufacturerColumns = Config.createManufacturerTrashColumns(this.i18n);
      this.filterColumns = Config.createManufacturerFilterColumns(this.i18n);
      this.detailsColumns = Config.createManufacturerDetailsColumns(this.i18n);
      this.cd.markForCheck();
    });
  }

  /** @description Text of the page. */
  public override t(key: string): string {
    return this.i18n.getValue(`${Config.SECTION}.${key}`);
  }

  /** @description Toolbar by permission and view (active / trash, filters open). */
  get toolbarButtons(): Core.Button[] {
    return Config.createManufacturerToolbarButtons(this.i18n).map(button => {
      const allowed = !button.permission || this.permissionService.hasPermission(button.permission);
      switch (button.action) {
        case 'toggleFilters':
          return { ...button, label: this.t(this.isFilterVisible ? 'toolbar_hide_filters' : 'toolbar_filters'), isActive: this.isFilterVisible };
        case 'toggleTable':
          return { ...button, showIf: allowed, label: this.t(this.showTrashTable ? 'toolbar_show_active' : 'toolbar_show_trash'), isActive: this.showTrashTable };
        default:
          return { ...button, showIf: allowed && !this.showTrashTable };
      }
    });
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
    // Clickable rows: the record popup, also `?record=ID` of a link or a reload.
    this.watchRecordParam();
  }

  /** @description New manufacturer: in the EU until said otherwise. */
  override handleCreateFormOpened(): void {
    this.showPerson(false);
    super.handleCreateFormOpened();
  }

  /**
   * @description Opened record with or without the responsible person.
   * @param item The manufacturer.
   */
  override handleEditFormOpened(item: any): void {
    this.showPerson(!!item?.outside_eu);
    super.handleEditFormOpened(item);
  }

  /**
   * @description "Outside the EU" adds the responsible person to the form.
   * @param change Changed field.
   */
  onFieldChanged(change: { columnName: string; value: any }): void {
    if (change.columnName === 'outside_eu') this.showPerson(String(change.value) === '1' || change.value === true);
  }

  /** @description Reloads the list; the form of a product offers the manufacturers as they are now. */
  override refreshData(): void {
    this.cache.invalidate(Config.MANUFACTURERS_CACHE_KEY);
    this.forceFullRefresh(this.filters);
  }

  /** @description Fields of the form with / without the responsible person. */
  private showPerson(shown: boolean): void {
    this.shownFields = this.formFields.filter(field => shown || !field.column_name.startsWith('eu_person_'));
    this.cd.markForCheck();
  }
}
