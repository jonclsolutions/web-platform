/**
 * @file stock-movements.component.spec.ts
 * @path src/app/apps/shop/admin/stock-movements/stock-movements.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of StockMovementsComponent and stock-movements.config.ts: the book is read only, its
 *   rows are readable and a row opens its detail without another request.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { ComponentFixture, TestBed, fakeAsync, discardPeriodicTasks } from '@angular/core/testing';

import { StockMovementsComponent } from './stock-movements.component';
import { STOCK_REASONS } from '../stock/stock.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';
import cz from '../i18n/cz.json';
import en from '../i18n/en.json';

describe('StockMovementsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<StockMovementsComponent>;
  let component: StockMovementsComponent;

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [StockMovementsComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(StockMovementsComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => fixture.destroy());

  /**
   * @description A movement cannot be created, changed or deleted here; every reason has its name in both languages.
   * @input  component created; reasons of the filter
   * @output toolbar filters, export; no row buttons; all reasons translated
   */
  it('is a read-only book', () => {
    expect(component.toolbarButtons.map(b => b.action)).toEqual(['toggleFilters', 'exportActiveTable']);
    expect(component.buttons).toEqual([]);
    expect(component.filterColumns.find(c => c.key === 'reason')?.options?.map((o: any) => o.value)).toEqual(STOCK_REASONS);
    for (const texts of [cz, en] as any[]) {
      expect(STOCK_REASONS.filter(reason => !texts['shop-stock-movements'][`reason_${reason}`])).toEqual([]);
    }
  });

  /**
   * @description Rows show the goods with the variant, the reason, signed pieces and where the movement came from.
   * @input  mapListRow() of a sale of a variant; of a receipt with a document and a note
   * @output "Mug – Blue", reason_order, "−2", the order; "DL 12 · Pallet"
   */
  it('makes the rows readable', () => {
    const map = (row: any) => (component as any).mapListRow({ product_name: 'Mug', variant_name: null, order_number: null, document: null, note: null, ...row });
    expect(map({ variant_name: 'Blue', reason: 'order', pieces: -2, order_number: 'ORD-1' })).toEqual(jasmine.objectContaining({
      item_name: 'Mug – Blue', reason_label: 'shop-stock-movements.reason_order', pieces_label: '−2', source: 'ORD-1' }));
    expect(map({ reason: 'receipt', pieces: 5, document: 'DL 12', note: 'Pallet' }).source).toBe('DL 12 · Pallet');
  });

  /**
   * @description The newest movements first; a row opens its detail from the loaded data.
   * @input  render; handleViewDetails(row)
   * @output shop/stock/movements by id desc; the detail shown, no request for one record
   */
  it('loads the book and opens a detail', fakeAsync(() => {
    fixture.detectChanges();
    const call = ctx.genericTable.getPaginatedData.calls.mostRecent().args;
    expect([call[0], (call[3] as any).sort_by, (call[3] as any).sort_direction]).toEqual(['shop/stock/movements', 'id', 'desc']);
    component.handleViewDetails({ id: 4 } as any);
    expect([component.showDetails, component.selectedItemForDetails.id]).toEqual([true, 4]);
    discardPeriodicTasks();
  }));
});
