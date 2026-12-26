/**
 * @file order-parcel-modal.component.spec.ts
 * @path src/app/apps/shop/admin/orders/order-parcel-modal/order-parcel-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the window of a parcel.
 * @dependencies admin-test-helpers
 */

import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';
import { OrderParcelModalComponent } from './order-parcel-modal.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('OrderParcelModalComponent', () => {
  let ctx: AdminTestContext;
  const dh = () => ctx.dataHandler as any;
  const open = (order: object = {}) => {
    const fixture = TestBed.createComponent(OrderParcelModalComponent);
    fixture.componentRef.setInput('order', { id: 5, order_number: '2026120001', status: 'processing', partly_sent: true, ...order });
    fixture.componentRef.setInput('parcel', { id: 9, tracking_number: 'A', tracking_url: null, sent_at: '', items: [] });
    fixture.detectChanges();
    const closed: any[] = [];
    fixture.componentInstance.closed.subscribe(value => closed.push(value));
    return { c: fixture.componentInstance, closed };
  };

  beforeEach(async () => {
    ctx = createAdminTestContext();
    dh().putWithMeta = jasmine.createSpy('putWithMeta').and.returnValue(of({ data: { id: 5 } }));
    dh().deleteWithMeta = jasmine.createSpy('deleteWithMeta').and.returnValue(of({ data: { id: 5, status: 'processing' } }));
    await TestBed.configureTestingModule({ imports: [OrderParcelModalComponent], providers: ctx.providers }).compileComponents();
  });

  /**
   * @description The number is saved without spaces, an empty one removes it; a failure keeps the window.
   * @input  ' B 1 '; ''; the API fails
   * @output PUT with 'B 1' and null, the order goes to the page; still open, not saving
   */
  it('changes the number', () => {
    const { c, closed } = open();
    expect(c.trackingNumber).toBe('A');
    c.trackingNumber = ' B 1 ';
    c.save();
    c.trackingNumber = '';
    c.save();
    expect(dh().putWithMeta.calls.allArgs()).toEqual([['shop/orders/5/shipments/9', { tracking_number: 'B 1' }], ['shop/orders/5/shipments/9', { tracking_number: null }]]);
    expect(closed).toEqual([{ id: 5 }, { id: 5 }]);
    dh().putWithMeta.and.returnValue(throwError(() => new Error('x')));
    c.save();
    expect([closed.length, c.saving]).toEqual([2, false]);
  });

  /**
   * @description A parcel is taken back only after a question and only while the order is not finished.
   * @input  no; yes; a delivered order
   * @output nothing; DELETE and the changed order; not offered
   */
  it('takes a parcel back', async () => {
    const { c, closed } = open();
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await c.takeBack();
    expect(dh().deleteWithMeta).not.toHaveBeenCalled();
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    await c.takeBack();
    expect(dh().deleteWithMeta).toHaveBeenCalledOnceWith('shop/orders/5/shipments/9');
    expect(closed).toEqual([{ id: 5, status: 'processing' }]);
    expect([open({ status: 'shipped', partly_sent: false }).c.canTakeBack, open({ status: 'delivered', partly_sent: false }).c.canTakeBack]).toEqual([true, false]);
  });
});
