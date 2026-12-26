/**
 * @file complaint-modal.component.spec.ts
 * @path src/app/apps/shop/admin/complaints/complaint-modal/complaint-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the window of a complaint: settling, refusals, permissions.
 * @dependencies admin-test-helpers
 */

import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of, throwError } from 'rxjs';
import { ComplaintModalComponent } from './complaint-modal.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('ComplaintModalComponent', () => {
  let ctx: AdminTestContext;
  const dh = () => ctx.dataHandler as any;
  const complaint = (more = {}): any => ({ id: 3, number: 'REK-1', order_id: 9, order_number: '1', product_id: 5, product_name: 'Lamp', quantity: 2, name: 'Jan', email: 'jan@example.com', phone: null,
    description: 'x', demand: 'repair', received_on: '2025-01-01', due_on: '2025-01-31', days_left: 5, status: 'open', resolution: null, statement: null, repair_days: null, resolved_at: null, note: null, created_at: '', ...more });
  const open = (value: any, canUpdate = true) => {
    const fixture = TestBed.createComponent(ComplaintModalComponent);
    fixture.componentRef.setInput('complaint', value);
    fixture.componentRef.setInput('canUpdate', canUpdate);
    fixture.detectChanges();
    const closed: any[] = [];
    fixture.componentInstance.closed.subscribe(closing => closed.push(closing));
    return { c: fixture.componentInstance, fixture, closed };
  };

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [ComplaintModalComponent], providers: [...ctx.providers, provideRouter([])] }).compileComponents();
  });

  /**
   * @description A replacement may take the goods from the stock; missing pieces keep the complaint open; then it is settled.
   * @input  replacement; refused by SHOP_OUT_OF_STOCK; done; dismiss()
   * @output POST with take_stock and notify; the message with the pieces; settled, closed({ changed: true })
   */
  it('settles by a replacement', () => {
    const { c, fixture, closed } = open(complaint());
    c.resolving = true;
    fixture.detectChanges();
    expect(c.valid).toBeFalse();
    c.resolution = 'replacement';
    dh().post.and.returnValue(throwError(() => ({ error: { error_code: 'SHOP_OUT_OF_STOCK', available: 1 } })));
    c.resolve();
    expect(dh().post).toHaveBeenCalledOnceWith('shop/complaints/3/resolve', { resolution: 'replacement', statement: null, notify: true, take_stock: true });
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'shop-complaints.stock_error', 'danger');
    expect(c.resolving).toBeTrue();
    dh().post.and.returnValue(of(complaint({ status: 'resolved', days_left: null, resolution: 'replacement', resolved_at: '2025-01-05T10:00:00Z' })));
    c.resolve();
    fixture.detectChanges();
    expect([c.resolving, c.complaint.status]).toEqual([false, 'resolved']);
    c.dismiss();
    expect(closed).toEqual([{ changed: true }]);
  });

  /**
   * @description A rejection needs its reasons, a repair its duration; goods outside of the e-shop are never taken from the stock.
   * @input  rejected without / with a text; repair without / with days; replacement of typed goods
   * @output false, true; false, true; no offer of the stock
   */
  it('asks for what the confirmation needs', () => {
    const { c } = open(complaint({ product_id: null }));
    c.resolution = 'rejected';
    expect(c.valid).toBeFalse();
    c.statement = 'Cut';
    expect(c.valid).toBeTrue();
    c.resolution = 'repair';
    expect(c.valid).toBeFalse();
    c.repairDays = 0;
    expect(c.valid).toBeTrue();
    c.resolution = 'replacement';
    expect(c.offersStock).toBeFalse();
  });

  /**
   * @description Promised money which has not left the order is told; once it has, the amount is shown.
   * @input  refund with 40 paid and nothing returned; with 15 returned; a repair; goods without an order
   * @output the note with the link; the amount, no note; nothing ×2
   */
  it('watches the promised money', () => {
    const settled = (resolution: string, order_money: any) => open(complaint({ status: 'resolved', resolution, order_money })).c;
    const waiting = open(complaint({ status: 'resolved', resolution: 'refund', order_money: { currency: 'EUR', paid: 40, refunded: 0 } }));
    expect(waiting.c.owesMoney).toBeTrue();
    expect(waiting.fixture.nativeElement.querySelector('[role=status] a').getAttribute('href')).toBe('/admin/shop/orders?record=9');
    const paid = settled('discount', { currency: 'EUR', paid: 40, refunded: 15 });
    expect([paid.owesMoney, paid.returned.includes('15')]).toEqual([false, true]);
    expect([settled('repair', { currency: 'EUR', paid: 40, refunded: 0 }).owesMoney, settled('refund', null).owesMoney]).toEqual([false, false]);
  });

  /**
   * @description Who only looks, or a settled complaint, has just the printing.
   * @input  an open one without the permission; a settled one; an open one with it
   * @output 2, 2 and 3 buttons
   */
  it('offers the settlement only for an open complaint', () => {
    const buttons = [open(complaint(), false), open(complaint({ status: 'resolved', days_left: null, resolution: 'refund' })), open(complaint())]
      .map(({ fixture }) => fixture.nativeElement.querySelectorAll('.am-btn').length);
    expect(buttons).toEqual([2, 2, 3]);
  });
});
