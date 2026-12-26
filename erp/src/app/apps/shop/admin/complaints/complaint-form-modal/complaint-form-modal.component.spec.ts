/**
 * @file complaint-form-modal.component.spec.ts
 * @path src/app/apps/shop/admin/complaints/complaint-form-modal/complaint-form-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the window of a new and of a changed complaint.
 * @dependencies admin-test-helpers
 */

import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';
import { ComplaintFormModalComponent } from './complaint-form-modal.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('ComplaintFormModalComponent', () => {
  let ctx: AdminTestContext;
  const dh = () => ctx.dataHandler as any;
  const order = { id: 9, order_number: '2026120001', name: 'Eva Nová', email: 'eva@example.com', phone: null, delivered_at: '2026-12-01T10:00:00Z', items: [{ id: 4, name: 'Shirt – M', quantity: 2 }] };
  const open = (inputs: Record<string, unknown>) => {
    const fixture = TestBed.createComponent(ComplaintFormModalComponent);
    Object.entries(inputs).forEach(([key, value]) => fixture.componentRef.setInput(key, value));
    fixture.detectChanges();
    const closed: any[] = [];
    fixture.componentInstance.closed.subscribe(value => closed.push(value));
    return { c: fixture.componentInstance, fixture, closed };
  };

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [ComplaintFormModalComponent], providers: ctx.providers }).compileComponents();
  });

  /**
   * @description The order fills in the customer and its only goods; the period follows the day; the customer gets the confirmation.
   * @input  number of the order; description, demand; a day in the past; save
   * @output contact, item 4; due_on 30 days after the day; POST with the order and without typed goods; closed(complaint)
   */
  it('enters a complaint of an order', () => {
    dh().get.and.returnValue(of(order));
    const { c, closed } = open({ orderNumber: '2026120001' });
    expect(dh().get).toHaveBeenCalledOnceWith('shop/complaints/order?number=2026120001');
    expect([c.form.name, c.form.email, c.orderItemId, c.valid]).toEqual(['Eva Nová', 'eva@example.com', '4', false]);
    Object.assign(c.form, { description: ' Torn ', demand: 'repair', received_on: '2025-01-15' });
    c.onReceivedChange();
    expect([c.form.due_on, c.isLonger, c.valid]).toEqual(['2025-02-14', false, true]);
    c.form.quantity = 3; // only 2 were bought
    expect([c.ordered, c.valid]).toEqual([2, false]);
    c.form.quantity = 1;
    dh().post.and.returnValue(of({ id: 1 }));
    c.save();
    expect(dh().post).toHaveBeenCalledOnceWith('shop/complaints', { quantity: 1, name: 'Eva Nová', email: 'eva@example.com', phone: null, description: 'Torn', demand: 'repair',
      received_on: '2025-01-15', due_on: '2025-02-14', note: null, order_id: 9, order_item_id: 4, notify: true });
    expect(closed).toEqual([{ id: 1 }]);
  });

  /**
   * @description An unknown number says so and the goods are typed; without an e-mail nothing is sent to the customer; a longer period is told.
   * @input  an unknown number, typed goods; a period of 40 days; the API refuses
   * @output notFound; POST with the goods, notify false; the window stays; another number clears the message
   */
  it('enters goods without an order', () => {
    dh().get.and.returnValue(of(null));
    const { c, closed } = open({ orderNumber: '5' });
    expect([c.notFound, c.order]).toEqual([true, null]);
    Object.assign(c.form, { product_name: ' Lamp ', name: 'Jan', description: 'x', demand: 'refund', received_on: '2025-01-01', due_on: '2025-02-10' });
    expect(c.isLonger).toBeTrue();
    dh().post.and.returnValue(throwError(() => new Error('x')));
    c.save();
    expect(dh().post.calls.mostRecent().args[1]).toEqual(jasmine.objectContaining({ product_name: 'Lamp', email: null, notify: false }));
    expect([closed, c.saving]).toEqual([[], false]);
    c.onNumberChange();
    expect(c.notFound).toBeFalse();
  });

  /**
   * @description An open complaint is changed without its goods and without an e-mail.
   * @input  a complaint; another demand; save
   * @output PUT of the complaint without goods and notify
   */
  it('changes a complaint', () => {
    const { c, fixture } = open({ complaint: { id: 3, number: 'REK-1', product_name: 'Lamp', quantity: 1, name: 'Jan', email: null, phone: null, description: 'x', demand: 'repair', received_on: '2025-01-01', due_on: '2025-01-31', note: null } });
    expect(fixture.nativeElement.querySelector('#complaint-order')).toBeNull();
    c.form.demand = 'discount';
    dh().put.and.returnValue(of({ id: 3 }));
    c.save();
    expect(dh().put).toHaveBeenCalledOnceWith('shop/complaints/3', { quantity: 1, name: 'Jan', email: null, phone: null, description: 'x', demand: 'discount', received_on: '2025-01-01', due_on: '2025-01-31', note: null });
  });
});
