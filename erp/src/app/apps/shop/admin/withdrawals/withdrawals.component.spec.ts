/**
 * @file withdrawals.component.spec.ts
 * @path src/app/apps/shop/admin/withdrawals/withdrawals.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of WithdrawalsComponent and withdrawals.config.ts: what can be edited, the
 *   translated rows, loading and settling.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { ComponentFixture, TestBed, fakeAsync, discardPeriodicTasks } from '@angular/core/testing';

import { WithdrawalsComponent } from './withdrawals.component';
import { of, throwError } from 'rxjs';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('WithdrawalsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<WithdrawalsComponent>;
  let component: WithdrawalsComponent;

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [WithdrawalsComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(WithdrawalsComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => fixture.destroy());

  /**
   * @description What the consumer sent is a proof: only the state, the order it belongs to and the note can be changed and
   *   nothing can be created or deleted.
   * @input  component created
   * @output form fields status, linked_order, note; row buttons details, edit (shop-orders-update); toolbar filters, export
   */
  it('lets only the state, the order and the note be edited', () => {
    expect(component.formFields.map(f => f.column_name)).toEqual(['status', 'linked_order', 'note']);
    expect(component.buttons.map(b => [b.action, b.permission])).toEqual([['details', undefined], ['edit', 'shop-orders-update']]);
    expect(component.toolbarButtons.map(b => b.action)).toEqual(['toggleFilters', 'exportActiveTable']);
    expect(component.columns.map(c => c.key)).toEqual(['id', 'created_at', 'order_number', 'name', 'matched', 'refund_by', 'status_label']);
    expect(component.detailsColumns.map(c => c.key)).toContain('scope');
  });

  /**
   * @description Rows show the translated state; an empty scope means the whole order.
   * @input  mapListRow() of a row without a scope; of a row with one
   * @output status_new + scope_whole; the scope of the consumer stays
   */
  it('translates the rows', () => {
    const map = (row: any) => (component as any).mapListRow(row);
    expect(map({ id: 1, status: 'new', scope: null })).toEqual({ id: 1, status: 'new', status_label: 'shop-withdrawals.status_new', scope: 'shop-withdrawals.scope_whole' });
    expect(map({ id: 2, status: 'resolved', scope: '1x mug' }).scope).toBe('1x mug');
    expect(component.exportRowMap({ id: 1, status: 'new', scope: null } as any).scope).toBe('shop-withdrawals.scope_whole');
    expect(component.detailsColumns.map(c => c.key)).toContain('status'); // the export tells the state as well
    expect([component.recordName({ order_number: 'O-1' } as any), component.recordName(null)]).toEqual(['shop-withdrawals.record_heading', '']);
  });

  /**
   * @description Settling sends only the state and the note, never the data of the consumer.
   * @input  handleFormSubmitted() of a whole row; without an id
   * @output put('shop/withdrawals/2', { status, note }); message; form closed; nothing without an id
   */
  it('settles a withdrawal', () => {
    component.showCreateForm = true;
    component.handleFormSubmitted({ id: 2, status: 'resolved', note: '', name: 'Eva', scope: 'x' });
    expect((ctx.dataHandler as any).putQuietly).toHaveBeenCalledOnceWith('shop/withdrawals/2', { status: 'resolved', note: null });
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'shop-withdrawals.crud_updated_message', 'success');
    expect(component.showCreateForm).toBeFalse();
    component.handleFormSubmitted({ status: 'resolved' });
    expect((ctx.dataHandler as any).putQuietly).toHaveBeenCalledTimes(1);
  });

  /**
   * @description The order is sent only when it was changed; the detail offers the orders the withdrawal may be about.
   * @input  opened without an order: the same, ' 202612 ' ; opened with one: cleared; detail with two suggestions
   * @output no linked_order; the number; null; "202612 (Eva); 202613"
   */
  it('assigns the withdrawal to an order', () => {
    const sent = (opened: string | null, linked: string | null) => {
      component.selectedItemForEdit = { id: 2, linked_order: opened };
      component.handleFormSubmitted({ id: 2, status: 'new', linked_order: linked });
      return (ctx.dataHandler as any).putQuietly.calls.mostRecent().args[1];
    };
    expect(sent(null, '')).toEqual({ status: 'new', note: null });
    expect(sent(null, ' 202612 ').linked_order).toBe('202612');
    expect(sent('202612', '')).toEqual({ status: 'new', note: null, linked_order: null });
    (ctx.dataHandler as any).getOne.and.returnValue(of({ id: 2, suggested_orders: [{ order_number: '202612', name: 'Eva' }, { order_number: '202613', name: '' }] }));
    let detail: any;
    component.getItemDetails(2).subscribe(row => { detail = row; });
    expect(detail.suggested).toBe('202612 (Eva); 202613');
  });

  /**
   * @description A paid order nothing of which was returned is settled only after a question; another refusal is reported, the form stays open.
   * @input  409 SHOP_WITHDRAWAL_MONEY: refused, then agreed; 500
   * @output one request; a second one with money_confirmed and the form closed; reportError and the form open
   */
  it('asks when no money was returned', async () => {
    const put = (ctx.dataHandler as any).putQuietly;
    const refuse = () => put.and.returnValues(throwError(() => ({ error: { error_code: 'SHOP_WITHDRAWAL_MONEY' } })), of({}));
    component.showCreateForm = true;
    refuse();
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    component.handleFormSubmitted({ id: 2, status: 'resolved' });
    await fixture.whenStable();
    expect([put.calls.count(), component.showCreateForm]).toEqual([1, true]);
    refuse();
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    component.handleFormSubmitted({ id: 2, status: 'resolved' });
    await fixture.whenStable();
    expect([put.calls.mostRecent().args[1], component.showCreateForm]).toEqual([{ status: 'resolved', note: null, money_confirmed: true }, false]);
    component.showCreateForm = true;
    put.and.returnValue(throwError(() => ({ status: 500 })));
    component.handleFormSubmitted({ id: 2, status: 'new' });
    expect([(ctx.dataHandler as any).reportError.calls.count(), component.showCreateForm]).toEqual([1, true]);
  });

  /**
   * @description The list is loaded newest first and the page renders.
   * @input  detectChanges()
   * @output getPaginatedData('shop/withdrawals', …) sorted by created_at desc; translated header
   */
  it('loads and renders the list', fakeAsync(() => {
    fixture.detectChanges();
    const call = ctx.genericTable.getPaginatedData.calls.mostRecent().args;
    expect(call[0]).toBe('shop/withdrawals');
    expect(call[3]).toEqual(jasmine.objectContaining({ sort_by: 'created_at', sort_direction: 'desc' }));
    expect(fixture.nativeElement.textContent).toContain('shop-withdrawals.table_header');
    discardPeriodicTasks();
  }));
});
