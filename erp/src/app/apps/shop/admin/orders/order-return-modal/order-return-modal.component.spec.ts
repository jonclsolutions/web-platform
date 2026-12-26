/**
 * @file order-return-modal.component.spec.ts
 * @path src/app/apps/shop/admin/orders/order-return-modal/order-return-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of OrderReturnModalComponent: the lines that can come back, the checks and saving.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of } from 'rxjs';

import { OrderReturnModalComponent } from './order-return-modal.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('OrderReturnModalComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<OrderReturnModalComponent>;
  let component: OrderReturnModalComponent;
  let closed: boolean[];

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [OrderReturnModalComponent], providers: ctx.providers }).compileComponents();
    (ctx.dataHandler as any).get.and.returnValue(of({ id: 5, order_number: '2026120001', status: 'delivered', items: [
      { id: 1, product_name: 'Mug', variant_name: 'Blue', quantity: 3, restocked_quantity: 1, discarded_quantity: 0 },
      { id: 2, product_name: 'Lamp', quantity: 1, restocked_quantity: 0, discarded_quantity: 1 },
    ] }));
    (ctx.dataHandler as any).post.and.returnValue(of({}));
    fixture = TestBed.createComponent(OrderReturnModalComponent);
    component = fixture.componentInstance;
    fixture.componentRef.setInput('orderId', 5);
    closed = [];
    component.closed.subscribe(value => closed.push(value));
    fixture.detectChanges();
  });

  /**
   * @description Only the pieces the customer still has are offered; at most those can be received.
   * @input  Mug 3 pcs with 1 already back, Lamp completely written off; entered 1 + 1, 2 + 1, 1.5
   * @output one line "Mug – Blue" with 2 pcs; valid, invalid, invalid; nothing entered = not valid
   */
  it('offers and checks the pieces the customer has', () => {
    expect((ctx.dataHandler as any).get).toHaveBeenCalledOnceWith('shop/orders/5');
    expect(component.lines.map(l => [l.name, l.held])).toEqual([['Mug – Blue', 2]]);
    expect(component.valid).toBeFalse();
    const valid = (restock: number, discard: number) => { Object.assign(component.lines[0], { restock, discard }); return component.valid; };
    expect([valid(1, 1), valid(2, 1), valid(1.5, 0)]).toEqual([true, false, false]);
  });

  /**
   * @description The state "returned" is offered for a complete return and follows the choice of the admin.
   * @input  1 of 2 pcs; all of them; then switched off
   * @output false; true; false
   */
  it('sets the state only for a complete return', () => {
    component.lines[0].restock = 1;
    expect(component.returned).toBeFalse();
    component.fillAll();
    expect(component.returned).toBeTrue();
    component.setReturned = false;
    expect(component.returned).toBeFalse();
  });

  /**
   * @description Saving sends the pieces by line with the note and closes the window.
   * @input  save() without pieces; 1 good and 1 damaged with a note
   * @output no request; one POST with set_returned; closed(true)
   */
  it('saves the return', () => {
    component.save();
    expect((ctx.dataHandler as any).post).not.toHaveBeenCalled();
    Object.assign(component.lines[0], { restock: 1, discard: 1 });
    component.note = ' Scratched ';
    component.save();
    expect((ctx.dataHandler as any).post).toHaveBeenCalledOnceWith('shop/orders/5/return', { items: [{ id: 1, restock: 1, discard: 1 }], note: 'Scratched', set_returned: true });
    expect(closed).toEqual([true]);
  });
});
