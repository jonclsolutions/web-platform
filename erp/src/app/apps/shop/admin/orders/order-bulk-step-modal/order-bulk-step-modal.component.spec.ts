/**
 * @file order-bulk-step-modal.component.spec.ts
 * @path src/app/apps/shop/admin/orders/order-bulk-step-modal/order-bulk-step-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the step for the selected orders.
 * @dependencies admin-test-helpers
 */

import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';
import { OrderBulkStepModalComponent } from './order-bulk-step-modal.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('OrderBulkStepModalComponent', () => {
  let ctx: AdminTestContext;
  const dh = () => ctx.dataHandler as any;
  const open = () => {
    const fixture = TestBed.createComponent(OrderBulkStepModalComponent);
    fixture.componentRef.setInput('ids', [1, 2, 3]);
    fixture.detectChanges();
    const closed: boolean[] = [];
    fixture.componentInstance.closed.subscribe(value => closed.push(value));
    return { c: fixture.componentInstance, fixture, closed };
  };

  beforeEach(async () => {
    ctx = createAdminTestContext();
    ctx.i18n.getValue.and.callFake((key: string) => (key === 'shop-orders.bulk_result' ? '{done}/{notified}' : key));
    await TestBed.configureTestingModule({ imports: [OrderBulkStepModalComponent], providers: ctx.providers }).compileComponents();
  });

  /**
   * @description The step goes for all selected orders; the result says how many changed and which were left out.
   * @input  save() without a step; ship; the API refuses one order by its state and a withdrawn one; save() again; close
   * @output nothing; POST with the e-mails ticked; '2/2' and the numbers by the reason; one request; closed(true)
   */
  it('does a step for the selected orders', () => {
    const { c, fixture, closed } = open();
    c.save();
    expect(dh().post).not.toHaveBeenCalled();
    dh().post.and.returnValue(of({ done: 2, notified: 2, refused: [{ id: 3, order_number: '2026120003', reason: 'state' }, { id: 4, order_number: '2026120004', reason: 'withdrawn' }], unpaid: [{ id: 1, order_number: '2026120001' }] }));
    c.step = 'ship';
    c.onStepChange();
    c.save();
    c.save();
    expect(dh().post).toHaveBeenCalledOnceWith('shop/orders/advance', { ids: [1, 2, 3], step: 'ship', notify: true });
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('2/2');
    expect(fixture.nativeElement.textContent).toContain('2026120003');
    expect([c.refused('state'), c.refused('withdrawn'), c.sentUnpaid]).toEqual(['2026120003', '2026120004', '2026120001']);
    c.dismiss();
    expect(closed).toEqual([true]);
  });

  /**
   * @description The handover can take the money with it, there is no e-mail about it; a failure leaves the window open.
   * @input  deliver with the money; the API fails; close
   * @output POST with paid and without an e-mail; no result; closed(false)
   */
  it('hands the goods over with the money', () => {
    const { c, closed } = open();
    dh().post.and.returnValue(throwError(() => new Error('x')));
    c.step = 'deliver';
    c.onStepChange();
    c.paid = true;
    c.save();
    expect(dh().post.calls.mostRecent().args[1]).toEqual({ ids: [1, 2, 3], step: 'deliver', notify: false, paid: true });
    expect([c.result, c.saving]).toEqual([null, false]);
    c.dismiss();
    expect(closed).toEqual([false]);
  });
});
