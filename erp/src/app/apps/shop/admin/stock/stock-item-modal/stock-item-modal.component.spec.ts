/**
 * @file stock-item-modal.component.spec.ts
 * @path src/app/apps/shop/admin/stock/stock-item-modal/stock-item-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of StockItemModalComponent: loading the item, the rules of a correction / write-off, saving
 *   and refusals.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { StockItemModalComponent } from './stock-item-modal.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('StockItemModalComponent', () => {
  const row: any = { id: 'v7', product_id: 3, variant_id: 7, product_name: 'Mug', variant_name: 'Blue', sku: 'M-B', available: 5, reserved: 2, physical: 7 };
  const movement = { id: 1, reason: 'order', pieces: -2, stock_after: 5, order_number: 'ORD-1', document: null, note: null, created_at: '2026-12-24T10:00:00Z' };
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<StockItemModalComponent>;
  let component: StockItemModalComponent;
  let closed: boolean[];

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [StockItemModalComponent], providers: ctx.providers }).compileComponents();
    (ctx.dataHandler as any).get.and.returnValue(of({ row, movements: [movement] }));
    (ctx.dataHandler as any).post.and.returnValue(of([]));
    fixture = TestBed.createComponent(StockItemModalComponent);
    component = fixture.componentInstance;
    // the number of the list is older than the one the window loads
    fixture.componentRef.setInput('item', { ...row, available: 9 });
    fixture.componentRef.setInput('canUpdate', true);
    closed = [];
    component.closed.subscribe(value => closed.push(value));
    fixture.detectChanges();
  });

  /**
   * @description The window loads the item again and shows its numbers and movements.
   * @input  item v7 of the list with 9 pcs, the API has 5
   * @output GET with both ids; 5 / 2 / 7; "−2" and the number of the order
   */
  it('loads the item with its movements', () => {
    expect((ctx.dataHandler as any).get).toHaveBeenCalledOnceWith('shop/stock/item?product_id=3&variant_id=7');
    expect(Array.from(fixture.nativeElement.querySelectorAll('.stock-numbers dd')).map((e: any) => e.textContent)).toEqual(['5', '2', '7']);
    const history = fixture.nativeElement.querySelector('.stock-history').textContent;
    expect(history).toContain('−2');
    expect(history).toContain('ORD-1');
  });

  /**
   * @description A correction goes both ways, a write-off takes pieces out; pieces of orders and a missing note stop it.
   * @input  correction -2 without / with a note; -6; damage 3; damage 6
   * @output invalid, valid; too many; change -3 valid; too many
   */
  it('checks the entered movement', () => {
    component.pieces = -2;
    expect([component.change, component.valid]).toEqual([-2, false]);
    component.note = 'Counted';
    expect(component.valid).toBeTrue();
    component.pieces = -6;
    expect([component.tooMany, component.valid]).toEqual([true, false]);
    component.reason = 'damage';
    component.pieces = 3;
    expect([component.change, component.valid]).toEqual([-3, true]);
    component.pieces = 6;
    expect(component.valid).toBeFalse();
  });

  /**
   * @description Saving sends the entered pieces; a refusal because of a sale keeps the window open.
   * @input  save() without data; damage 2 with a note; the same refused SHOP_OUT_OF_STOCK
   * @output no request; POST with the ids and closed(true); message of the shop, still open
   */
  it('saves the movement', () => {
    component.save();
    expect((ctx.dataHandler as any).post).not.toHaveBeenCalled();
    component.reason = 'damage';
    component.pieces = 2;
    component.note = ' Broken ';
    component.save();
    expect((ctx.dataHandler as any).post).toHaveBeenCalledOnceWith('shop/stock/movements', { reason: 'damage', note: 'Broken', items: [{ product_id: 3, variant_id: 7, pieces: 2 }] });
    expect(closed).toEqual([true]);

    (ctx.dataHandler as any).post.and.returnValue(throwError(() => ({ error: { error_code: 'SHOP_OUT_OF_STOCK', item: 'Mug', available: 1 } })));
    component.save();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'shop-stock.stock_error_message', 'danger');
    expect([closed, component.saving]).toEqual([[true], false]);
  });
});
