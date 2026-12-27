/**
 * @file shipping-methods.component.ts
 * @path src/app/apps/shop/admin/shipping-methods/shipping-methods.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages the lifecycle of shipping methods, including configuration, filtering, and soft-delete/restore operations.
 * @dependencies
 * - BaseDataComponent: Provides foundational CRUD operations and state management.
 * - TableBuilderComponent: Used for rendering the shipping method registry.
 * - Config.create* factory functions: i18n-aware definitions.
 */

import { Component, ChangeDetectionStrategy, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { combineLatest } from 'rxjs';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import * as Config from './shipping-methods.config';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { GraphBuilderComponent } from '../../../../admin/components/builders/graph-builder/graph-builder.component';
import { GraphColumnOption, graphColumnsOf } from '../../../../shared/interfaces/graph-format';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { gatherPrices, spreadPrices, withCurrencyDetails, withCurrencyFields } from '../shared/currency-prices';
import { ShopCurrenciesService } from '../shared/shop-currencies.service';
import { ShopLanguagesService } from '../shared/shop-languages.service';
import { gatherTranslations, spreadTranslations, withTranslationFields } from '../shared/translations';

/** Amounts of money that have a price in every currency. */
const AMOUNTS = ['base_price', 'cod_price', 'free_shipping_threshold'];

@Component({
  selector: 'app-shipping-methods',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, GraphBuilderComponent, PageHeaderComponent],
  templateUrl: './shipping-methods.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ShippingMethodsComponent extends BaseDataComponent<any> implements Core.OnInit {

  protected override translationSection: string = 'shop-shipping-methods';

  public override t(key: string): string {
    return this.i18n.getValue(`shop-shipping-methods.${key}`);
  }

  tableCaption: string = '';

  override apiEndpoint: string = 'shop/shipping_methods';

  shippingColumns: Core.ColumnDefinition[] = [];
  trashShippingColumns: Core.ColumnDefinition[] = [];

  override filters: Core.FilterParams = {
    sort_by: 'sort_order',
    sort_direction: 'asc'
  };

  graphColumns: GraphColumnOption[] = [];
  /** Fields of the open form (by the type of the method) and the values shown above it. */
  shownFields: Core.InputDefinition[] = [];
  recordColumns: Core.ItemDetailsColumns[] = [];

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router
  ) {
    super(dataHandler, cd, genericTableService);

    combineLatest([this.i18n.translations$, inject(ShopCurrenciesService).others$, inject(ShopLanguagesService).others$]).pipe(takeUntilDestroyed()).subscribe(([, currencies, languages]) => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createShippingButtons(this.i18n);
      this.formFields = withTranslationFields(withCurrencyFields(Config.createShippingFormFields(this.i18n), AMOUNTS, currencies), ['name', 'description'], languages);
      this.shippingColumns = Config.createShippingColumns(this.i18n);
      this.trashShippingColumns = Config.createShippingTrashColumns(this.i18n);
      this.filterColumns = Config.createShippingFilterColumns(this.i18n);
      this.detailsColumns = withCurrencyDetails(Config.createShippingDetailsColumns(this.i18n), AMOUNTS, currencies);
      this.shownFields = this.formFields;
      // The names of the countries are in the form, ticked.
      this.recordColumns = this.detailsColumns.filter(column => column.key !== 'countries_label');
      this.graphColumns = graphColumnsOf(this.detailsColumns, this.formFields, this.filterColumns);
      this.cd.markForCheck();
    });
  }

  get toolbarButtons(): Core.Button[] {
    return Config.createShippingToolbarButtons(this.i18n).map(btn => {
      let updatedBtn = { ...btn };

      if (updatedBtn.permission && !this.permissionService.hasPermission(updatedBtn.permission)) {
        updatedBtn.showIf = false;
      }

      switch (btn.action) {
        case 'toggleFilters':
          updatedBtn.label = this.isFilterVisible ? this.t('toolbar_hide_filters') : this.t('toolbar_filters');
          updatedBtn.isActive = this.isFilterVisible;
          break;
        case 'handleCreateFormOpened':
        case 'exportActiveTable':
          if (updatedBtn.showIf !== false) {
            updatedBtn.showIf = !this.showTrashTable;
          }
          break;
        case 'toggleTable':
          updatedBtn.label = this.showTrashTable ? this.t('toolbar_show_active') : this.t('toolbar_show_trash');
          updatedBtn.isActive = this.showTrashTable;
          break;
      }

      return updatedBtn;
    });
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
    // Clickable rows: the record popup, also `?record=ID` of a link or a reload.
    this.watchRecordParam();
  }

  /** @description A new method: all fields until the type is chosen. */
  override handleCreateFormOpened(): void {
    this.shownFields = this.formFields;
    super.handleCreateFormOpened();
  }

  /** @description The form of the opened method. */
  override handleEditFormOpened(item: any): void {
    this.shownFields = Config.shippingFieldsOf(this.formFields, item?.shipping_type);
    super.handleEditFormOpened(item);
  }

  /** @description The type decides whether the form asks for the countries. */
  onFieldChanged(change: { columnName: string; value: any }): void {
    if (change.columnName === 'shipping_type') this.shownFields = Config.shippingFieldsOf(this.formFields, change.value);
  }

  /** @description Saves the prices in the other currencies together with the record. */
  override updateData(id: number | undefined, data: any): Core.Observable<any> {
    return super.updateData(id, gatherTranslations(gatherPrices(data, AMOUNTS)));
  }

  /** @description The same for a new record. */
  override postData(data: any): Core.Observable<any> {
    return super.postData(gatherTranslations(gatherPrices(data, AMOUNTS)));
  }

  override refreshData(): void { this.forceFullRefresh(this.filters); }

  /**
   * @description Table rows get the names of their delivery countries (U-02).
   * @param row Method as returned by the API.
   * @returns The row with `countries_label` in the admin language.
   */
  protected override mapListRow(row: any): any {
    return { ...spreadTranslations(spreadPrices(row, AMOUNTS)), countries_label: Config.countriesLabel(row.countries, this.i18n.getCurrentLanguage()) };
  }

  /**
   * @description Details carry the names of the delivery countries as well.
   * @param id Method ID.
   */
  override getItemDetails(id: number | undefined): Core.Observable<any> {
    return super.getItemDetails(id).pipe(Core.map((method: any) => this.mapListRow(method)));
  }


}
