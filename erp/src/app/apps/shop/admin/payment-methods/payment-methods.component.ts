/**
 * @file payment-methods.component.ts
 * @path src/app/apps/shop/admin/payment-methods/payment-methods.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages the administration of store payment methods, including configuration, filtering, and data export.
 * @dependencies
 * - BaseDataComponent: Provides base CRUD functionality and state management for entities.
 * - TableBuilderComponent: Used for rendering and exporting the payment method data list.
 * - SHARED_UI_BUILDERS: Provides standard UI components like forms and tables.
 * - Config.create* factory functions: i18n-aware definitions.
 */

import { Component, ChangeDetectionStrategy, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { combineLatest } from 'rxjs';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import * as Config from './payment-methods.config';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { GraphBuilderComponent } from '../../../../admin/components/builders/graph-builder/graph-builder.component';
import { GraphColumnOption, graphColumnsOf } from '../../../../shared/interfaces/graph-format';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { gatherPrices, spreadPrices, withCurrencyDetails, withCurrencyFields } from '../shared/currency-prices';
import { ShopCurrenciesService } from '../shared/shop-currencies.service';
import { ShopLanguagesService } from '../shared/shop-languages.service';
import { gatherTranslations, spreadTranslations, withTranslationFields } from '../shared/translations';

/** Amounts of money that have a price in every currency. */
const AMOUNTS = ['price'];

/**
 * @description Component for managing shop payment method settings.
 * @usage Enables administrators to view, filter, edit, and export payment method configurations.
 * @note Extends BaseDataComponent to leverage standard data handling routines while maintaining specific configuration mapping for payment entities.
 */
@Component({
  selector: 'app-payment-methods',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, GraphBuilderComponent, PageHeaderComponent],
  templateUrl: './payment-methods.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class PaymentMethodsComponent extends BaseDataComponent<any> implements Core.OnInit {

  protected override translationSection: string = 'shop-payment-methods';

  public override t(key: string): string {
    return this.i18n.getValue(`shop-payment-methods.${key}`);
  }

  tableCaption: string = '';

  override apiEndpoint: string = 'shop/payment_methods';

  columns: Core.ColumnDefinition[] = [];

  override filters: Core.FilterParams = {
    sort_by: 'sort_order',
    sort_direction: 'asc'
  };

  graphColumns: GraphColumnOption[] = [];
  /** Fields of all kinds of payments; the form shows those of the opened method. */
  private allFields: Core.InputDefinition[] = [];
  /** Rows of the opened method (the table exports all of them - detailsColumns). */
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
      this.buttons = Config.createPaymentButtons(this.i18n);
      this.formFields = this.allFields = withTranslationFields(withCurrencyFields(Config.createPaymentFormFields(this.i18n), AMOUNTS, currencies), ['name', 'description'], languages);
      this.columns = Config.createPaymentColumns(this.i18n);
      this.filterColumns = Config.createPaymentFilterColumns(this.i18n);
      this.detailsColumns = withCurrencyDetails(Config.createPaymentDetailsColumns(this.i18n), AMOUNTS, currencies);
      this.graphColumns = graphColumnsOf(this.detailsColumns, this.formFields, this.filterColumns);
      this.cd.markForCheck();
    });
  }

  /**
   * @description Computes the toolbar configuration dynamically.
   * @returns Array of buttons, filtered by user permissions and current UI state (e.g., filter visibility).
   */
  get toolbarButtons(): Core.Button[] {
    return Config.createPaymentToolbarButtons(this.i18n).map(btn => {
      let updatedBtn = { ...btn };

      if (updatedBtn.permission && !this.permissionService.hasPermission(updatedBtn.permission)) {
        updatedBtn.showIf = false;
      }

      switch (btn.action) {
        case 'toggleFilters':
          updatedBtn.label = this.isFilterVisible ? this.t('toolbar_hide_filters') : this.t('toolbar_filters');
          updatedBtn.isActive = this.isFilterVisible;
          break;
      }

      return updatedBtn;
    });
  }

  /**
   * @description Dispatches actions triggered from the toolbar.
   * @param action The specific action identifier (e.g., 'toggleFilters', 'exportActiveTable').
   */
  override handleToolbarAction(action: string): void {
    const actions: { [key: string]: () => void } = {
      toggleFilters: () => this.toggleFilters(),
      openGraphBuilder: () => this.openGraphBuilder(),
      exportActiveTable: () => this.exportActiveTable()
    };
    if (actions[action]) actions[action]();
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
    // Clickable rows: the record popup, also `?record=ID` of a link or a reload.
    this.watchRecordParam();
  }

  /** Exported rows have the values of the table. */
  readonly exportRow = (row: any): any => {
    const method = this.mapListRow(row);
    return { ...method, provider: method.provider_label };
  };

  /** @description Rows carry their prices in the other currencies as plain fields (form, details) and the state of the gateway as texts. */
  protected override mapListRow(row: any): any {
    const gateway = (row as Config.PaymentMethodRow).gateway;
    return {
      ...spreadTranslations(spreadPrices(row, AMOUNTS, true)),
      provider_label: Config.providerLabel(this.i18n, row.provider),
      ...(gateway ? {
        gateway_mode: this.t(`gateway_mode_${gateway.mode ?? 'none'}`),
        gateway_url: gateway.webhook_url,
        gateway_messages: this.gatewayMessages(gateway),
      } : {}),
    };
  }

  /** @description Whether the messages of the gateway arrive - a payment is settled by them. */
  private gatewayMessages(gateway: NonNullable<Config.PaymentMethodRow['gateway']>): string {
    const { webhook_ok_at: ok, webhook_failed_at: failed } = gateway;
    if (failed && (!ok || failed > ok)) return this.t('gateway_messages_wrong').replace('{time}', this.time(failed));
    return ok ? this.t('gateway_messages_ok').replace('{time}', this.time(ok)) : this.t('gateway_messages_none');
  }

  /** @description A time in the language of the administration. */
  private time(iso: string): string {
    return new Date(iso).toLocaleString(this.i18n.getDateLocale(), { dateStyle: 'medium', timeStyle: 'short' });
  }

  /** @description The form and the detail have only what belongs to the opened method. */
  override handleEditFormOpened(item: any): void {
    this.formFields = Config.paymentFieldsOf(this.allFields, item, this.i18n);
    this.recordColumns = Config.paymentDetailsOf(this.detailsColumns, item);
    super.handleEditFormOpened(item);
  }

  /** @description The loaded record as well. */
  override getItemDetails(id: number | undefined): Core.Observable<any> {
    return super.getItemDetails(id).pipe(Core.map((record: any) => this.mapListRow(record)));
  }

  /** @description Saves the prices in the other currencies together with the record. */
  override updateData(id: number | undefined, data: any): Core.Observable<any> {
    return super.updateData(id, gatherTranslations(gatherPrices(data, AMOUNTS, true)));
  }

  override refreshData(): void { this.forceFullRefresh(this.filters); }

  /**
   * @description Resets filters to default sorting order and refreshes data.
   */

  /**
   * @description Handles form submission by calling the API update service.
   * @param formData The data object submitted from the edit form.
   */
  override handleFormSubmitted(formData: any): void {
    if (!formData.id) return;

    this.updateData(formData.id, formData)
      .pipe(this.closesFormWhenSaved())
      .subscribe({
        next: () => {
          this.alertDialogService.open(
            this.i18n.getValue('shared.success'),
            this.t('crud_updated_message'), // only existing methods are edited (see the guard above)
            'success'
          );
          this.refreshData();
        },
        error: () => undefined // told by the data handler, the form stays open
      });
  }

  /**
   * @description Fetches detailed information for a specific payment method.
   * @param item The record whose details are to be viewed.
   */
  override handleViewDetails(item: any): void {
    if (!item.id) return;
    this.getItemDetails(item.id).subscribe({
      next: (details) => { this.recordColumns = Config.paymentDetailsOf(this.detailsColumns, details); this.selectedItemForDetails = details; this.showDetails = true; this.cd.markForCheck(); },
      error: () => undefined // told by the data handler
    });
  }

}
