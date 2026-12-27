/**
 * @file customers.component.ts
 * @path src/app/apps/shop/admin/customers/customers.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages the administration of shop customers, including CRUD operations, order history lookups, and data filtering.
 * @dependencies
 * - BaseDataComponent: Provides base CRUD functionality and pagination state management.
 * - TableBuilderComponent: Used for rendering the primary customer data grid.
 * - Config.create* factory functions: i18n-aware definitions.
 * - AdminModalComponent: the frame of the order history popup (it also locks the page scroll).
 */

import { Component, ChangeDetectionStrategy, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { CommonModule } from '@angular/common';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import * as Config from './customers.config';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { GraphBuilderComponent } from '../../../../admin/components/builders/graph-builder/graph-builder.component';
import { GraphColumnOption, graphColumnsOf } from '../../../../shared/interfaces/graph-format';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { AdminModalComponent } from '../../../../admin/components/admin-modal/admin-modal.component';
import { CustomerMergeModalComponent } from './customer-merge-modal/customer-merge-modal.component';
import { countryName } from '../../shared/delivery-countries';
import { ORDER_STATUS_TONES, PAYMENT_STATUS_TONES, createPaymentStatusOptions, createStatusOptions } from '../orders/orders.config';

@Component({
  selector: 'app-customers',
  standalone: true,
  imports: [CommonModule, SHARED_UI_BUILDERS, ActionMenuBuilderComponent, GraphBuilderComponent, PageHeaderComponent, AdminModalComponent, CustomerMergeModalComponent],
  templateUrl: './customers.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css', '../../../../admin/shared-styles/badge.css', './customers.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class CustomersComponent extends BaseDataComponent<any> implements Core.OnInit {

  protected override translationSection: string = 'shop-customers';

  public override t(key: string): string {
    return this.i18n.getValue(`shop-customers.${key}`);
  }

  tableCaption: string = '';

  override apiEndpoint: string = 'shop/customers';

  customerColumns: Core.ColumnDefinition[] = [];
  trashCustomerColumns: Core.ColumnDefinition[] = [];

  showOrdersModal = false;
  selectedCustomerForOrders: any | null = null;
  customerOrders: any[] = [];
  customerOrdersLoading = false;
  customerOrdersError: string | null = null;
  ordersCurrentPage = 1;
  ordersTotalPages = 1;
  ordersTotalItems = 0;
  ordersPerPage = 10;
  /** Tones of the state labels - the same as in the table of the orders. */
  readonly statusTones = ORDER_STATUS_TONES;
  readonly paymentTones = PAYMENT_STATUS_TONES;
  ordersExpandedId: number | null = null;

  override filters: Core.FilterParams = {
    sort_by: 'created_at',
    sort_direction: 'desc'
  };

  graphColumns: GraphColumnOption[] = [];
  /** Values above the form: the country by its name, the amount with its currency. */
  recordColumns: Core.ItemDetailsColumns[] = [];

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router
  ) {
    super(dataHandler, cd, genericTableService);

    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createCustomerButtons(this.i18n);
      this.formFields = Config.createCustomerFormFields(this.i18n);
      this.customerColumns = Config.createCustomerColumns(this.i18n);
      this.trashCustomerColumns = Config.createCustomerTrashColumns(this.i18n);
      this.filterColumns = Config.createCustomerFilterColumns(this.i18n);
      this.detailsColumns = Config.createCustomerDetailsColumns(this.i18n);
      this.recordColumns = Config.customerRecordColumns(this.detailsColumns);
      this.graphColumns = graphColumnsOf(this.detailsColumns, this.formFields, this.filterColumns);
      this.cd.markForCheck();
    });
  }

  get toolbarButtons(): Core.Button[] {
    return Config.createCustomerToolbarButtons(this.i18n).map(btn => {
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

  override handleToolbarAction(action: string): void {
    const actions: { [key: string]: () => void } = {
      toggleFilters: () => this.toggleFilters(),
      handleCreateFormOpened: () => this.handleCreateFormOpened(),
      openGraphBuilder: () => this.openGraphBuilder(),
      exportActiveTable: () => this.exportActiveTable(),
      toggleTable: () => this.toggleTable()
    };
    if (actions[action]) actions[action]();
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
    // Clickable rows: the record popup, also `?record=ID` of a link or a reload.
    this.watchRecordParam();
  }

  override refreshData(): void {
    this.forceFullRefresh(this.filters);
  }

  /** @description The detail carries the country and the amount for people. */
  override getItemDetails(id: number | undefined): Core.Observable<any> {
    return super.getItemDetails(id).pipe(Core.map((customer: any) => ({
      ...customer,
      country_label: countryName(customer.country, this.i18n.getCurrentLanguage()),
      total_label: new Intl.NumberFormat(this.i18n.getDateLocale(), { style: 'currency', currency: 'EUR' }).format(Number(customer.total_spent ?? 0)),
    })));
  }

  /** @description Heading of the opened customer. */
  recordName(item: any): string {
    return item?.full_name || item?.email || '';
  }


  /**
   * @description Downloads everything the e-shop holds about the customer as a JSON file - for his request by the GDPR.
   * @param item Customer row.
   */
  exportCustomerData(item: any): void {
    if (!item?.id) return;
    this.dataHandler.post<any>(`${this.apiEndpoint}/${item.id}/export-data`, {}).subscribe({
      next: data => {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([JSON.stringify(data, null, 2)], { type: 'application/json;charset=utf-8' }));
        link.download = `customer-${item.id}.json`;
        link.click();
        URL.revokeObjectURL(link.href);
        this.alertDialogService.open(this.i18n.getValue('shared.success'), this.t('export_data_done'), 'success');
      },
      error: error => console.error('Error exporting the data of a customer:', error)
    });
  }

  /** Confirmation of the anonymisation. */
  private confirmDialog = inject(ConfirmDialogService);

  /**
   * @description GDPR erasure of a customer that keeps the orders (open finding #22): asks
   *   first, then POST shop/customers/{id}/anonymize and reloads the table.
   * @param item Customer row.
   * @param openOrders His unfinished orders - the question tells about them; the API asks again when one came meanwhile.
   * @returns Promise settled when the dialog / request finished.
   * @note A permanent delete of a customer with orders is refused by the API (409) - the
   *   orders are accounting documents; this action is the alternative.
   */
  async anonymizeCustomer(item: any, openOrders = item?.unfinished_orders ?? 0): Promise<void> {
    if (!item?.id) return;
    const confirmed = await this.confirmDialog.open(
      this.t('anonymize_confirm_title'),
      this.t(openOrders ? 'anonymize_open_message' : 'anonymize_confirm_message').replace('{orders}', String(openOrders)).replace('{name}', item.full_name ?? item.email ?? String(item.id)),
      { confirm: this.t('btn_anonymize') }
    );
    if (!confirmed) return;

    this.dataHandler.postQuietly<any>(`${this.apiEndpoint}/${item.id}/anonymize`, openOrders ? { confirmed: true } : {}).subscribe({
      next: () => {
        this.alertDialogService.open(this.i18n.getValue('shared.success'), this.t('anonymize_done_message'), 'success');
        // Its form still holds the erased data - saving it would bring them back.
        this.closeRecordView();
        this.refreshData();
      },
      error: (error: Core.HttpErrorResponse) => {
        if (error.error?.error_code === 'SHOP_CUSTOMER_OPEN_ORDERS') void this.anonymizeCustomer(item, error.error.orders);
        else this.dataHandler.reportError(error);
      }
    });
  }

  /** Customer another record is merged into, null = the window is closed. */
  mergeItem: any | null = null;

  /**
   * @description Closes the window of merging; after a merge the record closes and the list is loaded again.
   * @param merged Whether records were merged.
   */
  onMergeClosed(merged: boolean): void {
    this.mergeItem = null;
    if (!merged) return;
    this.alertDialogService.open(this.i18n.getValue('shared.success'), this.t('merge_done'), 'success');
    // Its form still holds the data from before - saving it would take the merged ones away.
    this.closeRecordView();
    this.refreshData();
  }

  // =============================================
  // ORDER HISTORY MODAL
  // =============================================

  /** @description Title of the order history popup: the name of the customer. */
  get ordersModalHeading(): string {
    const c = this.selectedCustomerForOrders;
    return [c?.first_name, c?.last_name].filter(Boolean).join(' ');
  }

  /** @description Subtitle of the order history popup: e-mail · phone. */
  get ordersModalSubheading(): string {
    const c = this.selectedCustomerForOrders;
    return [c?.email, c?.phone].filter(Boolean).join(' · ');
  }

  showCustomerOrders(item: any): void {
    this.selectedCustomerForOrders = item;
    this.showOrdersModal = true;
    this.customerOrders = [];
    this.customerOrdersError = null;
    this.ordersCurrentPage = 1;
    this.ordersExpandedId = null;
    this.loadCustomerOrders(1);
    this.cd.markForCheck();
  }

  closeOrdersModal(): void {
    this.showOrdersModal = false;
    this.selectedCustomerForOrders = null;
    this.customerOrders = [];
    this.customerOrdersError = null;
    this.ordersExpandedId = null;
    this.cd.markForCheck();
  }

  loadCustomerOrders(page: number): void {
    if (!this.selectedCustomerForOrders?.id) return;

    this.customerOrdersLoading = true;
    this.customerOrdersError = null;
    this.cd.markForCheck();

    const url = `shop/orders?customer_id=${this.selectedCustomerForOrders.id}&per_page=${this.ordersPerPage}&page=${page}&sort_by=created_at&sort_direction=desc`;

    this.dataHandler.getPaginatedCollection<any>(url)
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: (response) => {
          // Page = {data, meta} (finding #6).
          this.customerOrders = response.data ?? [];
          this.ordersTotalPages = response.meta?.last_page ?? 1;
          this.ordersTotalItems = response.meta?.total ?? 0;
          this.ordersCurrentPage = response.meta?.current_page ?? 1;
          this.customerOrdersLoading = false;
          this.cd.markForCheck();
        },
        error: () => {
          this.customerOrdersError = this.t('load_orders_failed_message');
          this.customerOrdersLoading = false;
          this.cd.markForCheck();
        }
      });
  }

  ordersChangePage(page: number): void {
    if (page < 1 || page > this.ordersTotalPages || page === this.ordersCurrentPage) return;
    this.ordersCurrentPage = page;
    this.loadCustomerOrders(page);
  }

  toggleOrderExpand(orderId: number): void {
    this.ordersExpandedId = this.ordersExpandedId === orderId ? null : orderId;
    this.cd.markForCheck();
  }

  getOrderPages(): number[] {
    const pages: number[] = [];
    const total = this.ordersTotalPages;
    const current = this.ordersCurrentPage;

    if (total <= 7) {
      for (let i = 1; i <= total; i++) pages.push(i);
      return pages;
    }

    pages.push(1);
    if (current > 3) pages.push(-1);
    for (let i = Math.max(2, current - 1); i <= Math.min(total - 1, current + 1); i++) {
      pages.push(i);
    }
    if (current < total - 2) pages.push(-1);
    pages.push(total);
    return pages;
  }

  get maxDisplayedOrdersCount(): number {
    return Math.min(this.ordersCurrentPage * this.ordersPerPage, this.ordersTotalItems);
  }

  /** @description State of an order in the language of the administration (the raw value when unknown). */
  statusLabel(status: string): string {
    return createStatusOptions(this.i18n).find(option => option.value === status)?.label ?? status;
  }

  /** @description State of the payment of an order. */
  paymentLabel(status: string): string {
    return createPaymentStatusOptions(this.i18n).find(option => option.value === status)?.label ?? status;
  }

  /**
   * @description What the customer paid, in every currency they bought in ("120 € · 900 Kč").
   * @param customer Customer with `spent_by_currency`.
   */
  spentOf(customer: { total_spent?: number; spent_by_currency?: Record<string, number> | null }): string {
    const spent = Object.entries(customer.spent_by_currency ?? {}).filter(([, amount]) => Number(amount) > 0);
    return spent.length ? spent.map(([currency, amount]) => this.formatCurrency(Number(amount), currency)).join(' · ') : this.formatCurrency(customer.total_spent ?? 0);
  }

  formatCurrency(value: number, currency = 'EUR'): string {
    return new Intl.NumberFormat(this.i18n.getDateLocale(), { style: 'currency', currency }).format(value ?? 0);
  }

  formatDate(iso: string): string {
    if (!iso) return '—';
    return new Intl.DateTimeFormat(this.i18n.getDateLocale(), { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(iso));
  }

}
