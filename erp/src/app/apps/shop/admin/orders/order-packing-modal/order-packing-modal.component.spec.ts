/**
 * @file order-packing-modal.component.spec.ts
 * @path src/app/apps/shop/admin/orders/order-packing-modal/order-packing-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the window of the packing.
 * @dependencies OrderPackingModalComponent
 */

import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';
import { OrderPackingModalComponent } from './order-packing-modal.component';
import { packedOrder } from '../packing.models.spec';

describe('OrderPackingModalComponent', () => {
  let ctx: AdminTestContext;
  const open = (ids: number[]) => {
    const fixture = TestBed.createComponent(OrderPackingModalComponent);
    fixture.componentRef.setInput('ids', ids);
    fixture.detectChanges();
    return fixture;
  };

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [OrderPackingModalComponent], providers: ctx.providers }).compileComponents();
    (ctx.dataHandler as any).post.and.returnValue(of({ company: null, orders: [
      packedOrder(), packedOrder({ id: 2, state: 'unpaid' }), packedOrder({ id: 3, state: 'nothing', items: [] }),
    ] }));
  });

  /**
   * @description Only orders that can be packed are ticked; an unpaid one can be added, one without goods cannot.
   * @input  a ready, an unpaid and a sent order; the unpaid one ticked; the ready one left out; 101 orders; an error of the API
   * @output the ready one; both; the unpaid one; the limit told; the window closed
   */
  it('offers the orders that can be packed', () => {
    const fixture = open([1, 2, 3]);
    const c = fixture.componentInstance;
    expect((ctx.dataHandler as any).post).toHaveBeenCalledWith('shop/orders/packing', { ids: [1, 2, 3] });
    expect([...c.chosen]).toEqual([1]);
    const boxes: HTMLInputElement[] = Array.from(fixture.nativeElement.querySelectorAll('input[type=checkbox]'));
    expect(boxes.map(box => box.disabled)).toEqual([false, false, true]);
    c.toggle(c.data!.orders[1]);
    expect([...c.chosen]).toEqual([1, 2]);
    c.toggle(c.data!.orders[0]);
    expect([[...c.chosen], c.tooMany]).toEqual([[2], '']);
    expect(open(Array.from({ length: 101 }, (_, i) => i + 1)).componentInstance.tooMany).toBe('shop-orders.pack_too_many');

    (ctx.dataHandler as any).post.and.returnValue(throwError(() => new Error('x')));
    const failed = TestBed.createComponent(OrderPackingModalComponent);
    let closed = 0;
    failed.componentInstance.closed.subscribe(() => closed++);
    failed.detectChanges();
    expect(closed).toBe(1);
  });
});
