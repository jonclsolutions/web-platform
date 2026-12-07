/**
 * @file sales-orders.component.ts
 * @path src/app/apps/project-portal/admin/sales-orders/sales-orders.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Administrative component for managing sales orders, providing capabilities for status tracking, detail viewing, and data export.
 * @dependencies
 * - BaseDataComponent: Standardized CRUD and state management.
 * - TableBuilderComponent: Handling tabular views and CSV exports.
 * - Config.create* factory functions: Domain-specific, i18n-aware definitions for UI
 *   columns, form fields, and toolbar actions.
 * - EmailTemplateEditorComponent: modal editor of the order confirmation e-mail (sent in the
 *   language of the page, VT-15); EmailTemplateStatusService: the dot (orange / grey) of the Actions menu
 *   while the e-mail lacks texts.
 * @note `createProject(item)` navigates to the projects page with the `order_id` query parameter
 * (it opens the project of the order or the create form with the order prefilled).
 */

import { Component, ChangeDetectionStrategy, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import * as Config from './sales-orders.config';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { GraphBuilderComponent } from '../../../../admin/components/builders/graph-builder/graph-builder.component';
import { GraphColumnOption, graphColumnsOf } from '../../../../shared/interfaces/graph-format';
import { EmailTemplateEditorComponent, EmailTemplateRow } from '../../../../admin/components/email-template-editor/email-template-editor.component';
import { EMAIL_TEMPLATE_QUERY, EmailTemplateStatusService, EmailTemplateTitles, EmailTemplateTone, withEmailTemplateAttention } from '../../../../admin/components/email-template-editor/email-template-status';
import { ActivatedRoute } from '@angular/router';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';

/**
 * @description Manages the lifecycle and administrative view of sales orders.
 * @usage Provides a data-driven interface to review order submissions, edit order details, and export reports via CSV.
 * @note Extends BaseDataComponent to maintain consistent API interactions and UI states across the administration.
 */
@Component({
  selector: 'app-sales-orders',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, GraphBuilderComponent, EmailTemplateEditorComponent, PageHeaderComponent],
  templateUrl: './sales-orders.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class SalesOrdersComponent extends BaseDataComponent<any> implements Core.OnInit {

  protected override translationSection: string = 'sales-orders';

  /** List preset of the calendar link ("waiting for you"): `?preset=without_project` - see BaseDataComponent.linkPresets. */

  protected override readonly linkPresets = ['without_project'];

  public override t(key: string): string {
    return this.i18n.getValue(`sales-orders.${key}`);
  }

  tableCaption: string = '';

  override apiEndpoint: string = 'project-portal/sales_orders';

  /**
   * @description Display values of a list row: the salesman or "without a lead", the project of
   *   the order (PP-04 / PP-17).
   * @param row Order of the API.
   * @returns The row with `salesman_label` and `project_label`.
   */
  protected override mapListRow(row: any): any {
    return Config.withOrderLabels(row, this.i18n);
  }

  /**
   * @description Opens the record popup with the display values (project of the order).
   * @param record Loaded record.
   */
  protected override openRecordView(record: any): void | Promise<unknown> {
    return super.openRecordView(Config.withOrderLabels(record, this.i18n));
  }

  /**
   * @description Detail of an order (no edit permission) with the display values.
   * @param item Table row; rows without id are ignored.
   */
  override handleViewDetails(item: any): void {
    if (!item?.id) return;
    this.getItemDetails(item.id).subscribe({
      next: (details) => {
        this.selectedItemForDetails = details ? Config.withOrderLabels(details, this.i18n) : details;
        this.showDetails = true;
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description Heading of the record popup: "Order #5 – client" instead of "Record 5" (PP-16).
   * @param record Open record (edit form / detail).
   * @returns The heading, '' = the default one.
   */
  recordHeading(record: any): string {
    if (!record?.id) return '';
    return this.t('record_heading').replace('{id}', String(record.id)).replace('{client}', record.client_name ?? '');
  }

  columns: Core.ColumnDefinition[] = [];
  trashColumns: Core.ColumnDefinition[] = [];

  graphColumns: GraphColumnOption[] = [];

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router
  ) {
    super(dataHandler, cd, genericTableService);

    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createSalesOrderButtons(this.i18n);
      this.formFields = Config.createSalesOrderFormFields(this.i18n);
      this.columns = Config.createSalesOrderColumns(this.i18n);
      this.trashColumns = Config.createSalesOrderTrashColumns(this.i18n);
      this.filterColumns = Config.createSalesOrderFilterColumns(this.i18n);
      this.detailsColumns = Config.createSalesOrderDetailsColumns(this.i18n);
      this.graphColumns = graphColumnsOf(this.detailsColumns, this.formFields, this.filterColumns);
      this.cd.markForCheck();
    });
  }

  // ── Confirmation e-mail template (modal, EmailTemplateEditorComponent) ──
  showEmailTemplateModal = false;
  /** Rows of the summary table of the order e-mail with the preview sample values. */
  emailTemplateRows: EmailTemplateRow[] = [];
  private readonly emailTemplateStatus = inject(EmailTemplateStatusService);
  /** Language the editor opens in (`?email-template=<lang>` - the window Jazyky), null = Czech. */
  emailTemplateLang: string | null = null;
  private readonly emailTemplateRoute = inject(ActivatedRoute);

  /**
   * @description Opens the template editor of the order confirmation with its summary rows and
   * a fictional sample order for the preview (never sent or stored; the date in the admin locale).
   */
  openEmailTemplateEditor(): void {
    const date = new Date(2026, 7, 21, 15, 32).toLocaleString(this.i18n.getDateLocale(), {
      day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
    });
    this.emailTemplateRows = [
      { key: 'label_name', sample: 'Acme s.r.o.' },
      { key: 'label_ico', sample: '12345678' },
      { key: 'label_email', sample: 'customer@example.com' },
      { key: 'label_phone', sample: '+420 123 456 789' },
      { key: 'label_address', sample: this.t('email_tpl_preview_address') },
      { key: 'label_description', sample: this.t('email_tpl_preview_description') },
      { key: 'label_attachments', sample: 'brief.pdf, logo.png' },
      { key: 'label_date', sample: date },
    ];
    this.showEmailTemplateModal = true;
    this.cd.markForCheck();
  }

  /** @description Closes the template editor (and asks again whether texts are missing). */
  closeEmailTemplateEditor(): void {
    this.showEmailTemplateModal = false;
    this.emailTemplateLang = null;
    this.emailTemplateStatus.refresh();
    this.cd.markForCheck();
  }

  /**
   * @description `?email-template=<lang>` (a missing e-mail of a language clicked in the window
   *   Jazyky): opens the editor in that language - with the permission to edit it - and removes
   *   the parameter from the address (a reload does not open it again).
   */
  private openEmailTemplateOfUrl(): void {
    const lang = this.emailTemplateRoute.snapshot?.queryParamMap?.get(EMAIL_TEMPLATE_QUERY);
    if (!lang) return;
    this.router.navigate([], { relativeTo: this.emailTemplateRoute, queryParams: { [EMAIL_TEMPLATE_QUERY]: null }, queryParamsHandling: 'merge', replaceUrl: true });
    if (!this.permissionService.hasPermission('project-portal-sales-orders-update')) return;
    this.emailTemplateLang = lang;
    this.openEmailTemplateEditor();
  }

  /**
   * @description Colour of the dot of the e-mail item of the Actions menu - the attention kind of
   *   the notifications (the same as the side menu): orange = texts missing in Czech or an active
   *   language, grey = only a switched off language being prepared.
   */
  get emailTemplateTone(): EmailTemplateTone {
    return this.emailTemplateStatus.toneOf('portal_order_email_missing');
  }

  /** @description Tooltips of the dot of the e-mail item. */
  private get emailTemplateTitles(): EmailTemplateTitles {
    return {
      attention: this.i18n.getValue('email-template-editor.attention_title'),
      preparing: this.i18n.getValue('email-template-editor.attention_preparing_title'),
    };
  }

  get toolbarButtons(): Core.Button[] {
    return Config.createSalesOrderToolbarButtons(this.i18n).map(btn => {
      let updatedBtn = { ...btn };

      if (updatedBtn.permission && !this.permissionService.hasPermission(updatedBtn.permission)) {
        updatedBtn.showIf = false;
      }

      switch (btn.action) {
        case 'toggleFilters':
          updatedBtn.label = this.isFilterVisible
            ? this.t('toolbar_hide_filters')
            : this.t('toolbar_filters');
          updatedBtn.isActive = this.isFilterVisible;
          break;
        case 'exportActiveTable':
          if (updatedBtn.showIf !== false) {
            updatedBtn.showIf = !this.showTrashTable;
          }
          break;
        case 'toggleTable':
          updatedBtn.label = this.showTrashTable
            ? this.t('toolbar_show_active')
            : this.t('toolbar_show_trash');
          updatedBtn.isActive = this.showTrashTable;
          break;
      }

      return withEmailTemplateAttention(updatedBtn, this.emailTemplateTone, this.emailTemplateTitles);
    });
  }

  override handleToolbarAction(action: string): void {
    const actions: { [key: string]: () => void } = {
      toggleFilters: () => this.toggleFilters(),
      exportActiveTable: () => this.exportActiveTable(),
      openGraphBuilder: () => this.openGraphBuilder(),
      openEmailTemplateEditor: () => this.openEmailTemplateEditor(),
      toggleTable: () => this.toggleTable(),
    };
    if (actions[action]) actions[action]();
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
    // Clickable rows: the record popup, also `?record=ID` of a link or a reload.
    this.watchRecordParam();
    this.openEmailTemplateOfUrl();
  }

  override refreshData(): void {
    this.forceFullRefresh(this.filters);
  }

  createProject(item: any): void {
    if (!item?.id) return;
    this.router.navigate(['/admin/project-portal/projects'], { queryParams: { order_id: item.id } });
  }

  override handleFormSubmitted(formData: any): void {
    this.updateData(formData.id, formData).pipe(
      Core.finalize(() => {
        this.showCreateForm = false;
        this.cd.markForCheck();
      })
    ).subscribe({
      next: () => {
        this.alertDialogService.open(
          this.i18n.getValue('shared.success'),
          this.t('crud_updated_message'),
          'success'
        );
        this.refreshData();
      }
    });
  }

}
