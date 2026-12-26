/**
 * @file order-source-modal.component.spec.ts
 * @path src/app/apps/shop/admin/orders/order-source-modal/order-source-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of OrderSourceModalComponent: the goods of the place, checked pieces, saving and a shortage in the other warehouse.
 * @dependencies src/testing/admin-test-helpers.ts
 */

import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { OrderSourceModalComponent } from './order-source-modal.component';
import { ShopWarehousesService } from '../../shared/shop-warehouses.service';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('OrderSourceModalComponent', () => {
  let ctx: AdminTestContext;
  let component: OrderSourceModalComponent;
  let closed: any[];

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [OrderSourceModalComponent], providers: ctx.providers }).compileComponents();
    spyOnProperty(TestBed.inject(ShopWarehousesService), 'places').and.returnValue([{ id: 1, name: 'Main' }, { id: 5, name: 'Brno' }] as any);
    const fixture = TestBed.createComponent(OrderSourceModalComponent);
    fixture.componentRef.setInput('order', { id: 7, order_number: '1', items: [{ id: 8, product_name: 'Mug', variant_name: 'Red', quantity: 5 }] });
    fixture.componentRef.setInput('source', { id: 1, name: 'Main', items: [{ id: 8, pieces: 3 }] });
    component = fixture.componentInstance;
    closed = [];
    component.closed.subscribe(value => closed.push(value));
    fixture.detectChanges();
  });

  /**
   * @description Everything that waits is offered to the other place; the pieces have to fit.
   * @input The window; 4, 0 and 2 pieces; save.
   * @output "Mug – Red" 3 pcs to Brno; not valid ×2; POST with 2 pieces, the changed order handed over.
   */
  it('sends goods from another warehouse', () => {
    expect([component.to, component.places.map(place => place.name), component.lines[0]]).toEqual([5, ['Brno'], { id: 8, name: 'Mug – Red', waiting: 3, pieces: 3 }] as any);
    const valid = (pieces: number) => { component.lines[0].pieces = pieces; return component.valid; };
    expect([valid(4), valid(0), valid(2)]).toEqual([false, false, true]);
    (ctx.dataHandler as any).post.and.returnValue(of({ id: 7 }));
    component.save();
    expect((ctx.dataHandler as any).post).toHaveBeenCalledOnceWith('shop/orders/7/sources', { from: 1, to: 5, items: [{ id: 8, pieces: 2 }] });
    expect(closed).toEqual([{ id: 7 }]);
  });

  /**
   * @description The other warehouse has fewer pieces: said, the window stays.
   * @input SHOP_OUT_OF_STOCK.
   * @output The alert; nothing closed.
   */
  it('says that the other warehouse does not have the goods', () => {
    (ctx.dataHandler as any).post.and.returnValue(throwError(() => ({ error: { error_code: 'SHOP_OUT_OF_STOCK', item: 'Mug', available: 1 } })));
    component.save();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'shop-orders.source_short', 'danger');
    expect([closed, component.saving]).toEqual([[], false]);
  });
});
