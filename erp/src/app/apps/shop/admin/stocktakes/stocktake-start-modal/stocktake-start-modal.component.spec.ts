/**
 * @file stocktake-start-modal.component.spec.ts
 * @path src/app/apps/shop/admin/stocktakes/stocktake-start-modal/stocktake-start-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of StocktakeStartModalComponent: the choices by the permissions and the start.
 * @dependencies src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';

import { StocktakeStartModalComponent } from './stocktake-start-modal.component';
import { createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('StocktakeStartModalComponent', () => {
  /**
   * @description Lists the admin may not see are not asked for; the start sends the choice and hands the id over.
   * @input  granted categories only; save() without a name; with a name and category 4
   * @output one list loaded; no request; POST with the category; closed(9)
   */
  it('offers the choices and starts', async () => {
    const ctx = createAdminTestContext({ granted: ['shop-categories-view'] });
    await TestBed.configureTestingModule({ imports: [StocktakeStartModalComponent], providers: ctx.providers }).compileComponents();
    (ctx.dataHandler as any).getCollection.and.returnValue(of([{ id: 4, name: 'Lamps' }]));
    (ctx.dataHandler as any).post.and.returnValue(of({ id: 9 }));
    const fixture = TestBed.createComponent(StocktakeStartModalComponent);
    const component = fixture.componentInstance;
    const closed: (number | null)[] = [];
    component.closed.subscribe(value => closed.push(value));
    fixture.detectChanges();
    expect((ctx.dataHandler as any).getCollection).toHaveBeenCalledOnceWith('shop/categories?no_pagination=true');
    expect([component.categories.length, component.suppliers.length]).toEqual([1, 0]);

    component.name = ' ';
    component.save();
    expect((ctx.dataHandler as any).post).not.toHaveBeenCalled();
    component.name = ' Lamps ';
    component.categoryId = '4';
    component.save();
    expect((ctx.dataHandler as any).post).toHaveBeenCalledOnceWith('shop/stocktakes', { name: 'Lamps', note: null, category_id: 4, supplier_id: null, include_inactive: false, warehouse_id: null, include_empty: false });
    expect(closed).toEqual([9]);
  });
});
