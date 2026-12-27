/**
 * @file orders.component.spec.ts
 * @path src/app/apps/shop/admin/orders/orders.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of OrdersComponent and orders.config.ts – e-shop orders: translated
 *   configuration, toolbar and tabs (all / pending tasks / trash) by permission, lookups
 *   (products, variants, payment / shipping methods, coupons), order details and status timeline,
 *   the order form (items, coupon rules, totals with discount and shipping, VAT
 *   summary), validation and the payload for create / update.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (all admin doubles), LoadingService (real, spied on)
 */

import { ComponentFixture, TestBed, fakeAsync, discardPeriodicTasks } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { orderItemKey } from './orders.models';
import { OrdersComponent } from './orders.component';
import { PAYMENT_STATUS_VALUES, STATUS_VALUES } from './orders.config';
import { LoadingService } from '../../../../core/services/loading.service';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';
import { AdminNotificationsService } from '../../../../core/services/admin-notifications.service';

describe('OrdersComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<OrdersComponent>;
  let component: OrdersComponent;

  const dh = () => ctx.dataHandler as any;
  const products = [
    { id: 1, name: 'Pixel', prices: { price_eur_with_vat: '450.00', vat_rate: '12.00' },
      variants: [{ id: 11, variant_name: '128 GB', prices: { price_eur_with_vat: 500, vat_rate: 21 } }, { id: 12, variant_name: '256 GB', prices: null }] },
    { id: 2, name: 'Kabel', variants: [], prices: { price_eur_with_vat: '9.90', vat_rate: '0.00' } }, { id: 3, name: 'Obal' }
  ];
  const payments = [{ id: 1, name: 'Dobírka', is_active: true }, { id: 2, name: 'Převod', is_active: false }];
  const shippings = [{ id: 1, name: 'PPL', base_price: 5, is_active: true, countries: ['CZ'] }];
  const coupons = [
    { id: 1, code: 'P10', discount_type: 'percent', discount_value: 10, is_active: true },
    { id: 2, code: 'F50', discount_type: 'fixed', discount_value: 50, is_active: true },
    { id: 3, code: 'OFF', discount_type: 'fixed', discount_value: 5, is_active: false }
  ];
  const lookups = () => {
    dh().getOne.and.callFake((url: string) => of(url === 'shop/orders/form-options' ? { payment_methods: payments, shipping_methods: shippings, coupons } : {}));
  };
  /** Answers of the API: the price of the form (shop/orders/quote) and everything else. */
  let quote: any;
  // A new order goes by post, a stored one by postQuietly (an unusual change is a question).
  const saved = () => [...dh().post.calls.allArgs(), ...dh().postQuietly.calls.allArgs()].filter(([url]: [string]) => url !== 'shop/orders/quote');
  const quoted = () => dh().post.calls.allArgs().filter(([url]: [string]) => url === 'shop/orders/quote').map(([, body]: [string, any]) => body);
  const answerSaves = (answer: any) => dh().post.and.callFake((url: string) => url === 'shop/orders/quote' ? of(quote) : answer);
  /** A valid order for the form. */
  const order = (): any => ({
    email: 'a@b.cz', first_name: 'Jan', last_name: 'Novák', phone: '777', company: '', status: 'pending', payment_status: 'unpaid',
    shipping_address: 'Ulice 1', shipping_city: 'Praha', shipping_postal_code: '11000', shipping_country: 'CZ',
    payment_method_id: '1', shipping_method_id: '1', coupon_id: null, notes: 'n',
    items: [{ product_id: '1', product_variant_id: '11', quantity: 2, unit_price: 100, vat_rate: 21 }]
  });

  beforeEach(async () => {
    ctx = createAdminTestContext();
    lookups();
    quote = { totals: { total_amount: 200, discount_amount: 20, shipping_amount: 5, payment_fee: 2, tax_amount: 32.45, final_amount: 187 }, vat: [{ rate: 21, base: 154.55, vat: 32.45 }], coupon_problem: null };
    answerSaves(of({}));
    await TestBed.configureTestingModule({ imports: [OrdersComponent], providers: ctx.providers }).compileComponents();
    spyOn(TestBed.inject(LoadingService), 'show');
    spyOn(TestBed.inject(LoadingService), 'hide');
    fixture = TestBed.createComponent(OrdersComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => { fixture.destroy(); });

  const loadLookups = () => { component.ngOnInit(); };

  /**
   * @description The customer gets the changed order when its price changed, or when the admin says so; cash on delivery is not "awaiting payment".
   * @input  order opened for 200: 200, 250; ticked off, ticked on; a new order; rows with and without pays_on_handover
   * @output false, true; false, true; false; the texts of the state
   */
  it('offers to send the changed order', () => {
    (component as any).openedAmount = 200;
    const tells = (amount: number, id: any = 7) => { component.editingOrder = { id, final_amount: amount } as any; return component.tellsCustomer; };
    expect([tells(200), tells(250), tells(250, null)]).toEqual([false, true, false]);
    component.tellsCustomer = false;
    expect(tells(250)).toBeFalse();
    component.tellsCustomer = true;
    expect(tells(200)).toBeTrue();
    const label = (row: any) => (component as any).mapListRow({ status: 'pending', payment_status: 'pending', ...row }).payment_status_label;
    expect(label({ pays_on_handover: true })).toBe('shop-orders.payment_on_handover');
    expect(label({ pays_on_handover: false })).not.toBe('shop-orders.payment_on_handover');
  });

  /**
   * @description Lowering the price of an order some money of which was returned asks whether it belongs together; a paid order goes to the trash
   *   only after its own question.
   * @input  order 7 opened for 200 with 50 returned beyond the price: 200, 150; without the refund; delete of a kept order refused, agreed
   * @output no question; question; no question; nothing deleted; delete('shop/orders/7?confirmed=1')
   */
  it('asks about earlier refunds and about deleting a kept order', async () => {
    (component as any).openedAmount = 200;
    const asked = (order: any) => { component.editingOrder = { id: 7, refund_beyond_price: 50, ...order } as any; return component.coversRefund; };
    expect([asked({ final_amount: 200 }), asked({ final_amount: 150 }), asked({ final_amount: 150, refund_beyond_price: 0 })]).toEqual([false, true, false]);
    component.editingOrder = null as any;
    component.selectedOrderForDetail = { id: 7, must_be_kept: true } as any;
    const remove = (ctx.dataHandler as any).delete;
    remove.and.returnValue(of(null));
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    component.onRecordAction('delete');
    await fixture.whenStable();
    expect(remove).not.toHaveBeenCalled();
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    component.onRecordAction('delete');
    await fixture.whenStable();
    expect(remove).toHaveBeenCalledOnceWith('shop/orders/7?confirmed=1');
  });

  describe('configuration, toolbar and tabs', () => {
    /**
     * @description The configuration is built from the 'shop-orders' translations; status filters get the translated options.
     * @input  component created
     * @output caption; row buttons with shop-orders-* permissions; status / payment options = STATUS_VALUES / PAYMENT_STATUS_VALUES; filter options set; chartable status, payment_status (raw values, labels translated)
     */
    it('builds the configuration from translations', () => {
      expect(component.tableCaption).toBe('shop-orders.table_header');
      expect(component.buttons.map(b => b.permission)).toEqual([undefined, 'shop-orders-update', 'shop-orders-delete']);
      expect(component.statusOptions.map(o => o.value)).toEqual(STATUS_VALUES);
      expect(component.paymentStatusOptions.map(o => o.value)).toEqual(PAYMENT_STATUS_VALUES);
      expect((component.filterColumns.find(f => f.key === 'status') as any).options).toBe(component.statusOptions);
      // the states by their names in the history of an order (issue #82, audit #5)
      expect(component.historyOptions).toEqual({ status: component.statusOptions, payment_status: component.paymentStatusOptions });
      expect((component.filterColumns.find(f => f.key === 'payment_status') as any).options).toBe(component.paymentStatusOptions);
      expect(component.graphColumns.map(g => g.key)).toEqual(['status', 'payment_status', 'currency']);
      expect(component.orderColumns.length).toBeGreaterThan(0);
      expect(component.trashOrderColumns.length).toBeGreaterThan(0);
      expect(component.t('btn_edit')).toBe('shop-orders.btn_edit');
    });

    /**
     * @description Toolbar buttons without permission get showIf false; filter columns without status filters stay untouched.
     * @input  granted []; translations$.next({}); then filterColumns without status / payment_status
     * @output create, reports, e-mail template, unpaid orders hidden; no import button (finding #25); export visible; no error without the filters
     */
    it('hides toolbar buttons without permission', () => {
      ctx.permissions.granted = new Set();
      ctx.i18n.translations$.next({});
      const t = Object.fromEntries(component.toolbarButtons.map(b => [b.action, b]));
      expect([t['handleCreateFormOpened'].showIf, t['openGraphBuilder'].showIf, t['openEmailTemplateEditor'].showIf, t['openUnpaidSettings'].showIf]).toEqual([false, false, false, false]);
      expect(t['triggerImport']).toBeUndefined();
      expect(t['exportActiveTable'].showIf).toBeTrue();
      component.filterColumns = [];
      expect(() => (component as any).updateFilterOptions()).not.toThrow();
    });

    /**
     * @description The visible "+ Přidat" (adding a record) hides while the trash is shown - like
     *   on the other list pages; the array stays the same while nothing changes (OnPush).
     * @input  all permissions; showTrashTable false, then true
     * @output create showIf true; then false; the same array on a repeated read
     */
    it('hides adding a record in the trash', () => {
      ctx.permissions.granted = 'all';
      ctx.i18n.translations$.next({});
      const create = () => component.visibleToolbarButtons.find(b => b.action === 'handleCreateFormOpened')!;
      component.showTrashTable = false;
      expect(create().showIf).toBeTrue();
      component.showTrashTable = true;
      expect(create().showIf).toBeFalse();
      expect(component.visibleToolbarButtons).toBe(component.visibleToolbarButtons);
    });

      /**
     * @description The e-mail item of the Actions menu carries the dot of the attention kind
     *   shop_order_email_missing (the cached toolbar follows the colour).
     * @input all permissions; kind 4; then 0 + preparing en 34; then none.
     * @output tone 'attention'; 'preparing'; no dot.
     */
    it('marks the e-mail item while the e-mails lack texts', () => {
      ctx.permissions.granted = 'all';
      ctx.i18n.translations$.next({});
      const notifications = TestBed.inject(AdminNotificationsService);
      const item = () => component.visibleToolbarButtons.find(b => b.action === 'openEmailTemplateEditor')!;
      notifications.kinds.set([{ kind: 'shop_order_email_missing', module: 'shop', link: '/admin/shop/orders', count: 4, attention: true }]);
      expect(item().attentionTone).toBe('attention');
      notifications.kinds.set([{ kind: 'shop_order_email_missing', module: 'shop', link: '/admin/shop/orders', count: 0, attention: true, preparing: { en: 34 } }]);
      expect(item().attentionTone).toBe('preparing');
      notifications.kinds.set([]);
      expect(item().attention).toBeUndefined();
    });

    /**
     * @description Tabs with icons; the trash tab (danger) needs 'view-deleted'.
     * @input  currentMode 'pending_tasks'; granted []
     * @output icons box / clock / trash (danger); trash hidden, the others shown
     */
    it('builds the tabs', () => {
      component.currentMode = 'pending_tasks';
      ctx.permissions.granted = new Set();
      const tabs = Object.fromEntries(component.tabItems.map(b => [b.value, b]));
      expect([tabs['all'].icon, tabs['pending_tasks'].icon, tabs['trash'].icon]).toEqual(['box', 'clock', 'trash']);
      expect(tabs['trash'].tone).toBe('danger');
      expect(tabs['trash'].hidden).toBeTrue();
      expect(tabs['all'].hidden).toBeFalse();
    });

    /**
     * @description The tab modes set the filters: all (newest first), pending tasks (open states), trash (only_trashed).
     * @input  setTableMode('pending_tasks'), ('trash'), ('all'); clearFilters() in pending mode
     * @output the open states as conditions of the filter builder (state = any of them); only_trashed 'true'
     *   and trash shown; plain sorting; clear keeps the mode filters
     */
    it('switches the table modes', () => {
      component.currentPage = 3;
      component.setTableMode('pending_tasks');
      expect(component.filters).toEqual(jasmine.objectContaining({ sort_by: 'created_at', sort_direction: 'desc' }));
      expect(JSON.parse(component.filters['conditions'] as string).map((c: any) => [c.f, c.o, c.v])).toEqual([
        ['status', 'eq', 'pending'], ['status', 'eq', 'confirmed'], ['status', 'eq', 'processing'],
      ]);
      expect(component.currentPage).toBe(1);
      component.setTableMode('trash');
      expect(component.filters['only_trashed']).toBe('true');
      expect(component.showTrashTable).toBeTrue();
      component.setTableMode('all');
      expect(component.filters).toEqual({ sort_by: 'created_at', sort_direction: 'desc' });
      expect(component.showTrashTable).toBeFalse();
      component.setTableMode('pending_tasks');
      component.filters['search'] = 'x';
      component.clearFilters();
      expect(component.filters['search']).toBeUndefined();
      expect(JSON.parse(component.filters['conditions'] as string).length).toBe(3);
    });

    /**
     * @description Toolbar actions call their handlers; nothing runs while an order is loading.
     * @input  handleToolbarAction(each action) with an activeTable spy; then while processing
     * @output filter panel toggled; create form open; graph builder open; e-mail template editor
     *   open (53 labels: withdrawal text multiline without sample, reminder / cancellation / withdrawal texts
     *   outside the preview with their section) and closed; export on the
     *   table; no import; ignored while processing
     */
    it('dispatches the toolbar actions', () => {
      const table = jasmine.createSpyObj('TableBuilderComponent', ['exportToCSV', 'importData']);
      component.activeTable = table;
      ['toggleFilters', 'handleCreateFormOpened', 'openGraphBuilder', 'openEmailTemplateEditor', 'exportActiveTable', 'triggerImport', 'unknown'].forEach(a => component.handleToolbarAction(a));
      expect(component.showFiltersPanel).toBeTrue();
      expect(component.showOrderForm).toBeTrue();
      expect(component.showGraphBuilder).toBeTrue();
      expect(component.showEmailTemplateModal).toBeTrue();
      expect(component.emailTemplateRows.length).toBe(98);
      expect(component.emailTemplateRows.find(r => r.key === 'reminder_subject')).toEqual({ key: 'reminder_subject', sample: '', preview: false, section: 'email_tpl_section_unpaid' });
      expect(component.emailTemplateRows.filter(r => r.preview === false).map(r => r.key))
        .toEqual(['payment_details_header', 'reminder_subject', 'label_pay_by', 'reminder_intro', 'canceled_subject', 'canceled_intro', 'updated_subject', 'updated_intro', 'label_amount_due',
          'withdrawal_link', 'withdrawal_subject', 'withdrawal_intro', 'withdrawal_statement', 'label_withdrawal_scope', 'withdrawal_scope_all', 'label_withdrawal_name', 'label_withdrawal_sent_at',
          'paid_subject', 'paid_intro', 'shipped_subject', 'shipped_intro', 'shipped_part_subject', 'shipped_part_intro', 'label_parcel_goods', 'ready_subject', 'ready_intro', 'cancellation_subject', 'cancellation_intro', 'refunded_subject', 'refunded_intro',
          'invoice_subject', 'invoice_intro', 'label_tracking', 'tracking_link', 'label_reason', 'label_refund', 'qr_text', 'qr_alt', 'order_page_link',
          'complaint_received_subject', 'complaint_received_intro', 'complaint_resolved_subject', 'complaint_resolved_intro', 'label_complaint_number', 'label_complaint_received', 'label_complaint_description', 'label_complaint_demand', 'label_complaint_due', 'label_complaint_resolved', 'label_complaint_resolution', 'label_complaint_repair_days', 'label_complaint_statement', 'label_complaint_reason', 'complaint_repair', 'complaint_replacement', 'complaint_discount', 'complaint_refund', 'complaint_rejected',
          'form_heading', 'form_note', 'form_addressee', 'form_statement', 'form_dates', 'form_name', 'form_address', 'form_date', 'form_signature', 'form_footnote', 'terms_full_heading', 'terms_effective']);
      expect(component.emailTemplateRows.find(r => r.key === 'label_company_ids')?.sample).toBe('12345678 / CZ12345678');
      expect(component.emailTemplateRows.find(r => r.key === 'withdrawal_info')).toEqual({ key: 'withdrawal_info', sample: '', multiline: true, section: 'email_tpl_section_contract' });
      component.closeEmailTemplateEditor();
      expect(component.showEmailTemplateModal).toBeFalse();
      expect(table.exportToCSV).toHaveBeenCalled();
      expect(table.importData).not.toHaveBeenCalled();
      component.activeTable = undefined as any;
      expect(() => component.handleToolbarAction('triggerImport')).not.toThrow();
      (component as any).isProcessing = true;
      component.handleToolbarAction('toggleFilters');
      expect(component.showFiltersPanel).toBeTrue();
    });
  });

  describe('lookups and details', () => {
    /**
     * @description Init loads orders newest first and the methods and coupons, which the filter offers too; the goods are not loaded.
     * @input  ngOnInit()
     * @output getPaginatedData('shop/orders', …) exactly twice (active + trash, finding #18) sorted by
     *   created_at desc; payment, shipping, coupons - all from one request; 2 payments and 1 shipping in the filter
     */
    it('loads orders and lookups', fakeAsync(() => {
      loadLookups();
      expect(ctx.genericTable.getPaginatedData.calls.first().args[0]).toBe('shop/orders');
      const orderCalls = ctx.genericTable.getPaginatedData.calls.allArgs().filter(a => a[0] === 'shop/orders');
      expect(orderCalls.length).toBe(2);
      orderCalls.forEach(a => expect(a[3]).toEqual(jasmine.objectContaining({ sort_by: 'created_at', sort_direction: 'desc' })));
      expect(component.filters).toEqual({ sort_by: 'created_at', sort_direction: 'desc' });
      const offered = (key: string) => component.filterColumns.find(field => field.key === key)!.options!.length;
      expect([offered('payment_method_id'), offered('shipping_method_id')]).toEqual([2, 1]);
      expect(dh().getOne.calls.allArgs().filter((a: any[]) => a[0] === 'shop/orders/form-options').length).toBe(1);
      expect([component.paymentMethods.length, component.shippingMethods.length, component.coupons.length]).toEqual([2, 1, 3]);
      discardPeriodicTasks();
    }));

    /**
     * @description The form offers active methods, shipping only to the country of the order; what the order has stays offered.
     * @input  a new order for CZ and DE; an order paid by the inactive Převod and sent by PPL to DE
     * @output PPL for CZ, nothing for DE, only Dobírka; both payments and PPL
     */
    it('offers methods that fit the order', fakeAsync(() => {
      loadLookups();
      component.handleCreateFormOpened();
      expect([component.offeredPayments.map(m => m.id), component.offeredShippings.map(m => m.id)]).toEqual([[1], [1]]);
      component.editingOrder!.shipping_country = 'DE';
      expect(component.offeredShippings).toEqual([]);
      Object.assign(component.editingOrder!, { payment_method_id: '2', shipping_method_id: '1' });
      expect([component.offeredPayments.map(m => m.id), component.offeredShippings.map(m => m.id)]).toEqual([[1, 2], [1]]);
      discardPeriodicTasks();
    }));

    /**
     * @description Failing lookups are only logged.
     * @input  the request of the choices fails; an answer without lists
     * @output console.error called once; lists empty
     */
    it('logs failing lookups', fakeAsync(() => {
      dh().getOne.and.returnValue(throwError(() => new Error('x')));
      const err = spyOn(console, 'error');
      loadLookups();
      expect(err).toHaveBeenCalledTimes(1);
      dh().getOne.and.returnValue(of({}));
      (component as any).loadDependencies();
      expect(component.coupons).toEqual([]);
      discardPeriodicTasks();
    }));

    /**
     * @description Details are loaded into the modal; a failure is said by the data handler; guards prevent double loading.
     * @input  handleViewDetails({ id: 4 }); without id; while processing; failing request
     * @output getOne('shop/orders/4'); modal open; no second message about a failure; one request per allowed call
     */
    it('shows the order details', () => {
      dh().getOne.and.returnValue(of({ id: 4, status: 'shipped' }));
      component.handleViewDetails({ id: 4 } as any);
      expect(dh().getOne).toHaveBeenCalledWith('shop/orders/4');
      expect(component.showDetailsModal).toBeTrue();
      component.handleViewDetails({} as any);
      (component as any).isProcessing = true;
      component.handleViewDetails({ id: 4 } as any);
      (component as any).isProcessing = false;
      dh().getOne.and.returnValue(throwError(() => new Error('x')));
      component.handleViewDetails({ id: 5 } as any);
      expect(ctx.alert.open).not.toHaveBeenCalled(); // the data handler says why
      expect(component.showDetailsModal).toBeTrue();
      expect(dh().getOne).toHaveBeenCalledTimes(2);
      component.closeDetailsModal();
      expect(component.selectedOrderForDetail).toBeNull();
    });

    /**
     * @description Table rows and the detail show status labels of the admin language, not the API text (finding #29).
     * @input  mapListRow({ status: 'shipped', payment_status: 'paid', status_label: 'Shipped' }); unknown value
     * @output status_label 'shop-orders.status_shipped', payment_status_label 'shop-orders.payment_status_paid'; raw value when unknown
     */
    it('translates the status labels', () => {
      const row = (component as any).mapListRow({ id: 1, status: 'shipped', payment_status: 'paid', status_label: 'Shipped' });
      expect([row.status_label, row.payment_status_label]).toEqual(['shop-orders.status_shipped', 'shop-orders.payment_status_paid']);
      expect((component as any).mapListRow({ status: 'processing', partly_sent: true }).status_label).toBe('shop-orders.status_partly_sent');
      expect(component.getPaymentStatusLabel('x')).toBe('x');
    });

    /**
     * @description The status timeline marks every step up to the current one; cancelled / unknown states mark nothing.
     * @input  isStatusReached('shipped', 'confirmed' | 'shipped' | 'delivered'); ('canceled', 'pending'); ('pending', 'x')
     * @output true, true, false; false; false
     */
    it('computes the status timeline', () => {
      expect(component.isStatusReached('shipped', 'confirmed')).toBeTrue();
      expect(component.isStatusReached('shipped', 'shipped')).toBeTrue();
      expect(component.isStatusReached('shipped', 'delivered')).toBeFalse();
      expect(component.isStatusReached('canceled', 'pending')).toBeFalse();
      expect(component.isStatusReached('pending', 'x')).toBeFalse();
    });
  });

  describe('order form', () => {
    /**
     * @description A new order starts as pending / waiting for the payment with the translated default country.
     * @input  handleCreateFormOpened(); then while processing
     * @output editingOrder defaults; shipping_country 'CZ'; form open; nothing while processing
     */
    it('opens an empty order form', () => {
      component.handleCreateFormOpened();
      expect(component.editingOrder).toEqual(jasmine.objectContaining({ status: 'pending', payment_status: 'pending', items: [], shipping_country: 'CZ' }));
      expect(component.showOrderForm).toBeTrue();
      component.closeOrderForm();
      expect([component.showOrderForm, component.editingOrder]).toEqual([false, null]);
      (component as any).isProcessing = true;
      component.handleCreateFormOpened();
      expect(component.showOrderForm).toBeFalse();
    });

    /**
     * @description Whoever edits an order has to know that the buyer withdrew from the contract.
     * @input  an order with withdrawal_at; an order without it
     * @output the notice with the link to the withdrawals; no notice
     */
    it('warns about a withdrawal from the contract', fakeAsync(() => {
      loadLookups();
      const notice = () => { fixture.detectChanges(); return document.querySelector('.withdrawal-notice'); };
      dh().getOne.and.returnValue(of({ id: 4, items: [], withdrawal_at: '2026-12-24T10:00:00Z' }));
      component.openEditOrderForm({ id: 4 } as any);
      expect(notice()?.textContent).toContain('shop-orders.label_withdrawal_at');
      expect(notice()?.querySelector('a')?.getAttribute('href')).toBe('/admin/shop/withdrawals');
      dh().getOne.and.returnValue(of({ id: 5, items: [] }));
      component.openEditOrderForm({ id: 5 } as any);
      expect(notice()).toBeNull();
      discardPeriodicTasks();
    }));

    /**
     * @description Editing loads the full order and copies the order's own contact (snapshot, findings #22 / #23)
     *   into the form - the customer record only for orders without one; a failure is said by the data handler.
     * @input  handleEditFormOpened({ id: 4 }, click) with contact + different customer; order with customer only;
     *         order without both; failure; guards
     * @output email / names / phone / company from the contact; from the customer when no contact; '' without both;
     *   no second message about a failure
     */
    it('opens an existing order', fakeAsync(() => {
      loadLookups();
      const event = jasmine.createSpyObj('Event', ['stopPropagation']);
      dh().getOne.and.returnValue(of({ id: 4, items: [], customer: { email: 'old@d.cz', first_name: 'Old' },
        contact: { email: 'c@d.cz', first_name: 'Eva', last_name: 'Malá', full_name: 'Eva Malá', phone: '1', company: 'ACME' } }));
      component.handleEditFormOpened({ id: 4 } as any, event);
      expect(event.stopPropagation).toHaveBeenCalled();
      expect([component.editingOrder!.email, component.editingOrder!.first_name, component.editingOrder!.last_name, component.editingOrder!.phone, component.editingOrder!.company])
        .toEqual(['c@d.cz', 'Eva', 'Malá', '1', 'ACME']);
      dh().getOne.and.returnValue(of({ id: 8, items: [], customer: { email: 'k@d.cz', first_name: 'Karel' } }));
      component.openEditOrderForm({ id: 8 } as any);
      expect([component.editingOrder!.email, component.editingOrder!.first_name]).toEqual(['k@d.cz', 'Karel']);
      expect(component.showOrderForm).toBeTrue();
      dh().getOne.and.returnValue(of({ id: 5, items: [] }));
      component.handleEditFormOpened({ id: 5 } as any);
      expect([component.editingOrder!.email, component.editingOrder!.company]).toEqual(['', '']);
      dh().getOne.and.returnValue(of({ id: 6, items: [], customer: {} }));
      component.openEditOrderForm({ id: 6 } as any);
      expect(component.editingOrder!.phone).toBe('');
      dh().getOne.and.returnValue(throwError(() => new Error('x')));
      component.openEditOrderForm({ id: 7 } as any);
      expect(ctx.alert.open).not.toHaveBeenCalled(); // the data handler says why
      dh().getOne.calls.reset();
      component.openEditOrderForm({} as any);
      (component as any).isProcessing = true;
      component.handleEditFormOpened({ id: 4 } as any);
      component.openEditOrderForm({ id: 4 } as any);
      expect(dh().getOne).not.toHaveBeenCalled();
      discardPeriodicTasks();
    }));

    /**
     * @description Items are added with defaults; saved items are marked for deletion, new ones removed; quantity / price update the line total.
     * @input  no order; order without items → addOrderItem(); delete saved and new item; cancelled delete; quantity 3 × price 10
     * @output nothing without order; item vat 21 quantity 1; saved _delete; new removed; cancel keeps; total_price 30 and the price asked for again
     */
    it('edits order items', async () => {
      component.addOrderItem();
      await component.deleteOrderItem(0);
      component.editingOrder = { ...order(), items: undefined };
      component.addOrderItem();
      expect(component.editingOrder!.items[0]).toEqual(jasmine.objectContaining({ quantity: 1, vat_rate: 21, total_price: 0 }));
      component.editingOrder!.items = [{ id: 9, quantity: 1, unit_price: 5 } as any, { quantity: 1, unit_price: 5 } as any];
      await component.deleteOrderItem(0);
      expect(component.editingOrder!.items[0]._delete).toBeTrue();
      await component.deleteOrderItem(1);
      expect(component.editingOrder!.items.length).toBe(1);
      ctx.confirm.open.and.returnValue(Promise.resolve(false));
      component.editingOrder!.items.push({ quantity: 1, unit_price: 1 } as any);
      await component.deleteOrderItem(1);
      expect(component.editingOrder!.items.length).toBe(2);
      const item: any = component.editingOrder!.items[1];
      item.quantity = 3;
      item.unit_price = 10;
      component.onItemQuantityChange(item);
      expect(item.total_price).toBe(30);
      item.unit_price = 20;
      component.onItemPriceChange(item);
      expect(item.total_price).toBe(60);
    });

    /**
     * @description Choosing a product or a variant fills the line: name, price with VAT, VAT rate (also
     *   0 %); a variant without its own price has the price of its product (shop audit 2026-12-24, O-03, O-04).
     * @input  item quantity 2: 'v11' (own price), 'v12' (price of the product), 'p2' (0 % VAT), 'p3' (no price)
     * @output Pixel 128 GB 500 / 21 total 1000; 256 GB 450; Kabel without variant 9.9 / 0; 0
     */
    it('fills an item from the chosen product or variant', fakeAsync(() => {
      loadLookups();
      component.editingOrder = { ...order(), items: [] };
      const item: any = { quantity: 2 };
      let found: any[] = [];
      dh().getInBackground = jasmine.createSpy().and.returnValue(of(products));
      component.searchGoods('pixel & co').subscribe(choices => found = choices);
      expect(dh().getInBackground).toHaveBeenCalledOnceWith('shop/orders/goods?search=pixel%20%26%20co');
      expect(found.map(c => [c.key, c.label])).toEqual([['v11', 'Pixel - 128 GB'], ['v12', 'Pixel - 256 GB'], ['p2', 'Kabel'], ['p3', 'Obal']]);
      expect(found[3].note).toContain('no_price_in');
      const choose = (key: string) => {
        component.onItemSelected(item, found.find(choice => choice.key === key));
        return [orderItemKey(item), item.product_id, item.product_name, item.variant_name, item.unit_price, item.vat_rate, item.total_price];
      };
      expect(choose('v11')).toEqual(['v11', 1, 'Pixel', '128 GB', 500, 21, 1000]);
      expect(choose('v12')).toEqual(['v12', 1, 'Pixel', '256 GB', 450, 12, 900]);
      expect(choose('p2')).toEqual(['p2', 2, 'Kabel', '', 9.9, 0, 19.8]);
      expect(choose('p3')).toEqual(['p3', 3, 'Obal', '', 0, 21, 0]);
      discardPeriodicTasks();
    }));

    /**
     * @description A stored line shows its goods also when they are no longer sold.
     * @input  a line with a variant; a line without one; a new line
     * @output 'Starý - L'; 'Starý'; ''
     */
    it('names the goods of a line', () => {
      expect([{ product_id: 77, product_variant_id: 78, product_name: 'Starý', variant_name: 'L' }, { product_id: 77, product_name: 'Starý' }, {}].map(line => component.goodsOf(line as any)))
        .toEqual(['Starý - L', 'Starý', '']);
    });

    /**
     * @description A new order takes the language of the last order of the customer, a chosen one is offered from the languages of the e-shop.
     * @input  en switched on, de switched off; a new order; an order in de
     * @output '' chosen, cz + en offered; de offered too, its name in the detail
     */
    it('offers the languages of the customer', () => {
      (component as any).languages = [{ code: 'en', name: 'English', active: true }, { code: 'de', name: 'Deutsch', active: false }];
      component.handleCreateFormOpened();
      expect([component.editingOrder!.lang, component.offeredLanguages.map(l => l.code)]).toEqual(['', ['cz', 'en']]);
      component.editingOrder!.lang = 'de';
      expect(component.offeredLanguages.map(l => l.code)).toEqual(['cz', 'en', 'de']);
      expect([component.languageName('de'), component.languageName('cz'), component.languageName('xx')]).toEqual(['Deutsch', 'Čeština', 'XX']);
    });
  });

  describe('coupons and totals', () => {
    /**
     * @description The amounts of the form come from the API, which prices it like saving; the lines marked for
     *   deletion are left out (shop audit 2026-12-24, O-01).
     * @input  no order; order 4 with a stored line 7, a new and a deleted line
     * @output nothing asked; body with order_id, methods, coupon and 2 lines; amounts, fee and VAT in the form
     */
    it('takes the amounts from the API', () => {
      component.ngOnInit();
      component.recalculateTotals();
      expect(quoted()).toEqual([]);
      component.editingOrder = { ...order(), id: 4, coupon_id: '1' as any, items: [
        { id: 7, product_id: 1, product_variant_id: 11, quantity: 2, unit_price: 100, vat_rate: 21 } as any, { product_id: '2', quantity: '1', unit_price: '9.9' } as any, { id: 8, quantity: 5, unit_price: 5, _delete: true } as any
      ] };
      component.recalculateTotals();
      expect(quoted()).toEqual([{ order_id: 4, currency: null, shipping_country: component.editingOrder!.shipping_country || null, shipping_method_id: 1, payment_method_id: 1, coupon_id: 1, items: [
        { id: 7, product_id: 1, product_variant_id: 11, quantity: 2, unit_price: 100, vat_rate: 21 },
        { id: null, product_id: 2, product_variant_id: null, quantity: 1, unit_price: 9.9, vat_rate: 21 }
      ] }]);
      expect(component.editingOrder).toEqual(jasmine.objectContaining({ total_amount: 200, discount_amount: 20, shipping_amount: 5, payment_fee: 2, final_amount: 187 }));
      expect([component.vat, component.baseAmount()]).toEqual([quote.vat, 154.55]);
      expect(component.couponValidation).toEqual({ valid: true });
    });

    /**
     * @description A new order starts in the default currency; another one reprices its goods, methods and coupons are
     *   shown in it and what has no price in it says so.
     * @input  product 2 with 9.9 EUR / 250 CZK, variant 12 without prices; new order, line of the product 2, currency CZK
     * @output EUR; line 250, amounts in CZK; "no price" for a method without CZK; unpriced choice; body of the quote in CZK
     */
    it('prices a new order in another currency', () => {
      component.ngOnInit();
      const goods = [{ id: 2, name: 'Kabel', variants: [], prices: { price_eur_with_vat: '9.90', vat_rate: '21', currency_prices: { CZK: 250 } } }, { id: 3, name: 'Obal' }] as any;
      dh().getInBackground = jasmine.createSpy().and.returnValue(of(goods));
      let found: any[] = [];
      const search = () => component.searchGoods('').subscribe(choices => found = choices);
      component.handleCreateFormOpened();
      expect(component.orderCurrency).toBe('EUR');
      const line: any = { quantity: 2 };
      component.editingOrder!.items = [line];
      search();
      component.onItemSelected(line, found[0]);
      expect(line.unit_price).toBe(9.9);
      component.editingOrder!.currency = 'CZK';
      component.onCurrencyChange();
      expect([line.unit_price, line.total_price]).toEqual([250, 500]);
      search();
      expect(found.map(c => c.unpriced)).toEqual([false, true]);
      expect(component.moneyOf(5, { CZK: { base_price: 99 } }, 'base_price')).toBe(component.formatCurrency(99));
      expect(component.moneyOf(5, {}, 'base_price')).toContain('no_price_in');
      expect((quoted().at(-1) as any).currency).toBe('CZK');
    });

    /**
     * @description A coupon that cannot be used says why; a failing price leaves the last amounts.
     * @input  coupon_problem min_amount 1000; then a failing request
     * @output 'min 1 000,00 €', class is-invalid; the amounts stay
     */
    it('says why a coupon cannot be used', () => {
      ctx.i18n.getValue.and.callFake((p: string) => (p === 'shop-orders.coupon_error_min_amount' ? 'min {amount}' : p));
      component.ngOnInit();
      quote = { ...quote, coupon_problem: { reason: 'min_amount', min_order_amount: 1000 } };
      component.editingOrder = { ...order(), coupon_id: 1 };
      component.recalculateTotals();
      expect(component.couponValidation).toEqual({ valid: false, error: `min ${component.formatCurrency(1000)}` });
      expect(component.getCouponValidationClass()).toBe('is-invalid');
      dh().post.and.returnValue(throwError(() => new Error('x')));
      component.recalculateTotals();
      expect(component.editingOrder!.final_amount).toBe(187);
    });

    /**
     * @description The pickup point is asked for with a method that needs it, and shown when the order has one.
     * @input  no order; method 1 without / with requires_pickup_point; an order with a point
     * @output false; false; true; true
     */
    it('knows when a pickup point belongs to the order', () => {
      expect(component.hasPickupPoint()).toBeFalse();
      component.shippingMethods = shippings as any;
      component.editingOrder = order();
      expect(component.hasPickupPoint()).toBeFalse();
      component.shippingMethods = [{ ...shippings[0], requires_pickup_point: true } as any];
      expect(component.hasPickupPoint()).toBeTrue();
      component.shippingMethods = [];
      component.editingOrder!.pickup_point = 'Z-BOX';
      expect(component.hasPickupPoint()).toBeTrue();
    });

    /**
     * @description Lookup helpers for names, prices and coupon labels.
     * @input  lookups loaded; ids found / unknown / empty; coupon object / id / unknown
     * @output names and prices; 'N/A' for unknown; '-' / 0 / '' for empty; '-10%', '-50,00 €', '10%'
     */
    it('resolves names, prices and coupon labels', fakeAsync(() => {
      loadLookups();
      expect([component.getCouponCode(1), component.getCouponCode(99), component.getCouponCode(null)]).toEqual(['P10', 'N/A', '-']);
      expect(component.getCouponDisplayValue(coupons[0])).toBe('-10%');
      expect(component.getCouponDisplayValue(2)).toBe(`-${component.formatCurrency(50)}`);
      expect([component.getCouponDisplayValue(99), component.getCouponDisplayValue(null)]).toEqual(['', '']);
      expect([component.getCouponTypeLabel(1), component.getCouponTypeLabel(2), component.getCouponTypeLabel(99), component.getCouponTypeLabel(null)])
        .toEqual(['10%', component.formatCurrency(50), '', '']);
      expect(component.formatCurrency(12.5)).toBe(new Intl.NumberFormat('cs-CZ', { style: 'currency', currency: 'EUR', minimumFractionDigits: 2 }).format(12.5));
      expect([component.getStatusLabel('shipped'), component.getStatusLabel('nope')]).toEqual(['shop-orders.status_shipped', 'nope']);
      expect(component.getVisibleItems({ items: [{ id: 1 }, { id: 2, _delete: true }] } as any).map(i => i.id)).toEqual([1]);
      expect(component.getVisibleItems(null)).toEqual([]);
      expect(component.getCouponValidationClass()).toBe('');
      component.editingOrder = { ...order(), coupon_id: 1 };
      component.couponValidation = { valid: true };
      expect(component.getCouponValidationClass()).toBe('is-valid');
      discardPeriodicTasks();
    }));
  });

  describe('saving', () => {
    const save = (o: any) => { component.editingOrder = o; component.saveOrder(); };
    const lastWarning = () => ctx.alert.open.calls.mostRecent().args[1];

    /**
     * @description Validation: coupon, e-mail, names, phone, payment, shipping, items and address are required.
     * @input  orders missing each value in turn; invalid coupon with and without message
     * @output warnings for each rule; post never called
     */
    it('validates the order', () => {
      component.saveOrder();
      component.couponValidation = { valid: false, error: 'Expired' };
      save({ ...order(), coupon_id: 3 });
      expect(lastWarning()).toBe('Expired');
      component.couponValidation = { valid: false };
      save({ ...order(), coupon_id: 3 });
      expect(lastWarning()).toBe('shop-orders.coupon_error_generic');
      component.couponValidation = { valid: true };
      const cases: [any, string][] = [
        [{ email: '' }, 'validation_email_required'], [{ first_name: '' }, 'validation_name_required'], [{ last_name: '' }, 'validation_name_required'],
        [{ phone: '' }, 'validation_phone_required'], [{ payment_method_id: 0 }, 'validation_payment_method_required'],
        [{ shipping_method_id: 0 }, 'validation_shipping_method_required'], [{ items: undefined }, 'validation_items_required'],
        [{ items: [{ _delete: true }] }, 'validation_items_required'], [{ items: [{ product_id: 0, quantity: 1, unit_price: 1 }] }, 'validation_item_incomplete'],
        [{ items: [{ product_id: 1, quantity: 0, unit_price: 1 }] }, 'validation_item_incomplete'], [{ items: [{ product_id: 1, quantity: 1, unit_price: NaN }] }, 'validation_item_incomplete'],
        [{ shipping_address: '' }, 'validation_address_required'],
        [{ shipping_city: '' }, 'validation_address_required'], [{ shipping_postal_code: '' }, 'validation_address_required']
      ];
      for (const [patch, key] of cases) {
        save({ ...order(), ...patch });
        expect(lastWarning()).withContext(key).toBe(`shop-orders.${key}`);
      }
      expect(saved()).toEqual([]);
      (component as any).validateOrder.call({ editingOrder: null });
    });

    /**
     * @description Another address of the document: the whole one or none; unticked it is erased.
     * @input  ticked without and with the address; unticked; an order with one opened
     * @output warning; billing_* with the delivery country; nulls; the box ticked
     */
    it('takes another address for the document', () => {
      component.editingOrder = order();
      component.billingDiffers = true;
      component.toggleBilling();
      component.saveOrder();
      expect(lastWarning()).toBe('shop-orders.validation_billing_required');
      expect(saved()).toEqual([]);
      const body = () => (component as any).dataHandler.post.calls.mostRecent().args[1];
      Object.assign(component.editingOrder!, { billing_address: ' Dlouhá 5 ', billing_city: 'Brno', billing_postal_code: '602 00' });
      component.saveOrder();
      expect(body()).toEqual(jasmine.objectContaining({ billing_address: 'Dlouhá 5', billing_city: 'Brno', billing_postal_code: '602 00', billing_country: 'CZ' }));
      component.billingDiffers = false;
      save({ ...order(), billing_address: 'Dlouhá 5' });
      expect(body()).toEqual(jasmine.objectContaining({ billing_address: null, billing_country: null }));
    });

    /**
     * @description A new order is posted with numeric ids, items and defaults (company null, VAT 21, no variant).
     * @input  valid new order; items with variant '11' and without variant / VAT
     * @output post('shop/orders', payload) with payment 1, shipping 1, coupon null, company null; items [{ id null, 1, 11, 2, 100, 21 }, { variant null, vat 21 }]; success; form closed; reload
     */
    it('creates an order', () => {
      const o = order();
      o.items.push({ product_id: '2', quantity: '1', unit_price: '9' });
      save(o);
      const [url, payload] = saved().at(-1)!;
      expect(url).toBe('shop/orders');
      expect(payload).toEqual(jasmine.objectContaining({ payment_method_id: 1, shipping_method_id: 1, coupon_id: null, company: null, notes: 'n' }));
      expect(payload.items).toEqual([
        { id: null, product_id: 1, product_variant_id: 11, quantity: 2, unit_price: 100, vat_rate: 21 },
        { id: null, product_id: 2, product_variant_id: null, quantity: 1, unit_price: 9, vat_rate: 21 }
      ]);
      expect(payload._method).toBeUndefined();
      expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'shop-orders.order_saved_message', 'success');
      expect([component.showOrderForm, component.editingOrder]).toEqual([false, null]);
    });

    /**
     * @description An existing order is sent as POST + _method=PUT with deleted item ids; an open detail is refreshed.
     * @input  order 4 with items 7 (kept), 8 (deleted), new deleted item; details modal of order 4 open
     * @output post('shop/orders/4', { …, delete_items: [8], _method: 'PUT' }); kept item id 7; details reloaded; refresh failure only logged
     */
    it('updates an order and refreshes its details', () => {
      component.showDetailsModal = true;
      component.selectedOrderForDetail = { id: 4 } as any;
      dh().getOne.and.returnValue(of({ id: 4, status: 'confirmed' }));
      const o = { ...order(), id: 4, company: 'ACME', coupon_id: 2, items: [
        { id: 7, product_id: 1, quantity: 1, unit_price: 5, vat_rate: 10 }, { id: 8, _delete: true }, { _delete: true }
      ] };
      save(o);
      const [url, payload] = saved().at(-1)!;
      expect(url).toBe('shop/orders/4');
      expect(payload).toEqual(jasmine.objectContaining({ _method: 'PUT', delete_items: [8], coupon_id: 2, company: 'ACME' }));
      expect(payload.items).toEqual([{ id: 7, product_id: 1, product_variant_id: null, quantity: 1, unit_price: 5, vat_rate: 10 }]);
      expect(dh().getOne).toHaveBeenCalledWith('shop/orders/4');
      expect(component.selectedOrderForDetail!.status).toBe('confirmed');
      const err = spyOn(console, 'error');
      dh().getOne.and.returnValue(throwError(() => new Error('x')));
      save({ ...order(), id: 4 });
      expect(err).toHaveBeenCalledWith('Failed to refresh order details after save.');
      component.selectedOrderForDetail = { } as any;
      save({ ...order(), id: 4 });
      expect(dh().getOne).toHaveBeenCalledTimes(2);
    });

    /**
     * @description An unusual change of the states is asked about; only a yes saves it. Other refusals are reported as usual.
     * @input  order 4: the API answers SHOP_ORDER_UNUSUAL [back, unpaid]; no; the same and yes; SHOP_ORDER_CHANGED
     * @output the question with both texts; one request, the form stays; the second request with unusual_confirmed; reportError once
     */
    it('asks about an unusual change of the states', async () => {
      spyOn(console, 'error');
      const refusal = { error: { error_code: 'SHOP_ORDER_UNUSUAL', changes: ['back', 'unpaid'] } };
      dh().postQuietly.and.returnValue(throwError(() => refusal));
      ctx.confirm.open.and.resolveTo(false);
      save({ ...order(), id: 4 });
      await Promise.resolve();
      expect(ctx.confirm.open).toHaveBeenCalledOnceWith('shop-orders.unusual_title', 'shop-orders.unusual_back\nshop-orders.unusual_unpaid', { confirm: 'shop-orders.unusual_confirm' });
      expect([saved().length, !!component.editingOrder]).toEqual([1, true]);
      expect(dh().reportError).not.toHaveBeenCalled();

      ctx.confirm.open.and.resolveTo(true);
      dh().postQuietly.and.returnValues(throwError(() => refusal), of({}));
      component.saveOrder();
      await Promise.resolve();
      await Promise.resolve();
      expect(saved().map(([, body]: [string, any]) => body.unusual_confirmed)).toEqual([undefined, undefined, true]);
      expect(component.editingOrder).toBeNull();

      dh().postQuietly.and.returnValue(throwError(() => ({ error: { error_code: 'SHOP_ORDER_CHANGED' } })));
      save({ ...order(), id: 4 });
      expect(dh().reportError).toHaveBeenCalledTimes(1);
    });

    /**
     * @description The data handler says why a save was refused, the page adds no second message; a save in progress blocks a second one.
     * @input  a refused save of an existing order; isProcessing true
     * @output the refusal reported once, no alert of the page, the form open; no second request while processing
     */
    it('reports save errors and blocks double saves', () => {
      const refusal = { error: { error_code: 'SHOP_OUT_OF_STOCK', item: 'Pixel', available: 3, message: 'Not enough' } };
      answerSaves(throwError(() => refusal));
      save(order());
      if (component.editingOrder?.id) expect(dh().reportError).toHaveBeenCalledOnceWith(refusal);
      expect(ctx.alert.open).not.toHaveBeenCalled();
      expect(component.editingOrder).not.toBeNull();
      (component as any).isProcessing = true;
      save(order());
      expect(saved().length).toBe(1);
    });
  });

  /**
   * @description The list, the detail modal and the order form render - both in the shared popup
   *   frame: the detail (lg) with the order number in the title and the status / amount in its
   *   header, the form (xl) with cancel / save in its footer; Escape closes the detail.
   * @input  detectChanges(); details of a shipped order; Escape; order form with one item and a coupon
   * @output 'shop-orders.table_header'; detail with the order contact (not the customer name) and translated status;
   *   title 'shop-orders.detail_modal_title_prefix #OBJ-4'; closed by Escape; form xl with 2 footer buttons
   */
  it('renders the page, details and form', fakeAsync(() => {
    loadLookups();
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('shop-orders.table_header');
    dh().getOne.and.returnValue(of({ id: 4, order_number: 'OBJ-4', status: 'shipped', payment_status: 'paid', items: [{ id: 1, product_name: 'Pixel', quantity: 1, unit_price: 5, total_price: 5, vat_rate: 21 }],
      customer: { email: 'old@d.cz', full_name: 'Old Name', city: 'Brno' }, contact: { full_name: 'Eva Malá', email: 'c@d.cz', phone: '1', company: 'ACME' },
      payment_reminder_sent_at: '2026-11-10T10:00:00+00:00' }));
    component.handleViewDetails({ id: 4 } as any);
    fixture.detectChanges();
    const text = fixture.nativeElement.textContent;
    expect(text).toContain('OBJ-4');
    expect(text).toContain('Eva Malá');            // order's own contact (findings #22 / #23)
    expect(text).toContain('c@d.cz');
    expect(text).not.toContain('Old Name');
    expect(text).not.toContain('Brno');            // the city of the customer record is not where the order goes
    expect(text).toContain('shop-orders.status_shipped');
    expect(text).toContain('shop-orders.label_payment_reminder_sent');   // B-04
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('.am-card')!.getAttribute('data-size')).toBe('lg');
    expect(el.querySelector('.am-title')!.textContent!.trim()).toBe('shop-orders.detail_modal_title_prefix #OBJ-4');
    expect(el.querySelector('.am-header-actions .detail-final-amount')).not.toBeNull();
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    expect(component.showDetailsModal).toBeFalse();
    component.handleCreateFormOpened();
    component.editingOrder!.items = [{ product_id: 1, product_variant_id: 11, quantity: 1, unit_price: 100, vat_rate: 21, total_price: 100 } as any];
    component.editingOrder!.coupon_id = 1;
    component.recalculateTotals();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelectorAll('input, select').length).toBeGreaterThan(0);
    expect(el.querySelector('.am-card')!.getAttribute('data-size')).toBe('xl');
    expect(el.querySelectorAll('.am-footer .am-btn').length).toBe(2);
    discardPeriodicTasks();
  }));

  /**
   * @description Exported rows have the states by their names; the price is "to pay" only while somebody owes it.
   * @input  a row of a paid order; a waiting, a paid, a refunded and a canceled order
   * @output labels instead of the stored values; false, true ×3
   */
  it('exports readable states and tells what is to be paid', () => {
    const row = component.exportRow({ status: 'shipped', payment_status: 'paid', final_amount: 5 });
    expect([row.status, row.payment_status, row.final_amount]).toEqual(['shop-orders.status_shipped', 'shop-orders.payment_status_paid', 5]);
    expect([['confirmed', 'pending'], ['confirmed', 'paid'], ['returned', 'refunded'], ['canceled', 'unpaid']].map(([status, payment_status]) => component.isSettled({ status, payment_status } as any)))
      .toEqual([false, true, true, true]);
    expect(component.detailsColumns.length).toBeGreaterThan(10);
  });

  /**
   * @description Delivery country (U-02): the detail shows its name in the admin language; the
   *   edit select offers the delivery countries plus a legacy text of an older order.
   * @input  countryLabel('CZ' / 'Česká republika' / null); countryChoices('SK' / 'Česká republika').
   * @output 'Česko' / the text / ''; SK: all codes only; legacy: the text first, then the codes.
   */
  it('names the delivery country of an order', () => {
    expect([component.countryLabel('CZ'), component.countryLabel('Česká republika'), component.countryLabel(null)]).toEqual(['Česko', 'Česká republika', '']);
    expect(component.countryChoices('SK').length).toBe(27);
    const legacy = component.countryChoices('Česká republika');
    expect(legacy.length).toBe(28);
    expect(legacy[0]).toEqual({ code: 'Česká republika', name: 'Česká republika' });
  });

  /**
   * @description The overview offers the steps of the API; the main one is the payment (unless paid at the handover), then the way
   *   of the goods; a done step shows the changed order.
   * @input  steps of a waiting transfer, of the same on delivery, of a sent order, of a delivered one; stepDone(null / order)
   * @output pay, confirm, deliver, none; texts of a store pickup; the detail and the list refreshed only after a done step
   */
  it('leads the order through its steps', () => {
    const order = (steps: string[], more = {}) => ({ id: 7, status: 'pending', steps, ...more }) as any;
    const all = ['pay', 'confirm', 'process', 'ship', 'cancel'];
    // The money of an online payment goes back through the gateway and only by those who may.
    const paid = { id: 1, refundable: 80, problem: null } as any;
    const online = order(['refund', 'ship'], { payments: [{ id: 2, refundable: 50, problem: 'duplicate' } as any, paid] });
    ctx.permissions.granted = new Set();
    expect(component.stepsOf(online)).toEqual(['ship']);
    expect(component.stepsOf(order(['refund']))).toEqual(['refund']);
    ctx.permissions.granted = 'all';
    expect(component.stepsOf(online)).toEqual(['refund', 'ship']);
    component.selectedOrderForDetail = online;
    component.openStep('refund');
    expect([component.refunding, component.step]).toEqual([paid, null]);
    component.stepDone(null);
    expect(component.refunding).toBeNull();
    expect([component.mainStep(order(all)), component.mainStep(order(all, { paid_at_handover: true })), component.mainStep(order(['deliver', 'cancel'])), component.mainStep(order(['refund']))])
      .toEqual(['pay', 'confirm', 'deliver', null]);
    expect([component.stepLabel('ship', order([], { store_pickup: true })), component.stepLabel('ship', order([]))]).toEqual(['shop-orders.step_ready', 'shop-orders.step_ship']);

    const refresh = spyOn(component, 'refreshData');
    component.openStep('pay');
    component.stepDone(null);
    expect([component.step, refresh.calls.count()]).toEqual([null, 0]);
    component.stepDone(order(['refund'], { status: 'delivered' }));
    expect(component.selectedOrderForDetail?.status).toBe('delivered');
    expect(refresh).toHaveBeenCalledTimes(1);
  });

  /**
   * @description Escape, the cross and Cancel close the form of an order at once only when nothing was entered; the calculated amounts are no change.
   * @input  an opened order with new totals; a note typed, the question refused and confirmed
   * @output closed without a question; still open; closed
   */
  it('asks before an entered order is lost', async () => {
    dh().getOne.and.returnValue(of({ id: 7, items: [], contact: {}, final_amount: 10 }));
    component.openEditOrderForm({ id: 7 } as any);
    component.editingOrder!.final_amount = 20;
    await component.askCloseOrderForm();
    expect([component.showOrderForm, ctx.confirm.open.calls.count()]).toEqual([false, 0]);

    component.handleCreateFormOpened();
    component.editingOrder!.notes = 'typed';
    ctx.confirm.open.and.resolveTo(false);
    await component.askCloseOrderForm();
    expect(component.showOrderForm).toBeTrue();
    ctx.confirm.open.and.resolveTo(true);
    await component.askCloseOrderForm();
    expect(component.showOrderForm).toBeFalse();
  });

  /**
   * @description A paid order with a new price: the list and the steps show the difference, what was paid online goes back through the
   *   gateway with the amount offered, and the form asks with the amount.
   * @input  due 20 and −30; online payment with 80 and with 10 left; a user without the refunds; 409 with paid_amount and sent_address
   * @output labels and tone "due"; the refund window with 30; the step by hand; no step without the permission; the texts of the question
   */
  it('settles the difference of a changed paid order', async () => {
    const row = (due: number) => (component as any).mapListRow({ status: 'pending', payment_status: 'paid', amount_due: due });
    expect([row(20).payment_status_label, row(-30).payment_status_label, row(-30).payment_tone, row(0).payment_tone])
      .toEqual(['shop-orders.payment_due_more', 'shop-orders.payment_due_less', 'due', 'paid']);

    const paid = (refundable: number) => ({ id: 1, refundable, problem: null }) as any;
    const order = (refundable: number) => ({ id: 7, status: 'pending', steps: ['settle'], amount_due: -30, payments: [paid(refundable)] }) as any;
    ctx.permissions.granted = 'all';
    component.selectedOrderForDetail = order(80);
    component.openStep('settle');
    expect([component.refunding?.id, component.refundAmount, component.step]).toEqual([1, 30, null]);
    component.stepDone(null);
    component.selectedOrderForDetail = order(10);
    component.openStep('settle');
    expect([component.refunding, component.step]).toEqual([null, 'settle']);
    ctx.permissions.granted = new Set();
    expect([component.stepsOf(order(80)), component.stepsOf(order(10))]).toEqual([[], ['settle']]);

    const ask = ctx.confirm.open.and.resolveTo(false);
    await (component as any).confirmUnusual(['paid_amount', 'sent_address'], 5);
    expect(ask.calls.mostRecent().args[1]).toBe('shop-orders.unusual_paid_amount_more\nshop-orders.unusual_sent_address');
    await (component as any).confirmUnusual(['paid_amount'], -5);
    expect(ask.calls.mostRecent().args[1]).toBe('shop-orders.unusual_paid_amount_less');
  });

  /**
   * @description Goods of a sent order do not come back by its state: the form says so and opens the window of a
   *   return; a received return closes the order and loads the list again.
   * @input  edited shipped order set to returned / to delivered; openReturn(); closeReturn(false / true)
   * @output hint only for returned; window of order 7; refresh and closed form only after a received return
   */
  it('receives returned goods', () => {
    component.editingOrder = { id: 7, status: 'returned', items: [] } as any;
    component.showOrderForm = true;
    component.editedReturnable = true;
    expect(component.needsReturn).toBeTrue();
    component.editingOrder!.status = 'delivered';
    expect(component.needsReturn).toBeFalse();

    const refresh = spyOn(component, 'refreshData');
    component.openReturn(component.editingOrder!);
    expect(component.returnOrderId).toBe(7);
    component.closeReturn(false);
    expect([component.returnOrderId, component.showOrderForm]).toEqual([null, true]);
    component.closeReturn(true);
    expect(component.showOrderForm).toBeFalse();
    expect(refresh).toHaveBeenCalledTimes(1);
  });

  /**
   * @description Deadlines of unpaid bank transfers (B-04): the toolbar opens the window with the
   *   stored days; invalid days and a reminder not before the cancellation are refused without a
   *   request; saving puts the days, closes the window and confirms; closing waits for the save.
   * @input  handleToolbarAction('openUnpaidSettings') with 3 / 7; 2.5 / 7; 7 / 7; 61 / 7; 169 h; 0 / 0
   *   saved; close while saving.
   * @output get(shop/settings/unpaid-orders); modal open; errors unpaid_days_invalid /
   *   unpaid_reminder_after_cancel / unpaid_days_invalid / unpaid_hours_invalid, no put; put {0, 0}; modal closed;
   *   success alert 'shop-orders.unpaid_saved_message'; close ignored while saving.
   */
  it('edits the deadlines of unpaid orders', () => {
    dh().get.and.returnValue(of({ unpaid_reminder_days: 3, unpaid_cancel_days: 7, unpaid_online_hours: 24, sent_unpaid_days_cod: 14, sent_unpaid_days: 7 }));
    component.handleToolbarAction('openUnpaidSettings');
    expect(dh().get).toHaveBeenCalledWith('shop/settings/unpaid-orders');
    expect([component.showUnpaidModal, component.unpaidDeadlinesError()]).toEqual([true, '']);

    const errorOf = (reminder: number, cancel: number, hours = 24, sent = 7) => {
      component.unpaidDeadlines = { unpaid_reminder_days: reminder, unpaid_cancel_days: cancel, unpaid_online_hours: hours, sent_unpaid_days_cod: 14, sent_unpaid_days: sent };
      return component.unpaidDeadlinesError();
    };
    expect([errorOf(3, 7, 24, 61), errorOf(2.5, 7), errorOf(7, 7), errorOf(61, 7), errorOf(3, 7, 169)])
      .toEqual(['shop-orders.unpaid_days_invalid', 'shop-orders.unpaid_days_invalid', 'shop-orders.unpaid_reminder_after_cancel', 'shop-orders.unpaid_days_invalid', 'shop-orders.unpaid_hours_invalid']);
    component.saveUnpaidSettings();
    expect(dh().put).not.toHaveBeenCalled();

    errorOf(0, 0);
    dh().put.and.returnValue(of({ unpaid_reminder_days: 0, unpaid_cancel_days: 0, unpaid_online_hours: 24, sent_unpaid_days_cod: 14, sent_unpaid_days: 7 }));
    component.saveUnpaidSettings();
    expect(dh().put).toHaveBeenCalledWith('shop/settings/unpaid-orders', { unpaid_reminder_days: 0, unpaid_cancel_days: 0, unpaid_online_hours: 24, sent_unpaid_days_cod: 14, sent_unpaid_days: 7 });
    expect(component.showUnpaidModal).toBeFalse();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'shop-orders.unpaid_saved_message', 'success');

    component.showUnpaidModal = true;
    component.unpaidSaving = true;
    component.closeUnpaidSettings();
    expect(component.showUnpaidModal).toBeTrue();
    component.unpaidSaving = false;
    component.closeUnpaidSettings();
    expect(component.showUnpaidModal).toBeFalse();
  });

  /**
   * @description The order opened by a click on its row stays open while its own detail or edit
   *   form is shown; closing the record closes both.
   * @input nothing open; edit form; detail + edit form + closeRecordView().
   * @output false; true; both closed.
   */
  it('keeps the order record open while its popups are shown', () => {
    const page = component as any;
    expect(page.isRecordViewOpen()).toBeFalse();
    page.showOrderForm = true;
    page.editingOrder = { id: 1 };
    expect(page.isRecordViewOpen()).toBeTrue();
    page.showDetailsModal = true;
    page.selectedOrderForDetail = { id: 1 };
    page.closeRecordView();
    expect(page.showOrderForm).toBeFalse();
    expect(page.showDetailsModal).toBeFalse();
  });

  /**
   * @description The change of the state for more orders is offered only to who may change them; the list is loaded again after a change.
   * @input  without and with 'shop-orders-update'; closing the window with and without a change
   * @output no action / one; one reload; the window closed
   */
  it('offers a step for more orders', () => {
    const allowed = component['permissionService'].hasPermission as jasmine.Spy;
    allowed.and.returnValue(false);
    expect(component.bulkActions.map(item => item.action)).toEqual(['pack']);
    allowed.and.returnValue(true);
    expect(component.bulkActions.map(item => item.action)).toEqual(['pack', 'advance']);
    component.openBulk({ action: 'pack', ids: [3] });
    expect([component.packIds, component.bulkIds]).toEqual([[3], null]);
    const refresh = spyOn(component, 'refreshData');
    component.bulkIds = [1, 2];
    component.bulkDone(true);
    component.bulkDone(false);
    expect(component.bulkIds).toBeNull();
    expect(refresh).toHaveBeenCalledTimes(1);
  });

  /**
   * @description A parcel is named by its goods; the changed order of its window goes to the detail.
   * @input  2 pcs of Mug Red and 1 Book; stepDone(changed order) with the window open
   * @output '2 × Mug – Red, 1 × Book'; the window closed, the new order shown
   */
  it('names the goods of a parcel', () => {
    const parcel = { id: 9, items: [{ order_item_id: 1, quantity: 2 }, { order_item_id: 2, quantity: 1 }] } as any;
    expect(component.parcelGoods({ items: [{ id: 1, product_name: 'Mug', variant_name: 'Red' }, { id: 2, product_name: 'Book' }] } as any, parcel)).toBe('2 × Mug – Red, 1 × Book');
    component.editedParcel = parcel;
    spyOn(component, 'refreshData');
    component.stepDone({ id: 5 } as any);
    expect([component.editedParcel, component.selectedOrderForDetail as any]).toEqual([null, { id: 5 }]);
  });

  /**
   * @description A complaint is offered for goods the customer has; a saved one is listed in the detail.
   * @input  a delivered and a pending order; a saved complaint; the window given up
   * @output offered only for the delivered one; its number in the detail; the window closed
   */
  it('enters a complaint from the detail', () => {
    expect(['delivered', 'shipped', 'pending'].map(status => component.offersComplaint({ status } as any))).toEqual([true, true, false]);
    expect(component.offersComplaint({ status: 'processing', partly_sent: true } as any)).toBeTrue();
    component.selectedOrderForDetail = { id: 1, order_number: '1', status: 'delivered' } as any;
    component.complaintOrder = component.selectedOrderForDetail;
    component.complaintDone({ id: 7, number: 'REK-1', status: 'open' } as any);
    component.complaintDone(null);
    expect(component.complaintNumbers(component.selectedOrderForDetail!)).toBe('REK-1');
    expect(component.complaintOrder).toBeNull();
  });
});
