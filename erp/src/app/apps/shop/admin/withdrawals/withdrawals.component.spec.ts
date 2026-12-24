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
   * @description What the consumer sent is a proof: only the state and the note can be changed and
   *   nothing can be created or deleted.
   * @input  component created
   * @output form fields status, note; row buttons details, edit (shop-orders-update); toolbar filters, export
   */
  it('lets only the state and the note be edited', () => {
    expect(component.formFields.map(f => f.column_name)).toEqual(['status', 'note']);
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
  });

  /**
   * @description Settling sends only the state and the note, never the data of the consumer.
   * @input  handleFormSubmitted() of a whole row; without an id
   * @output put('shop/withdrawals/2', { status, note }); message; form closed; nothing without an id
   */
  it('settles a withdrawal', () => {
    component.showCreateForm = true;
    component.handleFormSubmitted({ id: 2, status: 'resolved', note: '', name: 'Eva', scope: 'x' });
    expect((ctx.dataHandler as any).put).toHaveBeenCalledOnceWith('shop/withdrawals/2', { status: 'resolved', note: null });
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'shop-withdrawals.crud_updated_message', 'success');
    expect(component.showCreateForm).toBeFalse();
    component.handleFormSubmitted({ status: 'resolved' });
    expect((ctx.dataHandler as any).put).toHaveBeenCalledTimes(1);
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
