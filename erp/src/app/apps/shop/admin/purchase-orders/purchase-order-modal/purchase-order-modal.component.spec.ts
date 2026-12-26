/**
 * @file purchase-order-modal.component.spec.ts
 * @path src/app/apps/shop/admin/purchase-orders/purchase-order-modal/purchase-order-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the window of a sent order: receipt, closing, expected day, permissions.
 * @dependencies admin-test-helpers
 */

import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { PurchaseOrderModalComponent } from './purchase-order-modal.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('PurchaseOrderModalComponent', () => {
  let ctx: AdminTestContext;
  const dh = () => ctx.dataHandler as any;
  const item = (id: number, quantity: number, received: number) => ({ id, product_id: id, variant_id: null, product_name: `G${id}`, variant_name: null, sku: null, supplier_code: null, quantity, received, missing: quantity - received, unit_cost: 2 });
  const order = (status = 'ordered', items = [item(1, 10, 0), item(2, 3, 3)]) => ({ id: 4, number: 'PO-1', supplier_id: 1, supplier_name: 'Alfa', status, note: null, pieces: 13, received_pieces: 3, total_cost: 26, expected_on: '2099-01-15', ordered_at: null, closed_at: null, created_at: '', items });
  const open = (value: any, canUpdate = true, canReceive = true) => {
    const fixture = TestBed.createComponent(PurchaseOrderModalComponent);
    fixture.componentRef.setInput('order', value);
    fixture.componentRef.setInput('canUpdate', canUpdate);
    fixture.componentRef.setInput('canReceive', canReceive);
    fixture.detectChanges();
    const closed: boolean[] = [];
    fixture.componentInstance.closed.subscribe(changed => closed.push(changed));
    return { c: fixture.componentInstance, fixture, closed };
  };

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [PurchaseOrderModalComponent], providers: ctx.providers }).compileComponents();
  });

  /**
   * @description The receipt offers the missing pieces, sends only what came and shows the new state.
   * @input  startReceipt(); nothing entered; 4 pieces for 2.50 with a document; close of the window
   * @output one line of 10; not valid; POST; the state partial; closed(true)
   */
  it('receives goods', () => {
    const { c, fixture, closed } = open(order());
    c.startReceipt();
    fixture.detectChanges();
    expect(c.received!.map(line => [line.item.id, line.pieces])).toEqual([[1, 10]]);
    c.received![0].pieces = null;
    expect(c.receiptValid).toBeFalse();
    Object.assign(c.received![0], { pieces: 4, cost: 2.5 });
    c.document = ' DL 7 ';
    dh().post.and.returnValue(of(order('partial', [item(1, 10, 4), item(2, 3, 3)])));
    c.receive();
    expect(dh().post).toHaveBeenCalledOnceWith('shop/purchase-orders/4/receive', { document: 'DL 7', update_cost: true, over_confirmed: false, items: [{ id: 1, pieces: 4, unit_cost: 2.5 }] });
    expect([c.received, c.order.status]).toEqual([null, 'partial']);
    c.dismiss();
    expect(closed).toEqual([true]);
  });

  /**
   * @description More pieces than ordered are asked about - a digit too many would sell goods that do not exist.
   * @input  1000 of 10 missing pieces, refused and confirmed
   * @output the question; nothing sent; POST with over_confirmed
   */
  it('asks about more pieces than ordered', async () => {
    const { c } = open(order());
    c.startReceipt();
    c.received![0].pieces = 1000;
    ctx.confirm.open.and.resolveTo(false);
    await c.receive();
    expect(ctx.confirm.open.calls.mostRecent().args[1]).toContain('shop-purchase-orders.over_line');
    expect(dh().post).not.toHaveBeenCalled();
    ctx.confirm.open.and.resolveTo(true);
    dh().post.and.returnValue(of(order('received')));
    await c.receive();
    expect(dh().post.calls.mostRecent().args[1].over_confirmed).toBeTrue();
  });

  /**
   * @description The expected day and the note are saved only when changed; the closing asks first and says what will happen.
   * @input  save() without and with a change; close() of an order without goods
   * @output one PUT; the question about the cancellation; POST close
   */
  it('changes the day and closes', async () => {
    const { c } = open(order());
    c.save();
    expect(dh().put).not.toHaveBeenCalled();
    c.expectedOn = '2099-02-01';
    dh().put.and.returnValue(of({ ...order(), expected_on: '2099-02-01' }));
    c.save();
    expect(dh().put).toHaveBeenCalledOnceWith('shop/purchase-orders/4', { expected_on: '2099-02-01', note: null });
    ctx.confirm.open.and.resolveTo(true);
    dh().post.and.returnValue(of(order('canceled')));
    await c.close();
    expect(ctx.confirm.open.calls.mostRecent().args[1]).toBe('shop-purchase-orders.cancel_question');
    expect(dh().post).toHaveBeenCalledOnceWith('shop/purchase-orders/4/close', {});
  });

  /**
   * @description Without the permissions, or after the closing, the order is only shown.
   * @input  an open order without permissions; a received one with them
   * @output no form, only printing and closing of the window
   */
  it('only shows the order', () => {
    for (const { fixture } of [open(order(), false, false), open(order('received'))]) {
      expect(fixture.nativeElement.querySelector('form')).toBeNull();
      expect(fixture.nativeElement.querySelectorAll('.am-btn').length).toBe(2);
    }
  });
});
