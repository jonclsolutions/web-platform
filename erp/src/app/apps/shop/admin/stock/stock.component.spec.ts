/**
 * @file stock.component.spec.ts
 * @path src/app/apps/shop/admin/stock/stock.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of StockComponent, stock.config.ts and stock.models.ts: the states of the rows, the windows
 *   and who may receive goods.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { ComponentFixture, TestBed, fakeAsync, discardPeriodicTasks } from '@angular/core/testing';
import { of } from 'rxjs';

import { StockComponent } from './stock.component';
import { signedPieces, stockItemName, validPieces } from './stock.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('StockComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<StockComponent>;
  let component: StockComponent;

  const setup = async (granted: string[] | 'all' = 'all') => {
    ctx = createAdminTestContext({ granted });
    await TestBed.configureTestingModule({ imports: [StockComponent], providers: ctx.providers }).compileComponents();
    (ctx.dataHandler as any).get.and.returnValue(of({ row: { id: 'p1' }, movements: [] }));
    fixture = TestBed.createComponent(StockComponent);
    component = fixture.componentInstance;
  };

  afterEach(() => fixture?.destroy());

  /**
   * @description The state of a row says what to do; goods not on sale are never to be ordered.
   * @input  mapListRow() of rows: enough, at the level, sold out, inactive and sold out
   * @output ok, low, sold_out, inactive with the translated label
   */
  it('gives every row its state', async () => {
    await setup();
    const state = (available: number, low: boolean, is_active = true) => (component as any).mapListRow({ available, low, is_active });
    expect(state(20, false)).toEqual(jasmine.objectContaining({ state: 'ok', state_label: 'shop-stock.state_ok' }));
    expect([state(3, true).state, state(0, true).state, state(0, true, false).state]).toEqual(['low', 'sold_out', 'inactive']);
    expect(component.exportRowMap({ available: 0, low: true, is_active: true } as any).state).toBe('sold_out');
  });

  /**
   * @description Goods are received only with the permission to change the stock.
   * @input  granted only shop-stock-view, then all; action openReceipt
   * @output the action hidden and without an effect; then the window opens, also for a transfer
   */
  it('receives goods only with the permission', async () => {
    await setup(['shop-stock-view']);
    const receipt = () => component.toolbarButtons.find(b => b.action === 'openReceipt');
    expect(receipt()?.showIf).toBeFalse();
    component.handleToolbarAction('openReceipt');
    expect(component.receiptMode).toBeNull();
    fixture.destroy();
    TestBed.resetTestingModule();

    await setup();
    expect(receipt()?.showIf).toBeTrue();
    component.handleToolbarAction('openReceipt');
    expect(component.receiptMode).toBe('receipt');
    component.handleToolbarAction('openTransfer');
    expect(component.receiptMode).toBe('transfer' as any);
  });

  /**
   * @description Goods can be moved between warehouses without the right to receive them.
   * @input  granted shop-stock-view and shop-stock-transfers; both actions
   * @output only the transfer opens
   */
  it('moves goods with a permission of its own', async () => {
    await setup(['shop-stock-view', 'shop-stock-transfers']);
    component.handleToolbarAction('openReceipt');
    expect(component.receiptMode).toBeNull();
    component.handleToolbarAction('openTransfer');
    expect(component.receiptMode).toBe('transfer');
  });

  /**
   * @description A row opens the window of the item; closing after a change loads the list again.
   * @input  render, openItem(), closeWindows(false), closeWindows(true)
   * @output shop/stock sorted by the name; window shown and closed; refresh only after the change
   */
  it('opens an item and refreshes after a change', async () => {
    await setup();
    fakeAsync(() => {
      fixture.detectChanges();
      const call = ctx.genericTable.getPaginatedData.calls.mostRecent().args;
      expect([call[0], (call[3] as any).sort_by]).toEqual(['shop/stock', 'product_name']);
      component.openItem({ id: 'p1', product_id: 1, variant_id: null, product_name: 'Mug', variant_name: null, sku: null } as any);
      fixture.detectChanges();
      expect(fixture.nativeElement.querySelector('app-stock-item-modal')).not.toBeNull();
      const refresh = spyOn(component, 'refreshData');
      component.closeWindows(false);
      expect(refresh).not.toHaveBeenCalled();
      component.closeWindows(true);
      expect(component.openedItem).toBeNull();
      expect(refresh).toHaveBeenCalledTimes(1);
      discardPeriodicTasks();
    })();
  });

  /**
   * @description Rules of the pieces: whole numbers within the limit, a minus only in a correction.
   * @input  corrections -2, 0, 1.5, 100001; damage 2, -2; receipt null; names and signs
   * @output true, false ×3; true, false; false; "Mug – Blue", "+5", "−2"
   */
  it('checks the pieces and writes names and signs', () => {
    expect([-2, 0, 1.5, 100001].map(n => validPieces('correction', n))).toEqual([true, false, false, false]);
    expect([validPieces('damage', 2), validPieces('damage', -2), validPieces('receipt', null)]).toEqual([true, false, false]);
    expect([stockItemName({ product_name: 'Mug', variant_name: 'Blue' }), stockItemName({ product_name: 'Mug', variant_name: null })]).toEqual(['Mug – Blue', 'Mug']);
    expect([signedPieces(5), signedPieces(-2)]).toEqual(['+5', '−2']);
  });
});
