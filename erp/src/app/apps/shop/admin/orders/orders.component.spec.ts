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
  const payments = [{ id: 1, name: 'Dobírka', price: 2 }, { id: 2, name: 'Převod', price: 0 }];
  const shippings = [{ id: 1, name: 'PPL', base_price: 5 }];
  const coupons = [
    { id: 1, code: 'P10', discount_type: 'percent', discount_value: 10, is_active: true },
    { id: 2, code: 'F50', discount_type: 'fixed', discount_value: 50, is_active: true },
    { id: 3, code: 'OFF', discount_type: 'fixed', discount_value: 5, is_active: false }
  ];
  const lookups = () => {
    dh().getCollection.and.callFake((url: string) => of(
      url.startsWith('shop/products') ? products : url.startsWith('shop/payment_methods') ? payments
        : url.startsWith('shop/shipping_methods') ? shippings : url.startsWith('shop/coupons') ? coupons : []));
  };
  /** Answers of the API: the price of the form (shop/orders/quote) and everything else. */
  let quote: any;
  const saved = () => dh().post.calls.allArgs().filter(([url]: [string]) => url !== 'shop/orders/quote');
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
        ['status', 'eq', 'pending'], ['status', 'eq', 'confirmed'], ['status', 'eq', 'processing'], ['status', 'eq', 'shipped'],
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
      expect(JSON.parse(component.filters['conditions'] as string).length).toBe(4);
    });

    /**
     * @description Toolbar actions call their handlers; nothing runs while an order is loading.
     * @input  handleToolbarAction(each action) with an activeTable spy; then while processing
     * @output filter panel toggled; create form open; graph builder open; e-mail template editor
     *   open (38 labels: withdrawal text multiline without sample, reminder / cancellation / withdrawal texts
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
      expect(component.emailTemplateRows.length).toBe(38);
      expect(component.emailTemplateRows.find(r => r.key === 'reminder_subject')).toEqual({ key: 'reminder_subject', sample: '', preview: false, section: 'email_tpl_section_unpaid' });
      expect(component.emailTemplateRows.filter(r => r.preview === false).map(r => r.key))
        .toEqual(['payment_details_header', 'reminder_subject', 'label_pay_by', 'reminder_intro', 'canceled_subject', 'canceled_intro',
          'withdrawal_link', 'withdrawal_subject', 'withdrawal_intro', 'withdrawal_statement', 'label_withdrawal_scope', 'withdrawal_scope_all', 'label_withdrawal_name', 'label_withdrawal_sent_at']);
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
     * @description Init loads orders newest first and every lookup; a product with variants is offered by its variants.
     * @input  ngOnInit()
     * @output getPaginatedData('shop/orders', …) exactly twice (active + trash, finding #18) sorted by
     *   created_at desc; products 3; 4 choices of the line from one request; payment, shipping, coupons loaded
     */
    it('loads orders and lookups', fakeAsync(() => {
      loadLookups();
      expect(ctx.genericTable.getPaginatedData.calls.first().args[0]).toBe('shop/orders');
      const orderCalls = ctx.genericTable.getPaginatedData.calls.allArgs().filter(a => a[0] === 'shop/orders');
      expect(orderCalls.length).toBe(2);
      orderCalls.forEach(a => expect(a[3]).toEqual(jasmine.objectContaining({ sort_by: 'created_at', sort_direction: 'desc' })));
      expect(component.filters).toEqual({ sort_by: 'created_at', sort_direction: 'desc' });
      expect(component.products.length).toBe(3);
      expect(component.itemChoices.map(c => [c.key, c.label])).toEqual([['v11', 'Pixel - 128 GB'], ['v12', 'Pixel - 256 GB'], ['p2', 'Kabel'], ['p3', 'Obal']]);
      expect(dh().getCollection.calls.allArgs().filter((a: any[]) => a[0].startsWith('shop/products')).length).toBe(1);
      expect([component.paymentMethods.length, component.shippingMethods.length, component.coupons.length]).toEqual([2, 1, 3]);
      discardPeriodicTasks();
    }));

    /**
     * @description Failing lookups are only logged.
     * @input  every lookup request fails
     * @output console.error called 4 times; lists empty
     */
    it('logs failing lookups', fakeAsync(() => {
      dh().getCollection.and.returnValue(throwError(() => new Error('x')));
      const err = spyOn(console, 'error');
      loadLookups();
      expect(err).toHaveBeenCalledTimes(4);
      expect(component.coupons).toEqual([]);
      discardPeriodicTasks();
    }));

    /**
     * @description Details are loaded into the modal; failures show an error; guards prevent double loading.
     * @input  handleViewDetails({ id: 4 }); without id; while processing; failing request
     * @output getOne('shop/orders/4'); modal open; error 'shop-orders.load_details_failed_message'; one request per allowed call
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
      expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'shop-orders.load_details_failed_message', 'danger');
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
     * @description A new order starts as pending / unpaid with the translated default country.
     * @input  handleCreateFormOpened(); then while processing
     * @output editingOrder defaults; shipping_country 'CZ'; form open; nothing while processing
     */
    it('opens an empty order form', () => {
      component.handleCreateFormOpened();
      expect(component.editingOrder).toEqual(jasmine.objectContaining({ status: 'pending', payment_status: 'unpaid', items: [], shipping_country: 'CZ' }));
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
     *   into the form - the customer record only for orders without one; failures show an error.
     * @input  handleEditFormOpened({ id: 4 }, click) with contact + different customer; order with customer only;
     *         order without both; failure; guards
     * @output email / names / phone / company from the contact; from the customer when no contact; '' without both;
     *   error 'shop-orders.load_order_failed_message'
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
      expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'shop-orders.load_order_failed_message', 'danger');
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
     *   0 %); a variant without its own price has the price of its product; an unknown key changes
     *   nothing (shop audit 2026-12-24, O-03, O-04).
     * @input  item quantity 2: 'v11' (own price), 'v12' (price of the product), 'p2' (0 % VAT), 'p3' (no price), 'x', ''
     * @output Pixel 128 GB 500 / 21 total 1000; 256 GB 450; Kabel without variant 9.9 / 0; 0; unchanged
     */
    it('fills an item from the chosen product or variant', fakeAsync(() => {
      loadLookups();
      component.editingOrder = { ...order(), items: [] };
      const item: any = { quantity: 2 };
      const choose = (key: string) => {
        component.onItemSelected(item, key);
        return [component.itemKey(item), item.product_id, item.product_name, item.variant_name, item.unit_price, item.vat_rate, item.total_price];
      };
      expect(choose('v11')).toEqual(['v11', 1, 'Pixel', '128 GB', 500, 21, 1000]);
      expect(choose('v12')).toEqual(['v12', 1, 'Pixel', '256 GB', 450, 12, 900]);
      expect(choose('p2')).toEqual(['p2', 2, 'Kabel', '', 9.9, 0, 19.8]);
      expect(choose('p3')).toEqual(['p3', 3, 'Obal', '', 0, 21, 0]);
      const before = { ...item };
      choose('x');
      choose('');
      expect(item).toEqual(before);
      discardPeriodicTasks();
    }));

    /**
     * @description The select of a stored line shows its product also when it is no longer offered.
     * @input  offered product; deleted product 77 with a variant name; line without a product
     * @output the offered choices; its own choice first ('Starý - L'); the offered choices
     */
    it('offers the stored product of a line', fakeAsync(() => {
      loadLookups();
      expect(component.choicesOf({ product_id: 2 } as any)).toBe(component.itemChoices);
      expect(component.choicesOf({} as any)).toBe(component.itemChoices);
      const own = component.choicesOf({ product_id: 77, product_variant_id: 78, product_name: 'Starý', variant_name: 'L', unit_price: 5, vat_rate: 21 } as any);
      expect([own.length, own[0].key, own[0].label]).toEqual([component.itemChoices.length + 1, 'v78', 'Starý - L']);
      expect(component.choicesOf({ product_id: 77, product_name: 'Starý' } as any)[0]).toEqual(jasmine.objectContaining({ key: 'p77', label: 'Starý', product_variant_id: null, variant_name: '' }));
      discardPeriodicTasks();
    }));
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
      component.products = [{ id: 2, name: 'Kabel', variants: [], prices: { price_eur_with_vat: '9.90', vat_rate: '21', currency_prices: { CZK: 250 } } }, { id: 3, name: 'Obal' }] as any;
      component.handleCreateFormOpened();
      expect(component.orderCurrency).toBe('EUR');
      const line: any = { quantity: 2 };
      component.editingOrder!.items = [line];
      component.onItemSelected(line, 'p2');
      expect(line.unit_price).toBe(9.9);
      component.editingOrder!.currency = 'CZK';
      component.onCurrencyChange();
      expect([line.unit_price, line.total_price]).toEqual([250, 500]);
      expect(component.itemChoices.map(c => c.unpriced)).toEqual([false, true]);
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
     * @description Server errors show their message or a generic one, missing pieces a translated text; a save in progress blocks a second one.
     * @input  post fails with { error: { message: 'Out of stock' } }, then with {}; isProcessing true
     * @output alerts 'Out of stock' / 'shop-orders.save_order_failed_message'; no second post while processing
     */
    it('reports save errors and blocks double saves', () => {
      const err = spyOn(console, 'error');
      answerSaves(throwError(() => ({ error: { message: 'Out of stock' } })));
      save(order());
      expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'Out of stock', 'danger');
      ctx.i18n.getValue.and.callFake((p: string) => (p === 'shop-orders.stock_error_message' ? '{item}: {available}' : p));
      answerSaves(throwError(() => ({ error: { error_code: 'SHOP_OUT_OF_STOCK', item: 'Pixel', available: 3, message: 'Not enough' } })));
      save(order());
      expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'Pixel: 3', 'danger');
      answerSaves(throwError(() => ({})));
      save(order());
      expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'shop-orders.save_order_failed_message', 'danger');
      expect(err).toHaveBeenCalled();
      (component as any).isProcessing = true;
      save(order());
      expect(saved().length).toBe(3);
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
    expect(text).toContain('Brno');                // city from the customer record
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
   * @description Deadlines of unpaid bank transfers (B-04): the toolbar opens the window with the
   *   stored days; invalid days and a reminder not before the cancellation are refused without a
   *   request; saving puts the days, closes the window and confirms; closing waits for the save.
   * @input  handleToolbarAction('openUnpaidSettings') with 3 / 7; 2.5 / 7; 7 / 7; 61 / 7; 0 / 0
   *   saved; close while saving.
   * @output get(shop/settings/unpaid-orders); modal open; errors unpaid_days_invalid /
   *   unpaid_reminder_after_cancel / unpaid_days_invalid, no put; put {0, 0}; modal closed;
   *   success alert 'shop-orders.unpaid_saved_message'; close ignored while saving.
   */
  it('edits the deadlines of unpaid orders', () => {
    dh().get.and.returnValue(of({ unpaid_reminder_days: 3, unpaid_cancel_days: 7 }));
    component.handleToolbarAction('openUnpaidSettings');
    expect(dh().get).toHaveBeenCalledWith('shop/settings/unpaid-orders');
    expect([component.showUnpaidModal, component.unpaidDeadlinesError()]).toEqual([true, '']);

    const errorOf = (reminder: number, cancel: number) => {
      component.unpaidDeadlines = { unpaid_reminder_days: reminder, unpaid_cancel_days: cancel };
      return component.unpaidDeadlinesError();
    };
    expect([errorOf(2.5, 7), errorOf(7, 7), errorOf(61, 7)])
      .toEqual(['shop-orders.unpaid_days_invalid', 'shop-orders.unpaid_reminder_after_cancel', 'shop-orders.unpaid_days_invalid']);
    component.saveUnpaidSettings();
    expect(dh().put).not.toHaveBeenCalled();

    errorOf(0, 0);
    dh().put.and.returnValue(of({ unpaid_reminder_days: 0, unpaid_cancel_days: 0 }));
    component.saveUnpaidSettings();
    expect(dh().put).toHaveBeenCalledWith('shop/settings/unpaid-orders', { unpaid_reminder_days: 0, unpaid_cancel_days: 0 });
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
});
