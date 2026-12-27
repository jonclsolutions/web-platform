/**
 * @file purchase-form-modal.component.spec.ts
 * @path src/app/apps/shop/admin/purchase-orders/purchase-form-modal/purchase-form-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the window of a new order at a supplier and of a draft.
 * @dependencies admin-test-helpers
 */

import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';
import { PurchaseFormModalComponent } from './purchase-form-modal.component';
import { dayAhead } from '../purchase-orders.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('PurchaseFormModalComponent', () => {
  let ctx: AdminTestContext;
  const dh = () => ctx.dataHandler as any;
  const goods = [
    { product_id: 5, variant_id: null, product_name: 'Lamp', variant_name: null, sku: 'L', supplier_code: 'AL-1', available: 2, on_the_way: 0, warning_level: 5, min_quantity: 12, delivery_days: 7, unit_cost: 3.5, proposed: 12 },
    { product_id: 6, variant_id: 9, product_name: 'Shirt', variant_name: 'M', sku: null, supplier_code: null, available: 8, on_the_way: 1, warning_level: 5, min_quantity: null, delivery_days: null, unit_cost: null, proposed: 0 },
  ];
  const open = (order: any = null) => {
    const fixture = TestBed.createComponent(PurchaseFormModalComponent);
    fixture.componentRef.setInput('order', order);
    fixture.detectChanges();
    const closed: boolean[] = [];
    fixture.componentInstance.closed.subscribe(value => closed.push(value));
    return { c: fixture.componentInstance, fixture, closed };
  };

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [PurchaseFormModalComponent], providers: ctx.providers }).compileComponents();
    dh().getCollection.and.callFake((url: string) => of(url.includes('goods') ? goods : [{ id: 1, name: 'Alfa' }]));
  });

  /**
   * @description The choice of a supplier fills the proposed goods and the expected day; more goods bring their price and smallest quantity.
   * @input  supplier 1; a new line with the variant, 3 pieces, the lamp once more; save as ordered
   * @output line of 12 lamps for 3.50; the day in 7 days; a repeated line refused; POST with both goods; closed(true)
   */
  it('proposes and orders', () => {
    const { c, fixture, closed } = open();
    expect(c.valid).toBeFalse();
    c.supplierId = '1';
    c.loadGoods();
    expect(dh().getCollection).toHaveBeenCalledWith('shop/purchase-orders/goods?supplier_id=1');
    expect(c.lines).toEqual([{ item: 'p5', quantity: 12, cost: 3.5 }]);
    expect(c.expectedOn).toBe(dayAhead(7));
    expect(c.proposed).toBeTrue();
    c.addLine();
    c.lines[1].item = 'p5';
    c.onGoodsChange(c.lines[1]);
    expect([c.isRepeated(c.lines[1]), c.valid, c.lines[1].quantity]).toEqual([true, false, 12]);
    c.lines[1].item = 'v9';
    c.onGoodsChange(c.lines[1]);
    c.lines[1].quantity = 3;
    fixture.detectChanges();
    dh().post.and.returnValue(of({}));
    c.save(true);
    expect(dh().post).toHaveBeenCalledOnceWith('shop/purchase-orders', {
      supplier_id: 1, ordered: true, expected_on: dayAhead(7), warehouse_id: null, note: null,
      items: [{ product_id: 5, variant_id: null, quantity: 12, unit_cost: 3.5 }, { product_id: 6, variant_id: 9, quantity: 3, unit_cost: null }],
    });
    expect(closed).toEqual([true]);
  });

  /**
   * @description A draft keeps its lines, not the proposed ones; it can be deleted after a question.
   * @input  a draft with 2 shirts; save as a draft refused by the API; delete refused and confirmed by the admin
   * @output PUT of the draft, the window stays; one DELETE; closed(true)
   */
  it('changes and deletes a draft', async () => {
    const { c, fixture, closed } = open({ id: 4, number: 'PO-1', supplier_id: 1, expected_on: null, note: 'x', items: [{ id: 1, product_id: 6, variant_id: 9, quantity: 2, unit_cost: 1 }] });
    expect(fixture.nativeElement.textContent).not.toContain('shop-purchase-orders.proposal_hint'); // the lines are the admin's
    expect(c.lines).toEqual([{ item: 'v9', quantity: 2, cost: 1 }]);
    dh().put.and.returnValue(throwError(() => new Error('x')));
    c.save(false);
    expect(dh().put.calls.mostRecent().args[0]).toBe('shop/purchase-orders/4');
    expect(closed).toEqual([]);
    dh().delete.and.returnValue(of({ id: 4 }));
    ctx.confirm.open.and.resolveTo(false);
    await c.remove();
    ctx.confirm.open.and.resolveTo(true);
    await c.remove();
    expect(dh().delete).toHaveBeenCalledOnceWith('shop/purchase-orders/4');
    expect(closed).toEqual([true]);
  });
});
