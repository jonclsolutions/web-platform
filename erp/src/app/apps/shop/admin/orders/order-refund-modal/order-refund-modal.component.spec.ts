/**
 * @file order-refund-modal.component.spec.ts
 * @path src/app/apps/shop/admin/orders/order-refund-modal/order-refund-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of OrderRefundModalComponent: the amount, what is sent and what is said after.
 * @dependencies src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { OrderRefundModalComponent } from './order-refund-modal.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('OrderRefundModalComponent', () => {
  let ctx: AdminTestContext;
  const open = (order: any = {}) => {
    const fixture = TestBed.createComponent(OrderRefundModalComponent);
    fixture.componentRef.setInput('order', { id: 5, order_number: '1', contact: { email: 'eva@example.com' }, ...order });
    fixture.componentRef.setInput('payment', { id: 8, amount: 100, refunded_amount: 20, refundable: 80, currency: 'CZK', is_test: false });
    fixture.detectChanges();
    return fixture.componentInstance;
  };
  const post = () => (ctx.dataHandler as any).post;

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [OrderRefundModalComponent], providers: ctx.providers }).compileComponents();
  });

  /**
   * @description Offers everything that is left; only an amount that can be returned is sent.
   * @input  0, null, 80.01, 10.005; 30.5 with a note
   * @output not valid, nothing sent; POST with the amount, the note and the e-mail; closed(order) and the message
   */
  it('returns a part of the money', () => {
    const answer = { id: 5, payments: [{ id: 8, refunds: [{ status: 'succeeded' }] }] };
    post().and.returnValue(of(answer));
    const c = open();
    expect([c.amount, c.valid, c.notify]).toEqual([80, true, true]);
    for (const wrong of [0, null, 80.01, 10.005]) { c.amount = wrong; expect(c.valid).toBeFalse(); c.save(); }
    expect(post()).not.toHaveBeenCalled();
    const closed: any[] = [];
    c.closed.subscribe(value => closed.push(value));
    c.amount = 30.5;
    c.note = ' Broken ';
    c.save();
    expect(post()).toHaveBeenCalledOnceWith('shop/orders/5/payments/8/refund', { amount: 30.5, note: 'Broken', notify: true });
    expect(closed).toEqual([answer as any]);
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'shop-orders.refund_done_message', 'success');
  });

  /**
   * @description A refund the gateway has not answered says so; a refusal leaves the window open; without an address nobody is told.
   * @input  answer with a pending refund; an error; an order without an e-mail
   * @output 'refund_pending_message'; not closed, not saving; notify false
   */
  it('explains what happened', () => {
    post().and.returnValue(of({ id: 5, payments: [{ id: 8, refunds: [{ status: 'pending' }] }] }));
    open().save();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'shop-orders.refund_pending_message', 'success');
    post().and.returnValue(throwError(() => ({ status: 422 })));
    const c = open({ contact: {} });
    const closed = jasmine.createSpy('closed');
    c.closed.subscribe(closed);
    c.save();
    expect([c.notify, c.saving]).toEqual([false, false]);
    expect(closed).not.toHaveBeenCalled();
  });

  /** @description The difference of a lower price is offered instead of everything. @input offered 30 of 80 @output 30 */
  it('offers the difference of the price', () => {
    const fixture = TestBed.createComponent(OrderRefundModalComponent);
    fixture.componentRef.setInput('order', { id: 5, order_number: '1' });
    fixture.componentRef.setInput('payment', { id: 8, amount: 100, refundable: 80, currency: 'CZK' });
    fixture.componentRef.setInput('offered', 30);
    fixture.detectChanges();
    expect(fixture.componentInstance.amount).toBe(30);
  });
});
