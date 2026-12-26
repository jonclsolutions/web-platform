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
import { combineLatest, Observable, map, switchMap } from 'rxjs';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { ShopFeaturesService } from '../shared/shop-features.service';
import { ShopWarehousesService } from '../shared/shop-warehouses.service';
import { ShopInvoicesService } from '../shared/shop-invoices.service';
import { formState, mayDiscard } from '../shared/unsaved';
import * as Config from './orders.config';
import { RowButton, RowButtonItems } from '../../../../admin/components/builders/row-button-builder/row-button';
import { Order, OrderItem, OrderFormOptions, OrderSource, OrderItemChoice, OrderPayment, OrderShipment, OrderQuote, Product, VatRow, PaymentMethod, ShippingMethod, Coupon } from './';
import { allowsPayment, orderItemChoices, orderItemKey, canReceiveReturn, orderStepKey, sentPieces } from './orders.models';
import { OrderRefundModalComponent } from './order-refund-modal/order-refund-modal.component';
import { OrderInvoicesComponent } from './order-invoices/order-invoices.component';
import { OrderStepModalComponent } from './order-step-modal/order-step-modal.component';
import { OrderParcelModalComponent } from './order-parcel-modal/order-parcel-modal.component';
import { OrderSourceModalComponent } from './order-source-modal/order-source-modal.component';
import { ComplaintFormModalComponent } from '../complaints/complaint-form-modal/complaint-form-modal.component';
import type { Complaint } from '../complaints/complaints.models';
import { OrderPackingModalComponent } from './order-packing-modal/order-packing-modal.component';
import { PACKING_URL, PackingData, packingSlip } from './packing.models';
import { printTable } from '../../../../shared/utils/print-table';
import { OrderBulkStepModalComponent } from './order-bulk-step-modal/order-bulk-step-modal.component';
import { OrderReturnModalComponent } from './order-return-modal/order-return-modal.component';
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
import { GoodsPickerComponent } from '../shared/goods-picker/goods-picker.component';
import { ShopCurrenciesService } from '../shared/shop-currencies.service';
import { RowButtonLanguage } from '../../../../admin/components/builders/row-button-builder/row-button';
import { ShopLanguagesService } from '../shared/shop-languages.service';
import { AdminIconComponent } from '../../../../admin/components/admin-icon/admin-icon.component';
import { IconComponent } from '../../../../shared/components/icon/icon.component';
import { AsksUnsavedDirective } from '../../../../admin/shared-forms/asks-unsaved.directive';

/** Address of the document when it is not the delivery one. */
const BILLING_FIELDS = ['billing_address', 'billing_city', 'billing_postal_code', 'billing_country'] as const;

/** Values of the edited order the user does not enter. */
const CALCULATED = ['total_amount', 'discount_amount', 'shipping_amount', 'payment_fee', 'rounding_amount', 'tax_amount', 'final_amount', 'total_price'];

/** Deadlines of the unpaid bank transfers in days after the order (0 = off), API shop/settings/unpaid-orders. */
export interface UnpaidDeadlines {
  unpaid_reminder_days: number;
  unpaid_cancel_days: number;
  /** Hours to pay an online payment (0 = off). */
  unpaid_online_hours: number;
  /** Days after sending to the report of an unpaid order: cash the carrier collects / anything else (0 = off). */
  sent_unpaid_days_cod: number;
  sent_unpaid_days: number;
}

/** API of the deadlines (permission shop-orders-update). */
const UNPAID_ORDERS_ENDPOINT = 'shop/settings/unpaid-orders';
/** Highest deadline in days - the same limit as the API. */
const UNPAID_DAYS_MAX = 60;
/** Highest deadline of an online payment in hours - the same limit as the API. */
const UNPAID_HOURS_MAX = 168;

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
  imports: [AsksUnsavedDirective, AdminDatePipe, RouterLink, CommonModule, FormsModule, SHARED_UI_BUILDERS, GraphBuilderComponent, PageHeaderComponent, EmailTemplateEditorComponent, AdminModalComponent, RecordActionsComponent, RecordAuthorshipComponent, AdminIconComponent, IconComponent, OrderReturnModalComponent, OrderStepModalComponent, OrderParcelModalComponent, OrderSourceModalComponent, OrderBulkStepModalComponent, OrderPackingModalComponent, ComplaintFormModalComponent, OrderRefundModalComponent, OrderInvoicesComponent, GoodsPickerComponent],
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

  /** List presets of the links: `open` = the calendar ("waiting for you"), the others = the notifications - see BaseDataComponent.linkPresets. */
  protected override readonly linkPresets = ['open', 'payments_to_settle', 'held_unpaid', 'sent_unpaid', 'to_settle'];

  public override t(key: string): string {
    return this.i18n.getValue(`shop-orders.${key}`);
  }

  tableCaption: string = '';

  currentMode: TableMode = 'all';

  /** Languages of the e-shop except Czech. */
  private languages: RowButtonLanguage[] = [];
  /** Goods found for the lines of the opened form (another currency reprices them). */
  private readonly products = new Map<number, Product>();
  paymentMethods: PaymentMethod[] = [];
  /** Currencies a new order can be in (the default one first). */
  currencies: string[] = [BASE_CURRENCY];
  /** Tones of the state labels - the same as in the table. */
  readonly statusTones = Config.ORDER_STATUS_TONES;
  readonly paymentTones = Config.PAYMENT_STATUS_TONES;
  readonly onlinePaymentTones = Config.ONLINE_PAYMENT_TONES;
  shippingMethods: ShippingMethod[] = [];
  coupons: Coupon[] = [];
  /** Parts of the e-shop that are used. */
  readonly features = inject(ShopFeaturesService);
  /** The seller is a VAT payer now (an order remembers how it was sold). */
  private vatPayer = true;
  /** Stores of the shop with the pickup. */
  private pickupStores: NonNullable<OrderFormOptions['pickup_stores']> = [];
  private readonly warehouses = inject(ShopWarehousesService);
  statusOptions: { value: string; label: string }[] = [];
  paymentStatusOptions: { value: string; label: string }[] = [];

  showOrderForm = false;
  showDetailsModal = false;
  showFiltersPanel = false;

  selectedOrderForDetail: Order | null = null;
  editingOrder: Order | null = null;
  /** The edited order can have a return received (by its stored state and lines, not the edited ones). */
  editedReturnable = false;
  /** The form shows another address of the document. */
  billingDiffers = false;
  /** Order whose return is being received. */
  returnOrderId: number | null = null;
  readonly canReceiveReturn = canReceiveReturn;
  readonly sentPieces = sentPieces;
  /** VAT by rate of the edited order (from the API with the other amounts). */
  vat: VatRow[] = [];
  /** Requests for the amounts of the edited order - only the newest answer counts. */
  private readonly quoteRequests = new Core.Subject<void>();

  /** Order a complaint is being entered for, null = no window. */
  complaintOrder: Order | null = null;
  /** Orders a step is being done for, null = no window. */
  bulkIds: number[] | null = null;
  /** Orders in the window of the packing. */
  packIds: number[] | null = null;
  private bulkMenu: { action: string; label: string }[] = [];
  private packMenu: { action: string; label: string }[] = [];

  couponValidation: CouponValidationResult = { valid: true };
  /** The customer of a new order gets its confirmation (only when ticked). */
  sendConfirmation = false;
  /** Money returned earlier covers a price lowered now (off = it was for something else, the difference is owed whole). */
  countRefund = true;
  private openedAmount = 0;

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
    inject(ShopLanguagesService).others$.pipe(takeUntilDestroyed()).subscribe(languages => { this.languages = languages; this.cd.markForCheck(); });
    combineLatest([this.i18n.translations$, this.warehouses.places$]).pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createOrderButtons(this.i18n);
      this.orderColumns = Config.createOrderColumns(this.i18n);
      this.bulkMenu = [{ action: 'pack', label: this.t('pack_menu') }, { action: 'advance', label: this.t('bulk_menu') }];
      this.packMenu = this.bulkMenu.slice(0, 1);
      this.trashOrderColumns = Config.createTrashOrderColumns(this.i18n);
      this.filterColumns = this.warehouses.withFilter(Config.createFilterColumns(this.i18n));
      this.offerMethodsInFilter();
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
        this.filters = this.filtersWithConditions(['pending', 'confirmed', 'processing'].map(v => ({ f: 'status', o: 'eq' as const, v })));
      }
    }

    this.refreshData();
    this.cd.detectChanges();
  }

  /**
   * @description Loads what the form of an order and the filter offer in one request: payment and shipping methods, coupons. It needs only the
   *   permission for the orders. The goods are searched for (searchGoods()).
   */
  private loadDependencies(): void {
    this.updateFilterOptions();
    this.dataHandler.getOne<OrderFormOptions>('shop/orders/form-options')
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe({
        next: options => {
          this.paymentMethods = options.payment_methods ?? [];
          this.shippingMethods = options.shipping_methods ?? [];
          this.coupons = options.coupons ?? [];
          this.vatPayer = options.vat_payer ?? true;
          this.pickupStores = options.pickup_stores ?? [];
          this.offerMethodsInFilter();
          this.cd.markForCheck();
        },
        error: err => console.error('Error loading the choices of the order form:', err)
      });
  }

  /** @description The e-shop has more warehouses. */
  get morePlaces(): boolean {
    return this.warehouses.places.length > 0;
  }

  /** @description Stores the edited order can be picked up in; [] = the shipping method delivers, or there is nothing to choose. */
  get offeredStores(): NonNullable<OrderFormOptions['pickup_stores']> {
    const method = this.shippingMethods.find(item => item.id === Number(this.editingOrder?.shipping_method_id));
    return method?.shipping_type === 'store' ? this.pickupStores : [];
  }

  /** @description Goods that wait in a warehouse ("2 × Mug, 1 × Pen"). */
  sourceGoods(order: Order, source: OrderSource): string {
    return source.items.map(({ id, pieces }) => {
      const item = order.items?.find(line => line.id === id);
      return `${pieces} × ${[item?.product_name, item?.variant_name].filter(Boolean).join(' – ')}`;
    }).join(', ');
  }

  /** @description What the places mean: more parcels, or goods to be brought to the store of the pickup. */
  sourcesHint(order: Order): string {
    if (order.pickup_warehouse_id) return order.sources?.some(source => source.id !== order.pickup_warehouse_id) ? this.t('sources_hint_pickup') : '';
    return (order.sources?.length ?? 0) > 1 ? this.t('sources_hint_parcels') : '';
  }

  /** @description The order has VAT: a saved one as it was sold, a new one by the seller. */
  hasVat(order: Order | null | undefined): boolean {
    return order?.id ? !order.without_vat : this.vatPayer;
  }

  /** @description Payment methods of the form: the active ones possible with the chosen shipping, and the one the order has. */
  get offeredPayments(): PaymentMethod[] {
    const shipping = this.shippingMethods.find(method => method.id === Number(this.editingOrder?.shipping_method_id));
    return this.paymentMethods.filter(method => method.id === Number(this.editingOrder?.payment_method_id) || (method.is_active && allowsPayment(shipping, method)));
  }

  /** @description Shipping methods of the form: the active ones that deliver to the country of the order, and the one the order has. */
  get offeredShippings(): ShippingMethod[] {
    const country = this.editingOrder?.shipping_country;
    return this.shippingMethods.filter(method => method.id === Number(this.editingOrder?.shipping_method_id)
      || (method.is_active && (!country || !method.countries?.length || method.countries.includes(country))));
  }

  /** @description The filter offers the shipping and payment methods; a switched off one too - older orders have it. */
  private offerMethodsInFilter(): void {
    const options = (methods: { id: number; name: string }[]) => methods.map(method => ({ value: String(method.id), label: method.name }));
    this.filterColumns = this.filterColumns.map(field => field.key === 'shipping_method_id' ? { ...field, options: options(this.shippingMethods) }
      : field.key === 'payment_method_id' ? { ...field, options: options(this.paymentMethods) } : field);
  }

  /** @description Languages of the form: the ones customers can choose, and the one the order has. */
  get offeredLanguages(): { code: string; name: string }[] {
    const shown = this.languages.filter(language => language.active !== false || language.code === this.editingOrder?.lang);
    return [{ code: 'cz', name: 'Čeština' }, ...shown.map(language => ({ code: language.code, name: language.name || language.code.toUpperCase() }))];
  }

  /** @description Name of the language of an order. */
  languageName(code: string | undefined): string {
    return [{ code: 'cz', name: 'Čeština' }, ...this.languages].find(language => language.code === code)?.name || (code ?? '').toUpperCase();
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
    this.offerMethodsInFilter();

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
  /** Limits of ShopSiteSettingController. */
  readonly emailTemplateLimits = { short: 150, text: 2000, label: 200, longLabel: 1500 };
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
      { key: 'label_delivery_days', sample: '1–3' },
      { key: 'label_payment', sample: this.t('email_tpl_preview_payment') },
      { key: 'label_payment_fee', sample: '2.00 €' },
      { key: 'label_rounding', sample: '−0.50 Kč' },
      { key: 'label_total', sample: '222.80 €' },
      { key: 'label_total_no_vat', sample: '222.80 €' },
      { key: 'label_vat', sample: '38.67 €' },
      { key: 'label_delivery', sample: this.t('email_tpl_preview_address') },
      { key: 'label_billing', sample: this.t('email_tpl_preview_billing') },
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
      // The order after a change: another payment chosen by the buyer, an edit of the shop.
      { key: 'updated_subject', sample: '', preview: false, section: 'email_tpl_section_updated' },
      { key: 'updated_intro', sample: '', preview: false, multiline: true },
      { key: 'label_amount_due', sample: '', preview: false },
      // Online withdrawal from the contract: the link of the confirmation and its own e-mail.
      { key: 'withdrawal_link', sample: '', preview: false, section: 'email_tpl_section_withdrawal' },
      { key: 'withdrawal_subject', sample: '', preview: false },
      { key: 'withdrawal_intro', sample: '', preview: false, multiline: true },
      { key: 'withdrawal_statement', sample: '', preview: false, multiline: true },
      { key: 'label_withdrawal_scope', sample: '', preview: false },
      { key: 'withdrawal_scope_all', sample: '', preview: false },
      { key: 'label_withdrawal_name', sample: '', preview: false },
      { key: 'label_withdrawal_sent_at', sample: '', preview: false },
      // Course of the order (ShopOrderProgress) - edited here, not in this preview.
      { key: 'paid_subject', sample: '', preview: false, section: 'email_tpl_section_progress' },
      { key: 'paid_intro', sample: '', preview: false, multiline: true },
      { key: 'shipped_subject', sample: '', preview: false },
      { key: 'shipped_intro', sample: '', preview: false, multiline: true },
      { key: 'shipped_part_subject', sample: '', preview: false },
      { key: 'shipped_part_intro', sample: '', preview: false, multiline: true },
      { key: 'label_parcel_goods', sample: '', preview: false },
      { key: 'ready_subject', sample: '', preview: false },
      { key: 'ready_intro', sample: '', preview: false, multiline: true },
      { key: 'cancellation_subject', sample: '', preview: false },
      { key: 'cancellation_intro', sample: '', preview: false, multiline: true },
      { key: 'refunded_subject', sample: '', preview: false },
      { key: 'refunded_intro', sample: '', preview: false, multiline: true },
      { key: 'invoice_subject', sample: '', preview: false },
      { key: 'invoice_intro', sample: '', preview: false, multiline: true },
      { key: 'label_tracking', sample: '', preview: false },
      { key: 'tracking_link', sample: '', preview: false },
      { key: 'label_reason', sample: '', preview: false },
      { key: 'label_refund', sample: '', preview: false },
      { key: 'qr_text', sample: '', preview: false },
      { key: 'qr_alt', sample: '', preview: false },
      { key: 'order_page_link', sample: '', preview: false },
      // Confirmations of a complaint - edited here, not in this preview.
      { key: 'complaint_received_subject', sample: '', preview: false, section: 'email_tpl_section_complaint' },
      { key: 'complaint_received_intro', sample: '', preview: false, multiline: true },
      { key: 'complaint_resolved_subject', sample: '', preview: false },
      { key: 'complaint_resolved_intro', sample: '', preview: false, multiline: true },
      { key: 'label_complaint_number', sample: '', preview: false },
      { key: 'label_complaint_received', sample: '', preview: false },
      { key: 'label_complaint_description', sample: '', preview: false },
      { key: 'label_complaint_demand', sample: '', preview: false },
      { key: 'label_complaint_due', sample: '', preview: false },
      { key: 'label_complaint_resolved', sample: '', preview: false },
      { key: 'label_complaint_resolution', sample: '', preview: false },
      { key: 'label_complaint_repair_days', sample: '', preview: false },
      { key: 'label_complaint_statement', sample: '', preview: false },
      { key: 'label_complaint_reason', sample: '', preview: false },
      { key: 'complaint_repair', sample: '', preview: false },
      { key: 'complaint_replacement', sample: '', preview: false },
      { key: 'complaint_discount', sample: '', preview: false },
      { key: 'complaint_refund', sample: '', preview: false },
      { key: 'complaint_rejected', sample: '', preview: false },
      // Model withdrawal form and the full terms at the end of the confirmation.
      { key: 'form_heading', sample: '', preview: false, section: 'email_tpl_section_form' },
      { key: 'form_note', sample: '', preview: false, multiline: true },
      { key: 'form_addressee', sample: '', preview: false },
      { key: 'form_statement', sample: '', preview: false, multiline: true },
      { key: 'form_dates', sample: '', preview: false },
      { key: 'form_name', sample: '', preview: false },
      { key: 'form_address', sample: '', preview: false },
      { key: 'form_date', sample: '', preview: false },
      { key: 'form_signature', sample: '', preview: false, multiline: true },
      { key: 'form_footnote', sample: '', preview: false },
      { key: 'terms_full_heading', sample: '', preview: false },
      { key: 'terms_effective', sample: '', preview: false },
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
  unpaidDeadlines: UnpaidDeadlines = { unpaid_reminder_days: 3, unpaid_cancel_days: 7, unpaid_online_hours: 24, sent_unpaid_days_cod: 14, sent_unpaid_days: 7 };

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
   * @description Error of the deadlines as the API checks them ('' = fine): whole days 0-60, hours 0-168, the
   *   reminder before the cancellation when both are on.
   */
  unpaidDeadlinesError(): string {
    const { unpaid_reminder_days: reminder, unpaid_cancel_days: cancel, unpaid_online_hours: hours } = this.unpaidDeadlines;
    const valid = (days: unknown) => Number.isInteger(days) && (days as number) >= 0 && (days as number) <= UNPAID_DAYS_MAX;
    if (![reminder, cancel, this.unpaidDeadlines.sent_unpaid_days_cod, this.unpaidDeadlines.sent_unpaid_days].every(valid)) return this.t('unpaid_days_invalid');
    if (!Number.isInteger(hours) || hours < 0 || hours > UNPAID_HOURS_MAX) return this.t('unpaid_hours_invalid');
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

  /** @description A click on an order shows its overview with the steps; the form opens by the button Edit. */
  protected override openRecordView(record: Order): void {
    this.handleViewDetails(record);
  }

  /** @description Whether the admin may change orders. */
  get canUpdate(): boolean {
    return this.permissionService.hasPermission('shop-orders-update');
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
    this.sendConfirmation = false;
    this.countRefund = true;
    this.tellsChosen = null;
    this.openedAmount = 0;
    this.couponValidation = { valid: true };
    this.editedReturnable = false;
    this.billingDiffers = false;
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
      payment_status: 'pending',

      shipping_address: '',
      shipping_city: '',
      shipping_postal_code: '',
      shipping_country: 'CZ',

      payment_method_id: 0,
      shipping_method_id: 0,
      coupon_id: null,
      currency: this.currencies[0],
      lang: '',

      total_amount: 0,
      shipping_amount: 0,
      tax_amount: 0,
      discount_amount: 0,
      final_amount: 0,

      items: [],
      notes: ''
    };

    this.products.clear();
    this.showOrderForm = true;
    this.openedState = this.orderState();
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
        this.countRefund = true;
        this.tellsChosen = null;
        this.openedAmount = fullOrder.final_amount;
        this.billingDiffers = !!fullOrder.billing_address;
        this.editedReturnable = canReceiveReturn(fullOrder);
        this.vat = fullOrder.vat ?? [];
        this.products.clear();
        this.showOrderForm = true;
        this.openedState = this.orderState();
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
  saveOrder(confirmed = false): void {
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
      ...Object.fromEntries(BILLING_FIELDS.map(field => [field, this.billingDiffers ? this.editingOrder![field]?.trim() || null : null])),
      pickup_point: this.editingOrder.pickup_point?.trim() || null,
      ...(this.pickupStores.length ? { pickup_warehouse_id: this.offeredStores.length ? this.editingOrder.pickup_warehouse_id ?? null : null } : {}),
      notes: this.editingOrder.notes,
      lang: this.editingOrder.lang || null,
      tracking_number: this.editingOrder.tracking_number?.trim() || null,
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
      // Another admin (or the automatic cancellation) may have changed the order since it was opened.
      payload.opened_at = this.editingOrder.updated_at;
      payload.delete_items = this.editingOrder.items!
        .filter(i => i._delete && i.id)
        .map(i => i.id!);

      // Quietly: an unusual change of the states is a question, not an error.
      request = this.dataHandler.postQuietly(`${this.apiEndpoint}/${this.editingOrder.id}`, {
        ...payload,
        ...(confirmed ? { unusual_confirmed: true } : {}),
        ...(this.coversRefund ? { count_refund: this.countRefund } : {}),
        ...(this.tellsCustomer ? { send_confirmation: true } : {}),
        _method: 'PUT'
      });
    } else {
      delete payload.customer_id;
      payload.currency = this.orderCurrency; // an existing order keeps its currency
      payload.send_confirmation = this.sendConfirmation;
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
        if (err.error?.error_code === 'SHOP_ORDER_UNUSUAL') { void this.confirmUnusual(err.error.changes, err.error.amount_due ?? 0); return; }
        if (this.editingOrder?.id) this.dataHandler.reportError(err);
        console.error('Backend validation error:', err.error);
        // The data handler has shown the text of this refusal already.
        if (err.error?.error_code === 'SHOP_ORDER_CHANGED') return;
        const message = err.error?.error_code === 'SHOP_OUT_OF_STOCK'
          ? this.t('stock_error_message').replace('{item}', err.error.item).replace('{available}', String(err.error.available))
          : err.error?.message || this.t('save_order_failed_message');
        this.alertDialogService.open(this.i18n.getValue('shared.error'), message, 'danger');
      }
    });
  }

  /**
   * @description Asks about an unusual change of the states and saves the order again when it is meant.
   * @param changes What is unusual (OrderProgress::unusual() of the API).
   * @param due Difference between the new price and what was paid (`paid_amount`).
   */
  private async confirmUnusual(changes: string[], due: number): Promise<void> {
    const message = changes.map(change => this.t(change === 'paid_amount' ? `unusual_paid_amount_${due > 0 ? 'more' : 'less'}` : `unusual_${change}`)
      .replace('{amount}', this.formatCurrency(Math.abs(due)))).join('\n');
    if (await this.confirmDialog.open(this.t('unusual_title'), message, { confirm: this.t('unusual_confirm') })) this.saveOrder(true);
  }

  /** @description Goods of the picker for a typed text: a product with variants is chosen by its variant. */
  readonly searchGoods = (text: string): Observable<OrderItemChoice[]> =>
    this.dataHandler.getInBackground<Product[]>(`shop/orders/goods?search=${encodeURIComponent(text)}`).pipe(map(products => {
      products.forEach(product => this.products.set(product.id, product));
      return orderItemChoices(products, this.orderCurrency).map(choice => ({
        ...choice, note: choice.unpriced ? this.t('no_price_in').replace('{currency}', this.orderCurrency) : this.formatCurrency(choice.unit_price),
      }));
    }));

  /** @description Goods of a line, '' = not chosen yet. A stored line shows its goods also when they are no longer sold. */
  goodsOf(item: OrderItem): string {
    return orderItemKey(item) ? [item.product_name, item.variant_name].filter(Boolean).join(' - ') : '';
  }

  /**
   * @description Fills a new line from the chosen product or variant: name, price with VAT, VAT rate.
   * @param item Line of the order.
   * @param choice Chosen goods.
   */
  onItemSelected(item: OrderItem, choice: OrderItemChoice): void {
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

  /** @description Whether the order needs an address: goods picked up in the shop do not, only a company has one for its document. */
  needsAddress(): boolean {
    const method = this.shippingMethods.find(m => m.id === Number(this.editingOrder?.shipping_method_id));
    return !!this.editingOrder?.ico || method?.shipping_type !== 'store';
  }

  /** @description Turns the other address of the document on and off; it starts in the country of the delivery. */
  toggleBilling(): void {
    if (this.editingOrder && this.billingDiffers) this.editingOrder.billing_country ||= this.editingOrder.shipping_country || 'CZ';
  }

  /** @description Whether the form shows the pickup point of the carrier. */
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
    if (this.needsAddress() && (!this.editingOrder.shipping_address || !this.editingOrder.shipping_city || !this.editingOrder.shipping_postal_code)) {
      this.alertDialogService.open(this.t('validation_title'), this.t('validation_address_required'), 'warning');
      return false;
    }
    if (this.billingDiffers && BILLING_FIELDS.some(field => !this.editingOrder![field]?.trim())) {
      this.alertDialogService.open(this.t('validation_title'), this.t('validation_billing_required'), 'warning');
      return false;
    }
    return true;
  }

  /** The form as it was opened. */
  private openedState = '';

  /** @description The entered values; the amounts are calculated by the API. */
  private orderState(): string {
    return formState([this.editingOrder, this.billingDiffers, this.sendConfirmation], CALCULATED);
  }

  /** @description Closes the form when nothing was entered, or after a question. */
  async askCloseOrderForm(): Promise<void> {
    if (!this.isProcessing && await mayDiscard(this.orderState() !== this.openedState, this.confirmDialog, this.i18n)) this.closeOrderForm();
  }

  closeOrderForm(): void {
    this.showOrderForm = false;
    this.editingOrder = null;
    this.cd.markForCheck();
  }

  /** Choice of the admin about the e-mail with the changed order, null = by the price. */
  private tellsChosen: boolean | null = null;

  /** @description Whether the customer gets the stored order after it is saved: by itself when its price has changed. */
  get tellsCustomer(): boolean {
    const order = this.editingOrder;
    return !!order?.id && (this.tellsChosen ?? Math.round(order.final_amount * 100) !== Math.round(this.openedAmount * 100));
  }

  set tellsCustomer(tells: boolean) {
    this.tellsChosen = tells;
  }

  /** @description Whether the price goes down on an order some money of which was returned before - the form asks if it belongs together. */
  get coversRefund(): boolean {
    const order = this.editingOrder;
    return !!order?.id && (order.refund_beyond_price ?? 0) > 0 && Math.round(order.final_amount * 100) < Math.round(this.openedAmount * 100);
  }

  /**
   * @description A paid or sent order goes to the trash only after a question of its own; the others as every record.
   * @param action Action of the record popup.
   */
  override onRecordAction(action: string): void {
    const order = this.selectedOrderForDetail ?? this.editingOrder;
    if (action === 'delete' && order?.must_be_kept) { void this.deleteKept(order); return; }
    super.onRecordAction(action);
  }

  /** @description Says what happens to a paid or sent order in the trash and moves it there. */
  private async deleteKept(order: Order): Promise<void> {
    const agreed = await this.confirmDialog.open(this.t('delete_kept_title'), this.t('delete_kept_message'), { confirm: this.t('delete_kept_confirm') });
    if (!agreed) return;
    this.dataHandler.delete(`${this.apiEndpoint}/${order.id}?confirmed=1`).pipe(Core.takeUntil(this.destroy$)).subscribe({
      next: () => {
        this.closeRecordView();
        this.refreshData();
        this.alertDialogService.open(this.i18n.getValue('shared.success'), this.t('delete_kept_done'), 'success');
      },
      error: () => undefined,
    });
  }

  /**
   * @description Whether the edited order was sent and is being canceled / returned: its pieces do not come back by
   *   the state itself, the form says so.
   */
  get needsReturn(): boolean {
    return this.editedReturnable && ['canceled', 'returned'].includes(this.editingOrder?.status ?? '');
  }

  /** @description Opens the window of a return of goods. */
  openReturn(order: Order): void {
    this.returnOrderId = order.id ?? null;
    this.cd.markForCheck();
  }

  /** @description Closes the window of a return; after a received one also the order, whose data changed. */
  closeReturn(received: boolean): void {
    this.returnOrderId = null;
    if (received) {
      if (this.showOrderForm) this.closeOrderForm();
      if (this.showDetailsModal) this.closeDetailsModal();
      this.refreshData();
    }
    this.cd.markForCheck();
  }

  // ── Steps of an order (OrderStepModalComponent) ──
  /** Step whose window is open (the order is the one of the detail). */
  step: string | null = null;

  /** Parcel whose window is open. */
  editedParcel: OrderShipment | null = null;
  /** Goods to be sent from another warehouse. */
  changedSource: OrderSource | null = null;

  /** @description Goods of a parcel ("2 × Mug – Red, 1 × Book"). */
  parcelGoods(order: Order, parcel: OrderShipment): string {
    return parcel.items.map(line => {
      const item = order.items.find(row => row.id === line.order_item_id);
      return `${line.quantity} × ${[item?.product_name, item?.variant_name].filter(Boolean).join(' – ')}`;
    }).join(', ');
  }

  /** @description Text of the button of a step. */
  stepLabel(step: string, order: Order): string {
    return this.t(`step_${orderStepKey(step, order)}`);
  }

  /** @description The step that moves the order on - its button is the main one (money and cancellation never are). */
  mainStep(order: Order): string | null {
    const steps = order.steps ?? [];
    // Whatever is not paid at the handover is paid first.
    if (steps.includes('pay') && !order.paid_at_handover) return 'pay';
    return ['deliver', 'ship', 'process', 'confirm'].reverse().find(step => steps.includes(step)) ?? null;
  }

  /** Online payment whose money is being returned. */
  refunding: OrderPayment | null = null;
  /** Offered amount of the refund, null = all that is left. */
  refundAmount: number | null = null;

  /** @description Whether the user may return the money of online payments. */
  get canRefund(): boolean {
    return this.permissionService.hasPermission('shop-payments-refund');
  }

  /** @description The online payment the step "money returned" is about; a duplicate one has its own button. */
  refundableOf(order: Order): OrderPayment | null {
    return order.payments?.find(payment => payment.refundable > 0 && payment.problem !== 'duplicate') ?? null;
  }

  /** @description Payment whose part goes back through the gateway because the new price of the order is lower, null = returned by hand. */
  differencePayment(order: Order): OrderPayment | null {
    const payment = this.refundableOf(order);
    const owed = -(order.amount_due ?? 0);
    return payment && owed > 0 && payment.refundable >= owed ? payment : null;
  }

  /** @description Steps offered to the user: the money of an online payment is returned only by those who may. */
  stepsOf(order: Order): string[] {
    return (order.steps ?? []).filter(step => this.canRefund || (step === 'refund' ? !this.refundableOf(order) : step !== 'settle' || !this.differencePayment(order)));
  }

  /** @description Opens the window of a refund; `amount` = the offered one (all of it without it). */
  openRefund(payment: OrderPayment, amount: number | null = null): void {
    this.refunding = payment;
    this.refundAmount = amount;
    this.cd.markForCheck();
  }

  /** @description Opens the window of a step; the money of an online payment goes back through the gateway. */
  openStep(step: string): void {
    const order = this.selectedOrderForDetail;
    const payment = order && step === 'refund' ? this.refundableOf(order) : null;
    if (payment) { this.openRefund(payment); return; }
    const difference = order && step === 'settle' ? this.differencePayment(order) : null;
    if (difference) { this.openRefund(difference, -order!.amount_due!); return; }
    this.step = step;
    this.cd.markForCheck();
  }

  /** @description Name of a line as the customer sees it in the language of the order. */
  buyerNameOf(item: OrderItem): string {
    return [item.buyer_product_name ?? item.product_name, item.buyer_variant_name ?? item.variant_name].filter(Boolean).join(' – ');
  }

  /** @description Goods the customer has (or had) can be complained about. */
  offersComplaint(order: Order): boolean {
    return ['shipped', 'delivered'].includes(order.status) || !!order.partly_sent;
  }

  /** @description Numbers of the complaints of an order. */
  complaintNumbers(order: Order): string {
    return (order.complaints ?? []).map(complaint => complaint.number).join(', ');
  }

  /** @description Closes the window of a new complaint; the detail then lists it. */
  complaintDone(complaint: Complaint | null): void {
    if (complaint && this.selectedOrderForDetail) {
      const order = this.selectedOrderForDetail;
      this.selectedOrderForDetail = { ...order, complaints: [...(order.complaints ?? []), complaint] };
    }
    this.complaintOrder = null;
    this.cd.markForCheck();
  }

  /** @description Actions for the selected orders: the packing for everyone, a step only for who may change them. */
  get bulkActions(): { action: string; label: string }[] {
    return this.permissionService.hasPermission('shop-orders-update') ? this.bulkMenu : this.packMenu;
  }

  /** @description Opens the window of an action for the selected orders. */
  openBulk(event: { action: string; ids: number[] }): void {
    if (event.action === 'pack') this.packIds = event.ids; else this.bulkIds = event.ids;
    this.cd.markForCheck();
  }

  /** @description Prints the packing slip of an order: goods that wait, or everything when all of it has left. */
  printSlip(order: Order): void {
    this.dataHandler.post<PackingData>(PACKING_URL, { ids: [order.id!] }).subscribe(data =>
      data.orders.forEach(packed => printTable(packingSlip(packed, data.company, this.i18n.getDateLocale()))));
  }

  /** @description Closes the window of a step for more orders; `changed` = the list is loaded again. */
  bulkDone(changed: boolean): void {
    this.bulkIds = null;
    if (changed) this.refreshData();
    this.cd.markForCheck();
  }

  /** @description Closes the window of a step; after a done one the detail shows the changed order. */
  stepDone(order: Order | null): void {
    this.changedSource = null;
    this.step = null;
    this.refunding = null;
    this.editedParcel = null;
    if (order) {
      this.selectedOrderForDetail = order;
      this.refreshData();
    }
    this.cd.markForCheck();
  }

  /** Issued documents of the orders (the card of the detail). */
  readonly invoices = inject(ShopInvoicesService);

  /** @description Loads the shown order again after its document was issued or sent. */
  reloadDetail(): void {
    this.dataHandler.get<Order>(`shop/orders/${this.selectedOrderForDetail!.id}`).pipe(Core.takeUntil(this.destroy$)).subscribe(order => this.stepDone(order));
  }

  /** @description Name of a state on the way of the order; goods for the pickup in the store are ready, not sent. */
  timelineLabel(status: string, order: Order): string {
    return status === 'shipped' && order.store_pickup ? this.t('status_ready') : this.getStatusLabel(status);
  }

  /** @description Payment states of the form: "unpaid" means a canceled order, it is offered only where it is stored. */
  get paymentChoices(): { value: string; label: string }[] {
    return this.paymentStatusOptions.filter(option => option.value !== 'unpaid' || this.editingOrder?.payment_status === 'unpaid');
  }

  /** @description Currency of the edited / shown order. */
  get orderCurrency(): string {
    return (this.editingOrder ?? this.selectedOrderForDetail)?.currency ?? BASE_CURRENCY;
  }

  /**
   * @description Another currency of a new order: its goods get their prices in it.
   */
  onCurrencyChange(): void {
    for (const item of this.editingOrder?.items ?? []) {
      const product = this.products.get(Number(item.product_id));
      const choice = product && orderItemChoices([product], this.orderCurrency).find(c => c.key === orderItemKey(item));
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
    const due = Number(row.amount_due ?? 0);
    return {
      ...row, status_label: row.partly_sent ? this.t('status_partly_sent') : this.getStatusLabel(row.status),
      // A paid order with a difference to settle must not look finished.
      payment_status_label: due ? this.t(due > 0 ? 'payment_due_more' : 'payment_due_less') : row.pays_on_handover ? this.t('payment_on_handover') : this.getPaymentStatusLabel(row.payment_status),
      payment_tone: due ? 'due' : row.pays_on_handover ? 'cod' : row.payment_status,
    };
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
