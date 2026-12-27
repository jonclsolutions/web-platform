/**
 * @file invoices.component.ts
 * @path src/app/apps/shop/admin/invoices/invoices.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Issued documents of the e-shop: the list, the detail, the PDF, sending to the customer, the export for the accountant and the settings. Nothing here can be changed or deleted -
 *   a mistake is put right in the detail of the order.
 * @dependencies BaseDataComponent (list, filters, record popup), invoices.config.ts, ShopInvoicesService, InvoiceSettingsModalComponent, InvoiceExportModalComponent
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { ShopInvoice, ShopInvoicesService } from '../shared/shop-invoices.service';
import { InvoiceExportModalComponent } from './invoice-export-modal/invoice-export-modal.component';
import { InvoiceSettingsModalComponent } from './invoice-settings-modal/invoice-settings-modal.component';
import * as Config from './invoices.config';

/**
 * @description Page `/admin/shop/invoices`.
 * @usage Lazy route of the e-shop administration.
 */
@Component({
  selector: 'app-shop-invoices',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, PageHeaderComponent, InvoiceSettingsModalComponent, InvoiceExportModalComponent],
  templateUrl: './invoices.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class InvoicesComponent extends BaseDataComponent<any> implements Core.OnInit {
  protected override translationSection = Config.SECTION;
  override apiEndpoint = 'shop/invoices';
  override filters: Core.FilterParams = { sort_by: 'id', sort_direction: 'desc' };

  tableCaption = '';
  columns: Core.ColumnDefinition[] = [];
  toolbarButtons: Core.Button[] = [];
  /** The window with the settings is open. */
  showSettings = false;
  /** The window of the export for the accountant is open. */
  showExport = false;

  /** Exported rows have the readable values of the table. */
  readonly exportRowMap = (row: ShopInvoice) => this.mapListRow(row);

  private readonly invoices = inject(ShopInvoicesService);

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router
  ) {
    super(dataHandler, cd, genericTableService);
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createInvoiceButtons(this.i18n);
      this.columns = Config.createInvoiceColumns(this.i18n);
      this.filterColumns = Config.createInvoiceFilterColumns(this.i18n);
      this.detailsColumns = Config.createInvoiceDetailsColumns(this.i18n);
      this.toolbarButtons = Config.createInvoiceToolbarButtons(this.i18n);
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
    else if (action === 'openSettings') this.showSettings = true;
    else if (action === 'openExport') this.showExport = true;
  }

  /** @description PDF or sending of a row. */
  runAction({ item, action }: { item: ShopInvoice; action: string }): void {
    if (action === 'invoice_pdf') this.invoices.download(item);
    else if (action === 'invoice_send') this.invoices.send(item).pipe(Core.takeUntil(this.destroy$)).subscribe({ next: () => this.refreshData(), error: () => undefined });
  }

  override refreshData(): void { this.forceFullRefresh(this.filters); }

  /** @description Rows get the name of the kind and the amounts with the currency. */
  protected override mapListRow(row: ShopInvoice): any {
    return { ...row, ...this.readable(row) };
  }

  /** @description The same for the detail. */
  override getItemDetails(id: number | undefined): Core.Observable<any> {
    return super.getItemDetails(id).pipe(Core.map((row: ShopInvoice) => ({ ...row, ...this.readable(row) })));
  }

  /** @description Texts of a document for people. */
  private readable(row: ShopInvoice): { kind_label: string; total_text: string; vat_text: string } {
    const money = (amount: number) => new Intl.NumberFormat(this.i18n.getDateLocale(), { style: 'currency', currency: row.currency }).format(amount);
    return { kind_label: this.t(`kind_${row.kind}`), total_text: this.invoices.amount(row), vat_text: row.without_vat ? '' : money(row.vat) };
  }
}
