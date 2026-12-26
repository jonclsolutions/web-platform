/**
 * @file order-step-modal.component.spec.ts
 * @path src/app/apps/shop/admin/orders/order-step-modal/order-step-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of OrderStepModalComponent: what each step asks for and sends.
 * @dependencies src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';

import { OrderStepModalComponent } from './order-step-modal.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('OrderStepModalComponent', () => {
  let ctx: AdminTestContext;
  const open = (step: string, order: any = {}) => {
    const fixture = TestBed.createComponent(OrderStepModalComponent);
    fixture.componentRef.setInput('order', { id: 5, order_number: '1', status: 'processing', steps: ['pay'], contact: { email: 'eva@example.com' }, ...order });
    fixture.componentRef.setInput('step', step);
    fixture.detectChanges();
    return fixture.componentInstance;
  };
  const sent = () => (ctx.dataHandler as any).post.calls.mostRecent().args;

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [OrderStepModalComponent], providers: ctx.providers }).compileComponents();
    (ctx.dataHandler as any).post.and.returnValue(of({ id: 5, status: 'shipped' }));
  });

  /**
   * @description Sending asks for the parcel number and offers the e-mail; the changed order goes to the page.
   * @input  ship with the number " AB 1 "; ship of a store pickup
   * @output POST with the trimmed number and notify; closed(order); no number for the pickup, its own texts
   */
  it('sends a parcel', () => {
    const c = open('ship');
    const closed: any[] = [];
    c.closed.subscribe(value => closed.push(value));
    expect([c.asksForNumber, c.notify, c.key]).toEqual([true, true, 'ship']);
    c.trackingNumber = ' AB 1 ';
    c.save();
    expect(sent()).toEqual(['shop/orders/5/advance', { step: 'ship', notify: true, tracking_number: 'AB 1' }]);
    expect(closed).toEqual([{ id: 5, status: 'shipped' }]);
    const pickup = open('ship', { store_pickup: true });
    expect([pickup.asksForNumber, pickup.key]).toEqual([false, 'ready']);
  });

  /**
   * @description The handover takes the cash as paid only for the methods paid by it; there is no e-mail about it.
   * @input  deliver of a cash on delivery order; of a paid one
   * @output paid true, notify false; no question about the money
   */
  it('hands the goods over with the cash', () => {
    const c = open('deliver', { status: 'shipped', paid_at_handover: true });
    c.save();
    expect(sent()[1]).toEqual({ step: 'deliver', notify: false, paid: true });
    expect(open('deliver', { status: 'shipped', paid_at_handover: true, steps: [] }).asksForMoney).toBeFalse();
  });

  /**
   * @description A cancellation sends the reason; for goods on the way it says that they do not come back by themselves; without an
   *   address nobody can be told.
   * @input  cancel of a sent order without an e-mail, reason " Sold out "
   * @output needsReturn; notify false; POST with the reason
   */
  it('cancels with a reason', () => {
    const c = open('cancel', { status: 'shipped', contact: {} });
    expect([c.needsReturn, c.canNotify]).toEqual([true, false]);
    c.reason = ' Sold out ';
    c.save();
    expect(sent()[1]).toEqual({ step: 'cancel', notify: false, reason: 'Sold out' });
  });

  /**
   * @description The money returned by hand: the rest is filled in, a part can be sent, never more than the shop has.
   * @input  refund of an order paid 100 with 30 returned: as it is; 80; 0; 20.5
   * @output 70 filled in; not valid ×2; POST with the amount
   */
  it('returns a part of the money', () => {
    const c = open('refund', { paid_amount: 100, refunded_amount: 30, final_amount: 100, currency: 'EUR' });
    expect([c.amount, c.valid]).toEqual([70, true]);
    for (const amount of [80, 0]) {
      c.amount = amount;
      expect(c.valid).toBeFalse();
    }
    c.amount = 20.5;
    c.save();
    expect(sent()[1]).toEqual({ step: 'refund', notify: true, amount: 20.5 });
  });

  /**
   * @description Goods of a carrier can be sent in parts; the pieces are whole numbers that still wait.
   * @input  3 mugs (1 sent) and a book: a part without a piece; 3 mugs; 1 mug; a cancellation of the rest; a single piece; the pickup in the store
   * @output the waiting pieces 2 and 1; not saved ×2; POST with the lines; its own hint; nothing to divide ×2
   */
  it('sends a part of the goods', () => {
    const items = [{ id: 1, product_name: 'Mug', variant_name: 'Red', quantity: 3 }, { id: 2, product_name: 'Book', quantity: 1 }];
    const order = { items, partly_sent: true, shipments: [{ id: 9, items: [{ order_item_id: 1, quantity: 1 }] }] };
    const c = open('ship', order);
    expect(c.lines).toEqual([{ id: 1, name: 'Mug – Red', sku: null, ean: null, waiting: 2, quantity: 0, scanned: 0 }, { id: 2, name: 'Book', sku: null, ean: null, waiting: 1, quantity: 0, scanned: 0 }]);
    expect(c.canDivide).toBeTrue();
    c.onlyPart = true;
    c.save();
    c.lines[0].quantity = 3;
    c.save();
    expect((ctx.dataHandler as any).post).not.toHaveBeenCalled();
    c.lines[0].quantity = 1;
    c.save();
    expect(sent()[1]).toEqual({ step: 'ship', notify: true, tracking_number: null, items: [{ id: 1, quantity: 1 }, { id: 2, quantity: 0 }] });
    expect(open('cancel', order).hint).toBe('shop-orders.step_hint_cancel_part');
    expect(open('ship', { items: [items[1]] }).canDivide).toBeFalse();
    expect(open('ship', { ...order, store_pickup: true }).canDivide).toBeFalse();
  });

  /**
   * @description A scanner checks the goods: once started, only a complete parcel can be sent, or the read part of it.
   * @input  2 mugs and a book: a mug; foreign goods; a mug twice more; the read part; given up; all pieces; goods without codes
   * @output not valid with 2 missing; refused ×2; POST with 2 mugs; valid again; valid; nothing to scan
   */
  it('checks the goods by a scanner', () => {
    const items = [{ id: 1, product_name: 'Mug', quantity: 2, sku: 'M-1', ean: '96385074' }, { id: 2, product_name: 'Book', quantity: 1, sku: 'B-1' }];
    const c = open('ship', { items });
    expect([c.canScan, c.valid]).toEqual([true, true]);
    c.scan('96385074');
    expect([c.checking, c.missing, c.valid, c.answer!.ok]).toEqual([true, 2, false, true]);
    c.scan('X');
    expect(c.answer).toEqual({ ok: false, text: 'shop-orders.scan_foreign' });
    c.scan('m-1');
    c.scan('M-1');
    expect(c.answer).toEqual({ ok: false, text: 'shop-orders.scan_too_many' });
    c.save();
    expect((ctx.dataHandler as any).post).not.toHaveBeenCalled();
    c.togglePart(true);
    c.save();
    expect(sent()[1].items).toEqual([{ id: 1, quantity: 2 }, { id: 2, quantity: 0 }]);
    c.togglePart(false);
    expect(c.valid).toBeFalse();
    c.resetScan();
    expect([c.valid, c.checking]).toEqual([true, false]);
    ['M-1', 'M-1', 'B-1'].forEach(code => c.scan(code));
    expect([c.missing, c.valid]).toEqual([0, true]);
    expect(open('ship', { items: [{ id: 3, product_name: 'Pen', quantity: 1 }] }).canScan).toBeFalse();
  });

  /**
   * @description Goods leaving without the money are told; not when the buyer pays at the handover or has paid.
   * @input  ship of an unpaid transfer; of cash on delivery; of a paid order; confirm of an unpaid one
   * @output true; false ×3
   */
  it('warns about an unpaid order', () => {
    expect([open('ship').leavesUnpaid, open('ship', { paid_at_handover: true }).leavesUnpaid, open('ship', { steps: ['ship'] }).leavesUnpaid, open('confirm').leavesUnpaid]).toEqual([true, false, false, false]);
  });

  /**
   * @description Goods the buyer has withdrawn from leave only after a confirmation; an order that is not paid as a whole says how much is missing.
   * @input  ship of a withdrawn order with a due of 20 CZK, without and with the confirmation; settle of a returned difference
   * @output refused; POST with withdrawn_confirmed; the warning; the hint of the direction
   */
  it('asks before sending withdrawn goods', () => {
    const c = open('ship', { withdrawal_open: true, amount_due: 20, currency: 'CZK' });
    c.save();
    expect([c.valid, c.leavesPartUnpaid, (ctx.dataHandler as any).post.calls.count()]).toEqual([false, true, 0]);
    expect(c.money(-20)).toContain('20,00');
    c.withdrawnConfirmed = true;
    c.save();
    expect(sent()[1]).toEqual({ step: 'ship', notify: true, tracking_number: null, withdrawn_confirmed: true });
    expect(open('settle', { amount_due: -5 }).hint).toBe('shop-orders.step_hint_settle_returned');
  });

  /**
   * @description Goods from more warehouses leave one place after another; everything at once is possible too, a pickup in the store asks nothing.
   * @input 3 mugs in Main, 2 in Brno: the first place, the second one, all of them; a store pickup.
   * @output Waiting 3 with warehouse_id 1; 2 with 5; 5 without a warehouse; no choice.
   */
  it('sends the goods of one warehouse', () => {
    const order = { items: [{ id: 8, product_name: 'Mug', quantity: 5 }], sources: [{ id: 1, name: 'Main', items: [{ id: 8, pieces: 3 }] }, { id: 5, name: 'Brno', items: [{ id: 8, pieces: 2 }] }] };
    const c = open('ship', order);
    expect([c.places.length, c.warehouseId, c.lines[0].waiting]).toEqual([2, 1, 3]);
    c.choosePlace(5);
    expect(c.lines[0].waiting).toBe(2);
    c.save();
    expect(sent()[1].warehouse_id).toBe(5);
    c.choosePlace(null);
    expect(c.lines[0].waiting).toBe(5);
    c.save();
    expect('warehouse_id' in sent()[1]).toBeFalse();
    expect(open('ship', { ...order, store_pickup: true }).places).toEqual([]);
  });
});
