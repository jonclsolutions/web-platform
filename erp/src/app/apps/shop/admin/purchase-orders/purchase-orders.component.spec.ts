/**
 * @file purchase-orders.component.spec.ts
 * @path src/app/apps/shop/admin/purchase-orders/purchase-orders.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of PurchaseOrdersComponent and purchase-orders.models.ts: the list, the windows, the printed order.
 * @dependencies admin-test-helpers
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync } from '@angular/core/testing';
import { of } from 'rxjs';
import { PurchaseOrdersComponent } from './purchase-orders.component';
import { dayAhead, printedOrder } from './purchase-orders.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('PurchaseOrdersComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<PurchaseOrdersComponent>;
  let component: PurchaseOrdersComponent;
  const order = (status: string): any => ({ id: 4, number: 'PO-1', supplier_name: 'Alfa', supplier_id: 1, status, pieces: 10, received_pieces: 4, total_cost: 25, expected_on: '2099-01-15', note: null, ordered_at: null, closed_at: null, created_at: '', items: [] });

  const setup = async (granted: string[] | 'all' = 'all') => {
    ctx = createAdminTestContext({ granted });
    await TestBed.configureTestingModule({ imports: [PurchaseOrdersComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(PurchaseOrdersComponent);
    component = fixture.componentInstance;
  };

  afterEach(() => fixture?.destroy());

  /**
   * @description A draft opens its form, a sent order its window; the list is loaded again after a change.
   * @input  render; openOrder() of a draft and of a sent one; closeWindows(false / true)
   * @output rows with "4 / 10"; the right windows; one refresh
   */
  it('lists and opens the orders', async () => {
    await setup();
    fakeAsync(() => {
      fixture.detectChanges();
      expect(ctx.genericTable.getPaginatedData.calls.mostRecent().args[0]).toBe('shop/purchase-orders');
      expect((component as any).mapListRow(order('partial'))).toEqual(jasmine.objectContaining({ status_label: 'shop-purchase-orders.status_partial', progress: '4 / 10' }));
      const refresh = spyOn(component, 'refreshData');
      for (const [status, tag] of [['draft', 'app-purchase-form-modal'], ['ordered', 'app-purchase-order-modal']]) {
        (ctx.dataHandler as any).get.and.returnValue(of(order(status)));
        component.openOrder(order(status));
        fixture.detectChanges();
        expect(fixture.nativeElement.querySelector(tag)).not.toBeNull();
        component.closeWindows(status === 'ordered');
        fixture.detectChanges();
        expect(fixture.nativeElement.querySelector(tag)).toBeNull();
      }
      expect(refresh).toHaveBeenCalledTimes(1);
      discardPeriodicTasks();
    })();
  });

  /**
   * @description Without the permission nothing can be ordered.
   * @input  granted only shop-purchases-view; action handleCreateFormOpened
   * @output the action hidden, no window
   */
  it('orders only with the permission', async () => {
    await setup(['shop-purchases-view']);
    expect(component.toolbarButtons.find(b => b.action === 'handleCreateFormOpened')?.showIf).toBeFalse();
    component.handleToolbarAction('handleCreateFormOpened');
    expect(component.creating).toBeFalse();
  });

  /**
   * @description The printed order says who orders and what, with the codes of the supplier; the day ahead crosses the end of a month.
   * @input  an order with a buyer and an item; 5 days after 29 December
   * @output lines and a row; '2027-01-03'
   */
  it('builds the printed order', async () => {
    await setup();
    const printed = printedOrder({ ...order('ordered'), buyer: { company_name: 'Our Ltd', address: null, ico: '123', dic: null, contact_email: null, contact_phone: null },
      items: [{ id: 1, product_id: 1, variant_id: 2, product_name: 'Shirt', variant_name: 'M', sku: 'S-M', supplier_code: 'SH', quantity: 10, received: 0, missing: 10, unit_cost: null }] }, ctx.i18n as any);
    expect(printed.intro![0]).toBe('shop-purchase-orders.print_buyer: Our Ltd, shop-purchase-orders.print_ico 123');
    expect(printed.rows).toEqual([['SH', 'Shirt – M', 'S-M', 10, '']]);
    expect(dayAhead(5, new Date(2026, 11, 29))).toBe('2027-01-03');
  });
});
