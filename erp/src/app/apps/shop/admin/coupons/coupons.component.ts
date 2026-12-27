/**
 * @file coupons.component.ts
 * @path src/app/apps/shop/admin/coupons/coupons.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages the lifecycle of shop coupons, handling filtering, CRUD operations, and switching between active and trashed views.
 * @dependencies
 * - TableBuilderComponent: Used for rendering the data grids.
 * - BaseDataComponent: Inherits core API interaction and pagination state management.
 */

import { Component, ChangeDetectionStrategy, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { combineLatest } from 'rxjs';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import * as Config from './coupons.config';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { GraphBuilderComponent } from '../../../../admin/components/builders/graph-builder/graph-builder.component';
import { GraphColumnOption, graphColumnsOf } from '../../../../shared/interfaces/graph-format';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { gatherPrices, spreadPrices, withCurrencyDetails, withCurrencyFields } from '../shared/currency-prices';
import { ShopCurrenciesService } from '../shared/shop-currencies.service';

/** Amounts of money that have a price in every currency. */
const AMOUNTS = ['discount_value', 'min_order_amount'];

@Component({
  selector: 'app-coupons',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent,GraphBuilderComponent, PageHeaderComponent],
  templateUrl: './coupons.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class CouponsComponent extends BaseDataComponent<any> implements Core.OnInit {
  protected override translationSection: string = 'shop-coupons';

  /**
   * @description Text of the page's translation section.
   * @param key Key inside `shop-coupons`.
   * @returns Translated text.
   */
  public override t(key: string): string {
    return this.i18n.getValue(`shop-coupons.${key}`);
  }

  tableCaption: string = '';

  override apiEndpoint: string = 'shop/coupons';

  couponColumns: Core.ColumnDefinition[] = [];
  trashCouponColumns: Core.ColumnDefinition[] = [];
  graphColumns: GraphColumnOption[] = [];

  /** Form with the choice of goods for the scope (products / categories; none for "everything"). */
  couponFormFields: Core.InputDefinition[] = [];
  /** Values above the form: without the amounts the form leaves out at a percentage. */
  recordColumns: Core.ItemDetailsColumns[] = [];
  /** Clears the chosen goods when the scope changes (IDs of products are not IDs of categories). */
  fieldOverrides: Record<string, unknown> | null = null;
  /** Choices of goods loaded so far, by the scope. */
  /** Scope and type of the discount of the open form. */
  private scope = 'all';
  private discountType: string | null = null;
  private targets: Partial<Record<string, { value: string; label: string; detail?: string }[]>> = {};

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router
  ) {
    super(dataHandler, cd, genericTableService);

    combineLatest([this.i18n.translations$, inject(ShopCurrenciesService).others$]).pipe(takeUntilDestroyed()).subscribe(([, currencies]) => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createCouponButtons(this.i18n);
      this.formFields = withCurrencyFields(Config.createCouponFormFields(this.i18n), AMOUNTS, currencies);
      this.showTargets('all');
      this.couponColumns = Config.createCouponColumns(this.i18n);
      this.trashCouponColumns = Config.createCouponTrashColumns(this.i18n);
      this.filterColumns = Config.createCouponFilterColumns(this.i18n);
      this.detailsColumns = withCurrencyDetails(Config.createCouponDetailsColumns(this.i18n), AMOUNTS, currencies);
      this.graphColumns = graphColumnsOf(this.detailsColumns, this.formFields, this.filterColumns);
      this.cd.markForCheck();
    });
  }

  /**
   * @description Toolbar of the page, by permission and view (active / trash, filters open).
   * @returns Toolbar buttons with labels, visibility and active state.
   */
  get toolbarButtons(): Core.Button[] {
    return Config.createCouponToolbarButtons(this.i18n).map(btn => {
      const updatedBtn = { ...btn };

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

  /** @description New coupon: for everything, no goods to choose. */
  override handleCreateFormOpened(): void {
    this.discountType = null;
    this.showTargets('all');
    super.handleCreateFormOpened();
  }

  /**
   * @description Opened coupon: the goods of its scope to choose from.
   * @param item The coupon.
   */
  override handleEditFormOpened(item: any): void {
    this.discountType = item?.discount_type ?? null;
    this.showTargets(item?.applies_to ?? 'all');
    super.handleEditFormOpened(item);
  }

  /**
   * @description Another scope in the form offers its goods and drops the old choice; another type of the discount shows its amounts.
   * @param change Changed field.
   */
  onFieldChanged(change: { columnName: string; value: any }): void {
    if (change.columnName === 'discount_type') {
      this.discountType = change.value;
      this.showTargets(this.scope);
    }
    if (change.columnName !== 'applies_to') return;
    this.fieldOverrides = { target_ids: [] };
    this.showTargets(change.value);
  }

  /**
   * @description Adds the choice of products / categories to the form and loads it when needed.
   * @param scope Scope of the coupon (all, products, categories).
   */
  private showTargets(scope: string): void {
    this.scope = scope;
    const options = this.targets[scope];
    const fields = Config.couponFieldsOf(this.formFields, this.discountType);
    this.recordColumns = this.detailsColumns.filter(column => !Config.CURRENCY_DISCOUNT.test(column.key));
    this.couponFormFields = Config.withTargets(fields, scope, options ?? [], this.i18n);
    if (scope === 'all' || options) return;
    this.dataHandler.getCollection<any>(`shop/${scope}?no_pagination=true`).pipe(Core.takeUntil(this.destroy$)).subscribe({
      next: rows => {
        this.targets[scope] = rows.map(row => ({ value: String(row.id), label: row.name, detail: row.sku ?? undefined }));
        // The type of the discount or the scope may have changed meanwhile.
        if (this.scope === scope) this.showTargets(scope);
        this.cd.markForCheck();
      },
      error: error => console.error('Error loading the goods of a coupon:', error)
    });
  }

  /** @description Rows carry their prices in the other currencies as plain fields (form, details), the discount with its unit and what the coupon does now. */
  protected override mapListRow(row: any): any {
    const state = Config.couponStateOf(row, new Date().toLocaleDateString('sv-SE'));
    return { ...spreadPrices(row, AMOUNTS), discount_label: this.discountLabel(row), state, state_label: this.t(`state_${state}`) };
  }

  /** @description Discount of a coupon with its unit in the admin language ("10 %", "5,00 €"). */
  private discountLabel(row: any): string {
    const value = Number(row?.discount_value ?? 0);
    return row?.discount_type === 'percent'
      ? new Intl.NumberFormat(this.i18n.getDateLocale(), { style: 'percent', maximumFractionDigits: 2 }).format(value / 100)
      : new Intl.NumberFormat(this.i18n.getDateLocale(), { style: 'currency', currency: 'EUR' }).format(value);
  }

  /** @description The loaded record as well. */
  override getItemDetails(id: number | undefined): Core.Observable<any> {
    return super.getItemDetails(id).pipe(Core.map((record: any) => this.mapListRow(record)));
  }

  /** @description Saves the prices in the other currencies together with the record. */
  override updateData(id: number | undefined, data: any): Core.Observable<any> {
    return super.updateData(id, gatherPrices(data, AMOUNTS));
  }

  /** @description The same for a new record. */
  override postData(data: any): Core.Observable<any> {
    return super.postData(gatherPrices(data, AMOUNTS));
  }

  override refreshData(): void { this.forceFullRefresh(this.filters); }

  /**
   * @description Creates (no id) or updates (id) a coupon, then closes the form and reloads.
   * @param formData Values of the coupon form.
   */
  override handleFormSubmitted(formData: any): void {
    const request$ = formData.id ? this.updateData(formData.id, formData) : this.postData(formData);
    request$.pipe(this.closesFormWhenSaved()).subscribe({
      next: () => {
        this.alertDialogService.open(
          this.i18n.getValue('shared.success'),
          this.t(formData.id ? 'crud_updated_message' : 'crud_created_message'),
          'success'
        );
        this.refreshData();
      },
      // The data handler and the form have shown the reason.
      error: () => { /* the form stays open */ }
    });
  }
}
