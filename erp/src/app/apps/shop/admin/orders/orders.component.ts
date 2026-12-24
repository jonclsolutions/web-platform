/**
 * @file orders.component.ts
 * @path src/app/apps/shop/admin/orders/orders.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages the lifecycle of customer orders, including creation, editing, status tracking, and inventory validation.
 * @note Clickable rows (2026-11): a row opens the own edit form of the order (edit permission) or
 *   its detail, with the actions of the order (Delete) left in the footer; `?record=ID` in the
 *   address (BaseDataComponent record popup, `isRecordViewOpen` / `closeRecordView` here).
 * @dependencies
 * - BaseDataComponent: Inherits standard CRUD operations for order management.
 * - ConfirmDialogService: Facilitates user confirmation for sensitive deletions.
 * - Core Providers: Handles API communication and dependency injection.
 * - AdminModalComponent: the frame of the order detail, the order form and the deadlines of
 *   unpaid orders (toolbar "Unpaid orders", API shop/settings/unpaid-orders, audit B-04).
 * - Config.create* factory functions: i18n-aware definitions.
 * - RowButtonBuilderComponent (SHARED_UI_BUILDERS): the tabs all / pending tasks / trash.
 * - EmailTemplateEditorComponent: texts of the order e-mails - confirmation, payment reminder and
 *   cancellation of an unpaid order (toolbar "Edit order e-mails", API
 *   shop/settings/order-email-template, languages of the e-shop); EmailTemplateStatusService: the
 *   dot (orange / grey) of the Actions menu while the e-mails lack texts.
 */

import { Component, ChangeDetectionStrategy, OnInit, OnDestroy, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { switchMap } from 'rxjs';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import * as Config from './orders.config';
import { RowButton, RowButtonItems } from '../../../../admin/components/builders/row-button-builder/row-button';
import { Order, OrderItem, OrderItemChoice, OrderQuote, Product, VatRow, PaymentMethod, ShippingMethod, Coupon } from './';
import { orderItemChoices, orderItemKey } from './orders.models';
import { GraphBuilderComponent } from '../../../../admin/components/builders/graph-builder/graph-builder.component';
import { GraphColumnOption, graphColumnsOf } from '../../../../shared/interfaces/graph-format';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { EmailTemplateEditorComponent, EmailTemplateRow } from '../../../../admin/components/email-template-editor/email-template-editor.component';
import { EMAIL_TEMPLATE_QUERY, EmailTemplateStatusService, EmailTemplateTitles, EmailTemplateTone, withEmailTemplateAttention } from '../../../../admin/components/email-template-editor/email-template-status';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { AdminModalComponent } from '../../../../admin/components/admin-modal/admin-modal.component';
import { RecordActionsComponent } from '../../../../admin/components/record-actions/record-actions.component';
import { DELIVERY_COUNTRIES, countryName, countryOptions } from '../../shared/delivery-countries';
import { AdminDatePipe } from '../../../../admin/shared-date/admin-date.pipe';
import { RecordAuthorshipComponent } from '../../../../admin/components/record-history/record-authorship.component';
import { FieldOptions, HistoryFieldsMemo } from '../../../../admin/components/record-history/record-history';
import { BASE_CURRENCY, CurrencyPrices, amountIn } from '../shared/currency-prices';
import { ShopCurrenciesService } from '../shared/shop-currencies.service';
import { AdminIconComponent } from '../../../../admin/components/admin-icon/admin-icon.component';
import { IconComponent } from '../../../../shared/components/icon/icon.component';

/** Deadlines of the unpaid bank transfers in days after the order (0 = off), API shop/settings/unpaid-orders. */
export interface UnpaidDeadlines {
  unpaid_reminder_days: number;
  unpaid_cancel_days: number;
}

/** API of the deadlines (permission shop-orders-update). */
const UNPAID_ORDERS_ENDPOINT = 'shop/settings/unpaid-orders';
/** Highest deadline in days - the same limit as the API. */
const UNPAID_DAYS_MAX = 60;

interface CouponValidationResult {
  valid: boolean;
  error?: string;
}

type TableMode = 'all' | 'pending_tasks' | 'trash';

/**
 * @description Controller for the orders dashboard, providing UI for managing order statuses, financial details, and item composition.
 * @usage Acts as the main interface for store administrators to process incoming orders and handle post-purchase support.
 * @note Implements a custom modal-based flow for order creation and editing, requiring manual form validation and total recalculation.
 */
@Component({
  selector: 'app-orders',
  standalone: true,
  imports: [AdminDatePipe, RouterLink, CommonModule, FormsModule, SHARED_UI_BUILDERS, GraphBuilderComponent, PageHeaderComponent, EmailTemplateEditorComponent, AdminModalComponent, RecordActionsComponent, RecordAuthorshipComponent, AdminIconComponent, IconComponent],
  templateUrl: './orders.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css', '../shared-styles/list-page.css', '../../../../admin/shared-styles/modal.css', '../../../../admin/shared-styles/badge.css', './orders.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class OrdersComponent extends BaseDataComponent<Order> implements OnInit, OnDestroy {
  override apiEndpoint: string = 'shop/orders';

  /** Labels of the fields for the history of an order (issue #82). */
  readonly historyFields = new HistoryFieldsMemo();

  /** States of an order by their names in its history. */
  historyOptions: FieldOptions = {};

  protected override translationSection: string = 'shop-orders';

  /** List preset of the calendar link ("waiting for you"): `?preset=open` - see BaseDataComponent.linkPresets. */

  protected override readonly linkPresets = ['open'];

  public override t(key: string): string {
    return this.i18n.getValue(`shop-orders.${key}`);
  }

  tableCaption: string = '';

  currentMode: TableMode = 'all';

  products: Product[] = [];
  /** Products and variants offered in a line of the order form. */
  itemChoices: OrderItemChoice[] = [];
  paymentMethods: PaymentMethod[] = [];
  /** Currencies a new order can be in (the default one first). */
  currencies: string[] = [BASE_CURRENCY];
  /** Tones of the state labels - the same as in the table. */
  readonly statusTones = Config.ORDER_STATUS_TONES;
  readonly paymentTones = Config.PAYMENT_STATUS_TONES;
  shippingMethods: ShippingMethod[] = [];
  coupons: Coupon[] = [];
  statusOptions: { value: string; label: string }[] = [];
  paymentStatusOptions: { value: string; label: string }[] = [];

  showOrderForm = false;
  showDetailsModal = false;
  showFiltersPanel = false;

  selectedOrderForDetail: Order | null = null;
  editingOrder: Order | null = null;
  /** VAT by rate of the edited order (from the API with the other amounts). */
  vat: VatRow[] = [];
  /** Requests for the amounts of the edited order - only the newest answer counts. */
  private readonly quoteRequests = new Core.Subject<void>();

  couponValidation: CouponValidationResult = { valid: true };

  private isProcessing = false;

  override filters: Core.FilterParams = {
    sort_by: 'created_at',
    sort_direction: 'desc'
  };

  orderColumns: Core.ColumnDefinition[] = [];
  trashOrderColumns: Core.ColumnDefinition[] = [];
  toolbarButtons: Core.Button[] = [];

  /** Cache of `visibleToolbarButtons` (stable array for the OnPush action menu). */
  private visibleToolbarCache: { source: Core.Button[]; trash: boolean; tone: EmailTemplateTone; buttons: Core.Button[] } | null = null;

  /**
   * @description Toolbar of the page as shown: adding a record is hidden while the trash is
   *   shown (like on the other list pages) - the visible "+ Přidat" button follows it; the
   *   e-mail editor item carries the orange dot while the e-mails lack texts.
   */
  get visibleToolbarButtons(): Core.Button[] {
    const cache = this.visibleToolbarCache;
    const tone = this.emailTemplateTone;
    if (cache?.source === this.toolbarButtons && cache.trash === this.showTrashTable && cache.tone === tone) return cache.buttons;
    const titles = this.emailTemplateTitles;
    const buttons = this.toolbarButtons.map(btn => withEmailTemplateAttention(
      btn.action === 'handleCreateFormOpened' && this.showTrashTable ? { ...btn, showIf: false } : btn, tone, titles));
    this.visibleToolbarCache = { source: this.toolbarButtons, trash: this.showTrashTable, tone, buttons };
    return buttons;
  }

  private orderTabButtons: Config.OrderTab[] = [];
  /** Stable buttons of the table tabs. */
  private readonly tabButtons = new RowButtonItems();

  graphColumns: GraphColumnOption[] = [];

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router,
    private confirmDialog: ConfirmDialogService
  ) {
    super(dataHandler, cd, genericTableService);

    inject(ShopCurrenciesService).shown$.pipe(takeUntilDestroyed()).subscribe(currencies => { this.currencies = currencies; this.cd.markForCheck(); });
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createOrderButtons(this.i18n);
      this.orderColumns = Config.createOrderColumns(this.i18n);
      this.trashOrderColumns = Config.createTrashOrderColumns(this.i18n);
      this.filterColumns = Config.createFilterColumns(this.i18n);
      this.toolbarButtons = Config.createToolbarButtons(this.i18n).map(btn =>
        btn.permission && !this.permissionService.hasPermission(btn.permission) ? { ...btn, showIf: false } : btn);
      this.detailsColumns = Config.createOrderDetailsColumns(this.i18n);
      this.orderTabButtons = Config.createOrderTabButtons(this.i18n);
      this.statusOptions = Config.createStatusOptions(this.i18n);
      this.paymentStatusOptions = Config.createPaymentStatusOptions(this.i18n);
      // the states by their names in the history of an order (audit 2026-12-03 #5)
      this.historyOptions = { status: this.statusOptions, payment_status: this.paymentStatusOptions };
      this.graphColumns = graphColumnsOf(this.detailsColumns, this.filterColumns);
      this.updateFilterOptions();
      this.cd.markForCheck();
    });
  }

  /**
   * @description Tabs of the table (row button builder); a tab without its permission is hidden.
   * @returns Tabs all / pending tasks / trash.
   */
  get tabItems(): RowButton[] {
    return this.tabButtons.update(this.orderTabButtons.map(({ permission, ...tab }) => ({
      ...tab, hidden: !!permission && !this.permissionService.hasPermission(permission),
    })));
  }

  /**
   * @description Loads the first orders page (initWithAuthCheck) and the form lookups.
   */
  override ngOnInit(): void {
    super.ngOnInit();
    this.quoteRequests.pipe(
      switchMap(() => this.dataHandler.post<OrderQuote>('shop/orders/quote', this.quoteBody(this.editingOrder!)).pipe(Core.catchError(() => Core.of(null)))),
      Core.takeUntil(this.destroy$)
    ).subscribe(quote => this.takeQuote(quote as OrderQuote | null));
    this.initWithAuthCheck(this.router);
    this.loadDependencies();
    // Clickable rows: the record popup, also `?record=ID` of a link or a reload.
    this.watchRecordParam();
    this.openEmailTemplateOfUrl();
  }

  /**
   * @description Switches between table modes and applies corresponding API filter parameters.
   * @param mode The selected target view (all, pending_tasks, or trash).
   */
  setTableMode(mode: any): void {
    this.currentMode = mode;
    this.currentPage = 1;

    this.filters = {
      sort_by: 'created_at',
      sort_direction: 'desc'
    };

    if (mode === 'trash') {
      this.showTrashTable = true;
      this.filters['only_trashed'] = 'true';
    } else {
      this.showTrashTable = false;
      delete this.filters['only_trashed'];

      if (mode === 'pending_tasks') {
        // Open orders as conditions of the filter builder (state = any of them) - the admin sees
        // and can change them in the filter.
        this.filters = this.filtersWithConditions(['pending', 'confirmed', 'processing', 'shipped'].map(v => ({ f: 'status', o: 'eq' as const, v })));
      }
    }

    this.refreshData();
    this.cd.detectChanges();
  }

  /**
   * @description Orchestrates the initialization of all required lookup collections.
   */
  private loadDependencies(): void {
    this.loadProducts();
    this.loadPaymentMethods();
    this.loadShippingMethods();
    this.loadCoupons();
    this.updateFilterOptions();
  }

  /**
   * @description Loads the products for the lines of the order form: a product without variants is
   *   one choice, a product with variants is chosen by its variant (its price, or the price of the
   *   product when the variant has none).
   */
  private loadProducts(): void {
    this.dataHandler.getCollection<Product>('shop/products?no_pagination=true')
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: (data) => {
          this.products = data;
          this.itemChoices = orderItemChoices(data, this.orderCurrency);
          this.cd.markForCheck();
        },
        error: (err) => console.error('Error loading products:', err)
      });
  }

  private loadPaymentMethods(): void {
    this.dataHandler.getCollection<any>('shop/payment_methods?no_pagination=true')
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: (data) => {
          this.paymentMethods = data;
          this.cd.markForCheck();
        },
        error: (err) => console.error('Error loading payment methods:', err)
      });
  }

  private loadShippingMethods(): void {
    this.dataHandler.getCollection<ShippingMethod>('shop/shipping_methods?no_pagination=true')
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: (data) => {
          this.shippingMethods = data;
          this.cd.markForCheck();
        },
        error: (err) => console.error('Error loading shipping methods:', err)
      });
  }

  private loadCoupons(): void {
    this.dataHandler.getCollection<Coupon>('shop/coupons?no_pagination=true')
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: (data) => {
          this.coupons = data;
          this.cd.markForCheck();
        },
        error: (err) => console.error('Error loading coupons:', err)
      });
  }

  private updateFilterOptions(): void {
    const statusFilter = this.filterColumns.find(f => f.key === 'status');
    if (statusFilter) {
      statusFilter.options = this.statusOptions;
    }

    const paymentFilter = this.filterColumns.find(f => f.key === 'payment_status');
    if (paymentFilter) {
      paymentFilter.options = this.paymentStatusOptions;
    }

    this.cd.markForCheck();
  }

  /**
   * @description Maps toolbar button actions to their corresponding method calls.
   * @param action The identifier of the triggered toolbar action.
   */
  override handleToolbarAction(action: string): void {
    if (this.isProcessing) return;

    const actions: { [key: string]: () => void } = {
      toggleFilters: () => this.toggleFilters(),
      handleCreateFormOpened: () => this.handleCreateFormOpened(),
      openGraphBuilder: () => this.openGraphBuilder(),
      openEmailTemplateEditor: () => this.openEmailTemplateEditor(),
      openUnpaidSettings: () => this.openUnpaidSettings(),
      exportActiveTable: () => this.exportActiveTable(),
      // The unused `toggleTable` entry was removed (2026-10-22) – the trash is a tab here (setTableMode).
    };

    if (actions[action]) actions[action]();
  }

  // ── Confirmation e-mail template (modal, EmailTemplateEditorComponent) ──
  showEmailTemplateModal = false;
  /** Labels of the order confirmation e-mail with the preview sample values. */
  emailTemplateRows: EmailTemplateRow[] = [];
  private readonly emailTemplateStatus = inject(EmailTemplateStatusService);
  /** Language the editor opens in (`?email-template=<lang>` - the window Jazyky), null = Czech. */
  emailTemplateLang: string | null = null;
  private readonly emailTemplateRoute = inject(ActivatedRoute);

  /**
   * @description Opens the template editor of the order confirmation e-mail with its labels and
   * a fictional sample order for the preview (never sent or stored; the date in the admin locale).
   */
  openEmailTemplateEditor(): void {
    const date = new Date(2026, 10, 11, 9, 41).toLocaleString(this.i18n.getDateLocale(), {
      day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
    });
    this.emailTemplateRows = [
      { key: 'label_order_number', sample: '2026000123' },
      { key: 'label_date', sample: date },
      { key: 'label_product', sample: this.t('email_tpl_preview_product') },
      { key: 'label_quantity', sample: '2' },
      { key: 'label_unit_price', sample: '121.00 €' },
      { key: 'label_line_total', sample: '242.00 €' },
      { key: 'label_subtotal', sample: '242.00 €' },
      { key: 'label_discount', sample: '−24.20 € (SAVE10)' },
      { key: 'label_shipping', sample: this.t('email_tpl_preview_shipping') },
      { key: 'label_payment', sample: this.t('email_tpl_preview_payment') },
      { key: 'label_payment_fee', sample: '2.00 €' },
      { key: 'label_total', sample: '222.80 €' },
      { key: 'label_vat', sample: '38.67 €' },
      { key: 'label_delivery', sample: this.t('email_tpl_preview_address') },
      { key: 'label_pickup_point', sample: 'Z-BOX Praha 1' },
      { key: 'label_contact', sample: this.t('email_tpl_preview_contact') },
      { key: 'label_company_ids', sample: '12345678 / CZ12345678' },
      { key: 'label_notes', sample: this.t('email_tpl_preview_notes') },
      // Payment details of a bank transfer (confirmation and payment reminder).
      { key: 'payment_details_header', sample: '', preview: false, section: 'email_tpl_section_payment_details' },
      { key: 'label_account', sample: '123456789/0100' },
      { key: 'label_iban', sample: 'CZ65 0100 0000 0001 2345 6789' },
      { key: 'label_swift', sample: 'KOMBCZPP' },
      { key: 'label_variable_symbol', sample: '2026000123' },
      { key: 'withdrawal_info', sample: '', multiline: true, section: 'email_tpl_section_contract' },
      { key: 'terms_link', sample: '' },
      // Other e-mails of an unpaid bank transfer (B-04) - edited here, not in this preview.
      { key: 'reminder_subject', sample: '', preview: false, section: 'email_tpl_section_unpaid' },
      { key: 'label_pay_by', sample: '', preview: false },
      { key: 'reminder_intro', sample: '', preview: false, multiline: true },
      { key: 'canceled_subject', sample: '', preview: false },
      { key: 'canceled_intro', sample: '', preview: false, multiline: true },
      // Online withdrawal from the contract: the link of the confirmation and its own e-mail.
      { key: 'withdrawal_link', sample: '', preview: false, section: 'email_tpl_section_withdrawal' },
      { key: 'withdrawal_subject', sample: '', preview: false },
      { key: 'withdrawal_intro', sample: '', preview: false, multiline: true },
      { key: 'withdrawal_statement', sample: '', preview: false, multiline: true },
      { key: 'label_withdrawal_scope', sample: '', preview: false },
      { key: 'withdrawal_scope_all', sample: '', preview: false },
      { key: 'label_withdrawal_name', sample: '', preview: false },
      { key: 'label_withdrawal_sent_at', sample: '', preview: false },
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
    if (!this.permissionService.hasPermission('shop-orders-update')) return;
    this.emailTemplateLang = lang;
    this.openEmailTemplateEditor();
  }

  /**
   * @description Colour of the dot of the e-mail item of the Actions menu - the attention kind of
   *   the notifications (the same as the side menu): orange = texts missing in Czech or an active
   *   language, grey = only a switched off language being prepared.
   */
  get emailTemplateTone(): EmailTemplateTone {
    return this.emailTemplateStatus.toneOf('shop_order_email_missing');
  }

  /** @description Tooltips of the dot of the e-mail item. */
  private get emailTemplateTitles(): EmailTemplateTitles {
    return {
      attention: this.i18n.getValue('email-template-editor.attention_title'),
      preparing: this.i18n.getValue('email-template-editor.attention_preparing_title'),
    };
  }

  // ── Unpaid bank transfers (modal, B-04): days to the payment reminder / the cancellation ──
  showUnpaidModal = false;
  unpaidSaving = false;
  unpaidDeadlines: UnpaidDeadlines = { unpaid_reminder_days: 3, unpaid_cancel_days: 7 };

  /** @description Loads the deadlines and opens their window. */
  openUnpaidSettings(): void {
    this.dataHandler.get<UnpaidDeadlines>(UNPAID_ORDERS_ENDPOINT).subscribe({
      next: deadlines => {
        this.unpaidDeadlines = { ...deadlines };
        this.showUnpaidModal = true;
        this.cd.markForCheck();
      }
    });
  }

  /** @description Closes the window of the deadlines (not while saving). */
  closeUnpaidSettings(): void {
    if (this.unpaidSaving) return;
    this.showUnpaidModal = false;
    this.cd.markForCheck();
  }

  /**
   * @description Error of the deadlines as the API checks them ('' = fine): whole days 0-60, the
   *   reminder before the cancellation when both are on.
   */
  unpaidDeadlinesError(): string {
    const { unpaid_reminder_days: reminder, unpaid_cancel_days: cancel } = this.unpaidDeadlines;
    const valid = (days: unknown) => Number.isInteger(days) && (days as number) >= 0 && (days as number) <= UNPAID_DAYS_MAX;
    if (!valid(reminder) || !valid(cancel)) return this.t('unpaid_days_invalid');
    return reminder > 0 && cancel > 0 && reminder >= cancel ? this.t('unpaid_reminder_after_cancel') : '';
  }

  /** @description Saves the deadlines; success closes the window with a message. */
  saveUnpaidSettings(): void {
    if (this.unpaidSaving || this.unpaidDeadlinesError()) return;
    this.unpaidSaving = true;
    this.dataHandler.put<UnpaidDeadlines>(UNPAID_ORDERS_ENDPOINT, this.unpaidDeadlines).pipe(
      Core.finalize(() => { this.unpaidSaving = false; this.cd.markForCheck(); })
    ).subscribe({
      next: () => {
        this.showUnpaidModal = false;
        this.alertDialogService.open(this.i18n.getValue('shared.success'), this.t('unpaid_saved_message'), 'success');
      }
    });
  }

  override toggleFilters(): void {
    this.showFiltersPanel = !this.showFiltersPanel;
    this.cd.markForCheck();
  }

  override refreshData(): void {
    this.forceFullRefresh(this.filters);
  }

  override clearFilters(): void {
    this.setTableMode(this.currentMode);
  }

  /**
   * @description Fetches full order details for the display modal.
   * @param item The summary order object from the table.
   */
  override handleViewDetails(item: Order): void {
    if (this.isProcessing || !item.id) return;

    this.isProcessing = true;
    this.loadingService.show();

    this.getItemDetails(item.id).pipe(
      Core.finalize(() => {
        this.loadingService.hide();
        this.isProcessing = false;
        this.cd.markForCheck();
      }),
      Core.takeUntil(this.destroy$)
    ).subscribe({
      next: (fullOrder) => {
        this.selectedOrderForDetail = fullOrder;
        this.showDetailsModal = true;
        this.cd.markForCheck();
      },
      error: () => {
        this.alertDialogService.open(this.i18n.getValue('shared.error'), this.t('load_details_failed_message'), 'danger');
      }
    });
  }

  /**
   * @description Checks if a specific status has been reached in the linear status workflow.
   * @param currentStatus The current order status.
   * @param stepKey The target workflow step to check against.
   * @returns Boolean indicating if the step is reached or passed.
   */
  isStatusReached(currentStatus: string, stepKey: string): boolean {
    const statusOrder = ['pending', 'confirmed', 'processing', 'shipped', 'delivered'];
    const currentIndex = statusOrder.indexOf(currentStatus);
    const stepIndex = statusOrder.indexOf(stepKey);

    if (currentIndex === -1 || stepIndex === -1) {
      return false;
    }
    return stepIndex <= currentIndex;
  }

  closeDetailsModal(): void {
    this.showDetailsModal = false;
    this.selectedOrderForDetail = null;
    this.cd.markForCheck();
  }

  /**
   * @description The order opened by a click on its row is shown while its detail or its edit
   *   form is open, also while the full order is loading (record popup of BaseDataComponent).
   */
  protected override isRecordViewOpen(): boolean {
    return this.showDetailsModal || this.showOrderForm || this.isProcessing;
  }

  /** @description Closes the detail / edit form of the order (Back, a deleted order). */
  protected override closeRecordView(): void {
    if (this.showOrderForm) this.closeOrderForm();
    if (this.showDetailsModal) this.closeDetailsModal();
  }

  /**
   * @description Initializes an empty object for new order creation.
   */
  override handleCreateFormOpened(): void {
    if (this.isProcessing) return;

    this.couponValidation = { valid: true };
    this.vat = [];
    this.editingOrder = {
      email: '',
      first_name: '',
      last_name: '',
      phone: '',
      company: '',
      ico: '',
      dic: '',

      status: 'pending',
      payment_status: 'unpaid',

      shipping_address: '',
      shipping_city: '',
      shipping_postal_code: '',
      shipping_country: 'CZ',

      payment_method_id: 0,
      shipping_method_id: 0,
      coupon_id: null,
      currency: this.currencies[0],

      total_amount: 0,
      shipping_amount: 0,
      tax_amount: 0,
      discount_amount: 0,
      final_amount: 0,

      items: [],
      notes: ''
    };

    this.itemChoices = orderItemChoices(this.products, this.orderCurrency);
    this.showOrderForm = true;
    this.cd.markForCheck();
  }

  override handleEditFormOpened(order: Order, event?: Event): void {
    if (event) event.stopPropagation();
    if (this.isProcessing) return;
    this.openEditOrderForm(order);
  }

  /**
   * @description Loads existing order data into the editing form, mapping complex structures back to the view model.
   * @param order The summary order record to be edited.
   */
  openEditOrderForm(order: Order): void {
    if (this.isProcessing || !order.id) return;

    this.isProcessing = true;
    this.loadingService.show();

    this.getItemDetails(order.id).pipe(
      Core.finalize(() => {
        this.loadingService.hide();
        this.isProcessing = false;
        this.cd.markForCheck();
      }),
      Core.takeUntil(this.destroy$)
    ).subscribe({
      next: (fullOrder) => {
        // The form edits the order's own contact (snapshot)
        const contact = fullOrder.contact ?? fullOrder.customer;
        this.editingOrder = {
          ...fullOrder,
          email: contact?.email || '',
          first_name: contact?.first_name || '',
          last_name: contact?.last_name || '',
          phone: contact?.phone || '',
          company: contact?.company || '',
          ico: contact?.ico || '',
          dic: contact?.dic || ''
        };
        this.vat = fullOrder.vat ?? [];
        this.itemChoices = orderItemChoices(this.products, this.orderCurrency);
        this.showOrderForm = true;
        this.recalculateTotals();
        this.cd.markForCheck();
      },
      error: () => {
        this.alertDialogService.open(this.i18n.getValue('shared.error'), this.t('load_order_failed_message'), 'danger');
      }
    });
  }

  /**
   * @description Appends a default new item row to the current order items list.
   */
  addOrderItem(): void {
    if (!this.editingOrder) return;
    if (!this.editingOrder.items) {
      this.editingOrder.items = [];
    }

    this.editingOrder.items.push({
      product_id: 0,
      product_name: '',
      product_variant_id: 0,
      variant_name: '',
      quantity: 1,
      unit_price: 0,
      total_price: 0,
      vat_rate: 21
    });

    this.cd.markForCheck();
  }

  /**
   * @description Handles item deletion by marking items for removal or splicing them from the local list.
   * @param index The index of the item to delete.
   */
  async deleteOrderItem(index: number): Promise<void> {
    const confirmed = await this.confirmDialog.open(
      this.t('delete_item_confirm_title'),
      this.t('delete_item_confirm_message')
    );

    if (confirmed && this.editingOrder?.items) {
      const item = this.editingOrder.items[index];
      if (item.id) {
        item._delete = true;
      } else {
        this.editingOrder.items.splice(index, 1);
      }
      this.recalculateTotals();
      this.cd.markForCheck();
    }
  }

  onItemQuantityChange(item: OrderItem): void {
    item.total_price = item.quantity * item.unit_price;
    this.recalculateTotals();
    this.cd.markForCheck();
  }

  onItemPriceChange(item: OrderItem): void {
    item.total_price = item.quantity * item.unit_price;
    this.recalculateTotals();
    this.cd.markForCheck();
  }

  /**
   * @description Asks the API for the amounts of the order as the form has it now - calculated by the same
   *   rules as saving it (an existing order keeps its agreed prices), so the form counts nothing.
   */
  recalculateTotals(): void {
    if (!this.editingOrder) return;
    this.quoteRequests.next();
  }

  /** @description The edited order to be priced. */
  private quoteBody(order: Order): Record<string, unknown> {
    return {
      order_id: order.id ?? null,
      currency: order.currency ?? null,
      shipping_country: order.shipping_country || null,
      shipping_method_id: Number(order.shipping_method_id) || null,
      payment_method_id: Number(order.payment_method_id) || null,
      coupon_id: Number(order.coupon_id) || null,
      items: (order.items ?? []).filter(item => !item._delete).map(item => ({
        id: item.id ?? null, product_id: Number(item.product_id) || null, product_variant_id: Number(item.product_variant_id) || null,
        quantity: Number(item.quantity) || 0, unit_price: Number(item.unit_price) || 0, vat_rate: Number(item.vat_rate ?? 21)
      }))
    };
  }

  /**
   * @description Shows the amounts from the API and says why a chosen coupon cannot be used.
   * @param quote The answer (null = it could not be loaded, the last amounts stay).
   */
  private takeQuote(quote: OrderQuote | null): void {
    if (!quote || !this.editingOrder) return;
    Object.assign(this.editingOrder, quote.totals);
    this.vat = quote.vat;
    const problem = quote.coupon_problem;
    this.couponValidation = problem
      ? { valid: false, error: this.t(`coupon_error_${problem.reason}`).replace('{amount}', this.formatCurrency(problem.min_order_amount)) }
      : { valid: true };
    this.cd.markForCheck();
  }

  /**
   * @description Persists order data to the backend via POST or PUT, handling deletion of individual items.
   */
  saveOrder(): void {
    if (this.isProcessing || !this.editingOrder || !this.validateOrder()) return;

    this.isProcessing = true;

    const payload: any = {
      email: this.editingOrder.email,
      first_name: this.editingOrder.first_name,
      last_name: this.editingOrder.last_name,
      phone: this.editingOrder.phone,
      company: this.editingOrder.company || null,
      ico: this.editingOrder.ico || null,
      dic: this.editingOrder.dic || null,

      payment_method_id: Number(this.editingOrder.payment_method_id),
      shipping_method_id: Number(this.editingOrder.shipping_method_id),
      coupon_id: this.editingOrder.coupon_id || null,
      status: this.editingOrder.status,
      payment_status: this.editingOrder.payment_status,
      shipping_address: this.editingOrder.shipping_address,
      shipping_city: this.editingOrder.shipping_city,
      shipping_postal_code: this.editingOrder.shipping_postal_code,
      shipping_country: this.editingOrder.shipping_country,
      pickup_point: this.editingOrder.pickup_point?.trim() || null,
      notes: this.editingOrder.notes,
      // items always exist here – validateOrder() refuses orders without items
      items: this.editingOrder.items!.filter(i => !i._delete).map(i => ({
        id: i.id || null,
        product_id: Number(i.product_id),
        product_variant_id: i.product_variant_id ? Number(i.product_variant_id) : null,
        quantity: Number(i.quantity),
        unit_price: Number(i.unit_price),
        vat_rate: Number(i.vat_rate ?? 21)
      }))
    };

    this.loadingService.show();

    let request;
    if (this.editingOrder.id) {
      payload.delete_items = this.editingOrder.items!
        .filter(i => i._delete && i.id)
        .map(i => i.id!);

      request = this.dataHandler.post(`${this.apiEndpoint}/${this.editingOrder.id}`, {
        ...payload,
        _method: 'PUT'
      });
    } else {
      delete payload.customer_id;
      payload.currency = this.orderCurrency; // an existing order keeps its currency
      request = this.dataHandler.post(this.apiEndpoint, payload);
    }

    request.pipe(
      Core.finalize(() => {
        this.loadingService.hide();
        this.isProcessing = false;
        this.cd.markForCheck();
      }),
      Core.takeUntil(this.destroy$)
    ).subscribe({
      next: () => {
        this.alertDialogService.open(this.i18n.getValue('shared.success'), this.t('order_saved_message'), 'success');
        this.showOrderForm = false;
        this.editingOrder = null;
        this.refreshData();

        if (this.showDetailsModal && this.selectedOrderForDetail?.id) {
          this.loadingService.show();
          this.getItemDetails(this.selectedOrderForDetail.id).pipe(
            Core.finalize(() => {
              this.loadingService.hide();
              this.cd.markForCheck();
            }),
            Core.takeUntil(this.destroy$)
          ).subscribe({
            next: (updatedOrder) => {
              this.selectedOrderForDetail = updatedOrder;
            },
            error: () => {
              console.error('Failed to refresh order details after save.');
            }
          });
        }
      },
      error: (err) => {
        console.error('Backend validation error:', err.error);
        const message = err.error?.error_code === 'SHOP_OUT_OF_STOCK'
          ? this.t('stock_error_message').replace('{item}', err.error.item).replace('{available}', String(err.error.available))
          : err.error?.message || this.t('save_order_failed_message');
        this.alertDialogService.open(this.i18n.getValue('shared.error'), message, 'danger');
      }
    });
  }

  /** @description Value of the product select of a line (the product or its variant, '' = none). */
  itemKey(item: OrderItem): string {
    return orderItemKey(item);
  }

  /**
   * @description Choices of the product select of a line: the offered ones, plus the stored product
   *   of the line when it is no longer offered (deleted, or it got variants since).
   * @param item Line of the order.
   */
  choicesOf(item: OrderItem): OrderItemChoice[] {
    const key = orderItemKey(item);
    if (!key || this.itemChoices.some(choice => choice.key === key)) return this.itemChoices;
    const label = [item.product_name, item.variant_name].filter(Boolean).join(' - ');
    return [{ key, label, product_id: item.product_id, product_variant_id: item.product_variant_id ?? null, product_name: item.product_name,
      variant_name: item.variant_name ?? '', unit_price: item.unit_price, vat_rate: item.vat_rate }, ...this.itemChoices];
  }

  /**
   * @description Fills a new line from the chosen product or variant: name, price with VAT, VAT rate.
   * @param item Line of the order.
   * @param key Key of the choice ('' = nothing chosen, the line stays).
   */
  onItemSelected(item: OrderItem, key: string): void {
    const choice = this.itemChoices.find(c => c.key === key);
    if (!choice) return;
    item.product_id = choice.product_id;
    item.product_variant_id = choice.product_variant_id ?? undefined;
    item.product_name = choice.product_name;
    item.variant_name = choice.variant_name;
    item.unit_price = choice.unit_price;
    item.vat_rate = choice.vat_rate;
    item.total_price = item.quantity * item.unit_price;
    this.recalculateTotals();
  }

  getCouponCode(couponId: any): string {
    if (!couponId) return '-';
    const idToFind = Number(couponId);
    const coupon = this.coupons.find(c => Number(c.id) === idToFind);
    return coupon ? coupon.code : 'N/A';
  }

  /** @description Price without VAT of the edited order (all rates together). */
  baseAmount(): number {
    return this.vat.reduce((sum, row) => sum + row.base, 0);
  }

  /** @description Whether the chosen shipping method needs a pickup point (or the order has one). */
  hasPickupPoint(): boolean {
    const method = this.shippingMethods.find(m => m.id === Number(this.editingOrder?.shipping_method_id));
    return !!method?.requires_pickup_point || !!this.editingOrder?.pickup_point;
  }

  getCouponDisplayValue(couponOrId: any): string {
    let coupon = typeof couponOrId === 'object' ? couponOrId : null;
    if (!coupon && couponOrId) {
      const idToFind = Number(couponOrId);
      coupon = this.coupons.find(c => Number(c.id) === idToFind);
    }
    if (!coupon) return '';
    return coupon.discount_type === 'percent'
      ? `-${coupon.discount_value}%`
      : `-${this.moneyOf(coupon.discount_value, coupon.currency_prices, 'discount_value')}`;
  }

  getCouponTypeLabel(couponId: any): string {
    if (!couponId) return '';
    const idToFind = Number(couponId);
    const coupon = this.coupons.find(c => Number(c.id) === idToFind);
    if (!coupon) return '';
    return coupon.discount_type === 'percent'
      ? `${coupon.discount_value}%`
      : this.moneyOf(coupon.discount_value, coupon.currency_prices, 'discount_value');
  }

  getCouponValidationClass(): string {
    if (!this.editingOrder?.coupon_id) return '';
    return this.couponValidation.valid ? 'is-valid' : 'is-invalid';
  }

  /**
   * @description Performs form validation for order creation/updates, ensuring required billing and shipping information is provided.
   * @returns Boolean indicating if the order form is valid for submission.
   */
  private validateOrder(): boolean {
    if (!this.editingOrder) return false;

    if (this.editingOrder.coupon_id && !this.couponValidation.valid) {
      this.alertDialogService.open(this.t('coupon_error_title'), this.couponValidation.error || this.t('coupon_error_generic'), 'warning');
      return false;
    }

    if (!this.editingOrder.email) {
      this.alertDialogService.open(this.t('validation_title'), this.t('validation_email_required'), 'warning');
      return false;
    }
    if (!this.editingOrder.first_name || !this.editingOrder.last_name) {
      this.alertDialogService.open(this.t('validation_title'), this.t('validation_name_required'), 'warning');
      return false;
    }
    if (!this.editingOrder.phone) {
      this.alertDialogService.open(this.t('validation_title'), this.t('validation_phone_required'), 'warning');
      return false;
    }
    if (!this.editingOrder.payment_method_id) {
      this.alertDialogService.open(this.t('validation_title'), this.t('validation_payment_method_required'), 'warning');
      return false;
    }
    if (!this.editingOrder.shipping_method_id) {
      this.alertDialogService.open(this.t('validation_title'), this.t('validation_shipping_method_required'), 'warning');
      return false;
    }
    if (!this.editingOrder.items || this.editingOrder.items.filter(i => !i._delete).length === 0) {
      this.alertDialogService.open(this.t('validation_title'), this.t('validation_items_required'), 'warning');
      return false;
    }
    if (this.editingOrder.items.some(i => !i._delete && (!Number(i.product_id) || !(Number(i.quantity) > 0) || !(Number(i.unit_price) >= 0)))) {
      this.alertDialogService.open(this.t('validation_title'), this.t('validation_item_incomplete'), 'warning');
      return false;
    }
    if (!this.editingOrder.shipping_address || !this.editingOrder.shipping_city || !this.editingOrder.shipping_postal_code) {
      this.alertDialogService.open(this.t('validation_title'), this.t('validation_address_required'), 'warning');
      return false;
    }
    return true;
  }

  closeOrderForm(): void {
    this.showOrderForm = false;
    this.editingOrder = null;
    this.cd.markForCheck();
  }

  /** @description Currency of the edited / shown order. */
  get orderCurrency(): string {
    return (this.editingOrder ?? this.selectedOrderForDetail)?.currency ?? BASE_CURRENCY;
  }

  /**
   * @description Another currency of a new order: its goods get their prices in it.
   */
  onCurrencyChange(): void {
    this.itemChoices = orderItemChoices(this.products, this.orderCurrency);
    for (const item of this.editingOrder?.items ?? []) {
      const choice = this.itemChoices.find(c => c.key === orderItemKey(item));
      if (!choice) continue;
      item.unit_price = choice.unit_price;
      item.total_price = item.quantity * item.unit_price;
    }
    this.recalculateTotals();
  }

  /**
   * @description Price of a method or a coupon in the currency of the order, or that it has none.
   * @param base Amount in EUR.
   * @param prices Amounts in the other currencies.
   * @param amount Name of the amount.
   */
  moneyOf(base: number, prices: CurrencyPrices | undefined, amount: string): string {
    const value = amountIn(base, prices, this.orderCurrency, amount);
    return value === null ? this.t('no_price_in').replace('{currency}', this.orderCurrency) : this.formatCurrency(value);
  }

  /**
   * @description Formats an amount in the currency of the order.
   * @param value The amount to format.
   */
  formatCurrency(value: number): string {
    return new Intl.NumberFormat(this.i18n.getDateLocale(), {
      style: 'currency',
      currency: this.orderCurrency,
      minimumFractionDigits: 2
    }).format(value);
  }

  getStatusLabel(status: string): string {
    return this.statusOptions.find(o => o.value === status)?.label || status;
  }

  /**
   * @description Translated label of a payment status.
   * @param status Raw `payment_status`.
   * @returns Label of the admin language, the raw value when unknown.
   */
  getPaymentStatusLabel(status: string): string {
    return this.paymentStatusOptions.find(o => o.value === status)?.label || status;
  }

  /**
   * @description Table rows get translated status labels (see getPaymentStatusLabel()).
   * @param row Order as returned by the API.
   * @returns The row with `status_label` / `payment_status_label` of the admin language.
   */
  protected override mapListRow(row: any): any {
    return { ...row, status_label: this.getStatusLabel(row.status), payment_status_label: this.getPaymentStatusLabel(row.payment_status) };
  }

  /**
   * @description Name of the delivery country in the admin language (U-02); an order from
   *   before the codes shows its text as it is.
   * @param value ISO code or a legacy text.
   */
  countryLabel(value: string | null | undefined): string {
    return countryName(value, this.i18n.getCurrentLanguage());
  }

  /**
   * @description Countries offered when editing an order: the delivery countries, plus the
   *   current value when it is a legacy text (so saving does not change it unasked).
   * @param current Current value of the order.
   */
  countryChoices(current: string | null | undefined): { code: string; name: string }[] {
    const options = countryOptions(DELIVERY_COUNTRIES, this.i18n.getCurrentLanguage());
    return current && !DELIVERY_COUNTRIES.includes(current) ? [{ code: current, name: countryName(current, this.i18n.getCurrentLanguage()) }, ...options] : options;
  }

  getVisibleItems(order: Order | null): OrderItem[] {
    return (order?.items || []).filter(i => !i._delete);
  }

}
