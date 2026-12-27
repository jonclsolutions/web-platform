/**
 * @file payment-methods.component.spec.ts
 * @path src/app/apps/shop/admin/payment-methods/payment-methods.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of PaymentMethodsComponent and payment-methods.config.ts – the fixed
 *   payment methods (edited only, never created or deleted here): translated configuration,
 *   variable symbol / provider options, chartable columns, toolbar, sorting, saving and details
 *   with error messages.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (all admin doubles)
 */

import { ComponentFixture, TestBed, fakeAsync, discardPeriodicTasks } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { PaymentMethodsComponent } from './payment-methods.component';
import { paymentFieldsOf, PROVIDER_VALUES, VARIABLE_SYMBOL_TYPE_VALUES } from './payment-methods.config';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('PaymentMethodsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<PaymentMethodsComponent>;
  let component: PaymentMethodsComponent;

  const toolbar = () => Object.fromEntries(component.toolbarButtons.map(b => [b.action, b]));
  const field = (name: string) => component.formFields.find(f => f.column_name === name) as any;

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [PaymentMethodsComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(PaymentMethodsComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => fixture.destroy());

  /**
   * @description The configuration is built from the 'shop-payment-methods' translations; only details and edit exist.
   * @input  component created
   * @output caption; row buttons details / edit (shop-payment-methods-update); 14 form fields (rounding of cash, the allowed currencies, IBAN and SWIFT, the keys of the gateway - only written); 7 columns; 3 filters; 19 detail columns (only whether the keys are set)
   */
  it('builds the configuration from translations', () => {
    expect(component.tableCaption).toBe('shop-payment-methods.table_header');
    expect(component.buttons.map(b => [b.action, b.permission])).toEqual([['details', undefined], ['edit', 'shop-payment-methods-update']]);
    expect(component.formFields.map(f => f.column_name)).toEqual(['name', 'price', 'currencies', 'bank_account_number', 'bank_account_code', 'bank_iban', 'bank_swift_bic',
      'stripe_secret_key', 'stripe_webhook_secret', 'variable_symbol_type', 'sort_order', 'is_active', 'rounds_cash', 'description']);
    expect(component.columns.map(c => c.key)).toEqual(['id', 'name', 'code', 'provider_label', 'price', 'sort_order', 'is_active', 'created_by_label', 'updated_by_label']);
    expect(component.filterColumns.map(c => c.key)).toEqual(['name', 'provider', 'code', 'price', 'is_active', 'id', 'created_by_type', 'created_by_label', 'updated_by_type', 'updated_by_label']);
    expect(component.detailsColumns.length).toBe(19);
    expect(component.detailsColumns.map(c => c.key)).toContain('config_set');
    expect(component.t('btn_edit')).toBe('shop-payment-methods.btn_edit');
  });

  /**
   * @description Variable symbol types, providers and yes / no are translated; name, price, symbol type and state are required.
   * @input  variable_symbol_type, is_active options; provider filter; required fields
   * @output VARIABLE_SYMBOL_TYPE_VALUES; ['shared.yes', 'shared.no']; PROVIDER_VALUES; required name, price, variable_symbol_type, is_active
   */
  it('offers translated options', () => {
    expect(field('variable_symbol_type').options.map((o: any) => o.value)).toEqual(VARIABLE_SYMBOL_TYPE_VALUES);
    expect(field('variable_symbol_type').options.every((o: any) => !o.label.includes('undefined'))).toBeTrue();
    expect(field('is_active').options.map((o: any) => o.label)).toEqual(['shared.yes', 'shared.no']);
    expect((component.filterColumns.find(c => c.key === 'provider') as any).options.map((o: any) => o.value)).toEqual(PROVIDER_VALUES);
    expect(component.formFields.filter(f => f.required).map(f => f.column_name)).toEqual(['name', 'price', 'variable_symbol_type', 'is_active']);
  });

  /**
   * @description Provider, variable symbol type and state can be charted (count).
   * @input  graphColumns
   * @output provider, variable_symbol_type, is_active with their value lists
   */
  it('offers chartable columns', () => {
    expect(component.graphColumns.map(g => [g.key, g.aggregation, g.possibleValues])).toEqual([
      ['provider', 'count', PROVIDER_VALUES], ['variable_symbol_type', 'count', VARIABLE_SYMBOL_TYPE_VALUES], ['is_active', 'count', ['1', '0']]
    ]);
  });

  /**
   * @description A language change rebuilds the configuration.
   * @input  getValue returns 'EN:<path>'; translations$.next({})
   * @output tableCaption 'EN:shop-payment-methods.table_header'
   */
  it('rebuilds the configuration when translations change', () => {
    ctx.i18n.getValue.and.callFake((p: string) => `EN:${p}`);
    ctx.i18n.translations$.next({});
    expect(component.tableCaption).toBe('EN:shop-payment-methods.table_header');
  });

  /**
   * @description The toolbar has filters, reports (shop-view-reports) and export only.
   * @input  toolbarButtons with granted []; then all with filters open
   * @output actions ['toggleFilters', 'openGraphBuilder', 'exportActiveTable']; reports hidden without permission; 'shop-payment-methods.toolbar_hide_filters' active
   */
  it('builds the toolbar', () => {
    ctx.permissions.granted = new Set();
    expect(component.toolbarButtons.map(b => b.action)).toEqual(['toggleFilters', 'openGraphBuilder', 'exportActiveTable']);
    expect(toolbar()['openGraphBuilder'].showIf).toBeFalse();
    ctx.permissions.granted = 'all';
    expect(toolbar()['toggleFilters'].label).toBe('shop-payment-methods.toolbar_filters');
    component.isFilterVisible = true;
    expect(toolbar()['toggleFilters'].label).toBe('shop-payment-methods.toolbar_hide_filters');
    expect(toolbar()['toggleFilters'].isActive).toBeTrue();
  });

  /**
   * @description Toolbar actions call their handlers; create is not available.
   * @input  handleToolbarAction(toggleFilters | openGraphBuilder | exportActiveTable | handleCreateFormOpened)
   * @output the three handlers called once; create form not opened
   */
  it('dispatches the toolbar actions', () => {
    const names = ['toggleFilters', 'openGraphBuilder', 'exportActiveTable'];
    const spies = names.map(n => spyOn(component as any, n));
    names.forEach(a => component.handleToolbarAction(a));
    spies.forEach(s => expect(s).toHaveBeenCalledTimes(1));
    component.handleToolbarAction('handleCreateFormOpened');
    expect(component.showCreateForm).toBeFalse();
  });

  /**
   * @description Methods are sorted by sort_order (also after clearing filters) and loaded from shop/payment_methods.
   * @input  new component; ngOnInit(); clearFilters() on page 2
   * @output filters { sort_by: 'sort_order', sort_direction: 'asc' }; getPaginatedData('shop/payment_methods', …); page 1
   */
  it('sorts by sort_order and loads the methods', fakeAsync(() => {
    expect(component.filters).toEqual({ sort_by: 'sort_order', sort_direction: 'asc' });
    component.ngOnInit();
    expect(ctx.genericTable.getPaginatedData.calls.first().args[0]).toBe('shop/payment_methods');
    component.filters = { name: 'x' };
    component.currentPage = 2;
    component.clearFilters();
    expect(component.filters).toEqual({ sort_by: 'sort_order', sort_direction: 'asc' });
    expect(component.currentPage).toBe(1);
    discardPeriodicTasks();
  }));

  /**
   * @description Only existing methods are saved; success reloads and closes the form, a refused form stays open (the data handler tells why).
   * @input  handleFormSubmitted({ name: 'x' }) without id; ({ id: 2 }); then put fails
   * @output nothing without id; put('shop/payment_methods/2', …) + 'shop-payment-methods.crud_updated_message'; open form, no other dialog
   */
  it('saves an edited method', () => {
    component.handleFormSubmitted({ name: 'x' });
    expect((ctx.dataHandler as any).put).not.toHaveBeenCalled();
    expect((ctx.dataHandler as any).post).not.toHaveBeenCalled();
    component.showCreateForm = true;
    component.handleFormSubmitted({ id: 2, price: 0 });
    expect((ctx.dataHandler as any).put).toHaveBeenCalledWith('shop/payment_methods/2', { id: 2, price: 0 });
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'shop-payment-methods.crud_updated_message', 'success');
    expect(component.showCreateForm).toBeFalse();
    (ctx.dataHandler as any).put.and.returnValue(throwError(() => ({ error: { message: 'Invalid IBAN' } })));
    component.showCreateForm = true;
    component.handleFormSubmitted({ id: 2 });
    expect(component.showCreateForm).toBeTrue();
    expect(ctx.alert.open).toHaveBeenCalledTimes(1);
  });

  /**
   * @description Details are loaded by id; a failure is told by the data handler alone; rows without id are ignored.
   * @input  handleViewDetails({ id: 2 }); ({}); then getOne fails
   * @output getOne('shop/payment_methods/2'); details shown; no other dialog
   */
  it('shows the details', () => {
    (ctx.dataHandler as any).getOne.and.returnValue(of({ id: 2, name: 'Bank transfer' }));
    component.handleViewDetails({ id: 2 });
    expect((ctx.dataHandler as any).getOne).toHaveBeenCalledWith('shop/payment_methods/2');
    expect(component.showDetails).toBeTrue();
    component.handleViewDetails({});
    expect((ctx.dataHandler as any).getOne).toHaveBeenCalledTimes(1);
    (ctx.dataHandler as any).getOne.and.returnValue(throwError(() => ({ error: { message: 'Not found' } })));
    component.handleViewDetails({ id: 3 });
    expect(ctx.alert.open).not.toHaveBeenCalled();
  });

  /**
   * @description The form has only the fields of its method: the account of a transfer, the keys of the card with the address for the
   *   messages and a note at a stored key.
   * @input  handleEditFormOpened of a transfer, of the card with a stored secret key, of cash
   * @output bank fields without keys; keys without bank fields, the address in the hint, the placeholder of the stored one; neither, but the fee (only cash may have one); the rows of the detail alike
   */
  it('shows the fields of the edited method', () => {
    ctx.i18n.getValue.and.callFake((path: string) => path.endsWith('webhook_secret_hint') ? 'Add {url}' : path);
    ctx.i18n.translations$.next({});
    const names = () => component.formFields.map(f => f.column_name);
    component.handleEditFormOpened({ id: 1, code: 'bank_transfer_cz', gateway: null });
    expect(names()).toContain('bank_iban');
    expect(names()).not.toContain('stripe_secret_key');
    const gateway = { mode: 'test', secret_key_set: true, webhook_secret_set: false, webhook_url: 'https://x/api/hook', webhook_ok_at: null, webhook_failed_at: null };
    component.handleEditFormOpened({ id: 3, code: 'stripe_card', gateway });
    expect(names()).not.toContain('bank_iban');
    expect(names().filter(name => name.startsWith('price'))).toEqual([]);
    expect(component.recordColumns.map(c => c.key)).toContain('gateway_mode');
    expect(component.recordColumns.map(c => c.key)).not.toContain('bank_iban');
    expect(component.recordColumns.map(c => c.key).filter(key => key.startsWith('provider'))).toEqual(['provider_label']); // by its name, also in the export
    expect(component.exportRow({ id: 3, code: 'cash', provider: 'manual' }).provider).toBe('shop-payment-methods.provider_manual');
    expect([field('stripe_secret_key').type, field('stripe_secret_key').placeholder]).toEqual(['password', 'shop-payment-methods.key_stored_placeholder']);
    expect([field('stripe_webhook_secret').hint, field('stripe_webhook_secret').placeholder]).toEqual(['Add https://x/api/hook', '']);
    expect(paymentFieldsOf([{ column_name: 'amount__CZK__price', label: '', type: 'number' }], { code: 'stripe_card' }, ctx.i18n as any)).toEqual([]);
    component.handleEditFormOpened({ id: 8, code: 'cash', gateway: null });
    expect(names().filter(name => name.startsWith('bank_') || name.startsWith('stripe_') || name.startsWith('variable'))).toEqual([]);
    expect(names()).toContain('price');
    expect(component.recordColumns.map(c => c.key)).not.toContain('gateway_mode');
  });

  /**
   * @description The detail says the mode of the gateway and whether its messages arrive.
   * @input  mapListRow of the card: nothing came; the last one right; a newer one with a wrong signature; a transfer
   * @output texts none / ok / wrong; no gateway fields
   */
  it('describes the state of the gateway', () => {
    const row = (more: object) => (component as any).mapListRow({ id: 3, gateway: { mode: 'live', webhook_url: 'u', webhook_ok_at: null, webhook_failed_at: null, ...more } });
    expect([row({}).gateway_mode, row({}).gateway_url, row({}).gateway_messages]).toEqual(['shop-payment-methods.gateway_mode_live', 'u', 'shop-payment-methods.gateway_messages_none']);
    expect(row({ webhook_ok_at: '2026-12-24T10:00:00Z' }).gateway_messages).toBe('shop-payment-methods.gateway_messages_ok');
    expect(row({ webhook_ok_at: '2026-12-24T10:00:00Z', webhook_failed_at: '2026-12-24T11:00:00Z' }).gateway_messages).toBe('shop-payment-methods.gateway_messages_wrong');
    expect((component as any).mapListRow({ id: 1, gateway: null }).gateway_mode).toBeUndefined();
  });

  /**
   * @description The page renders.
   * @input  detectChanges()
   * @output text contains 'shop-payment-methods.table_header'
   */
  it('renders the page', fakeAsync(() => {
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('shop-payment-methods.table_header');
    discardPeriodicTasks();
  }));
});
