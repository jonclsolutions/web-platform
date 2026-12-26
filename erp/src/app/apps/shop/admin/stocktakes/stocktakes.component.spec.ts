/**
 * @file stocktakes.component.spec.ts
 * @path src/app/apps/shop/admin/stocktakes/stocktakes.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of StocktakesComponent, stocktakes.config.ts and stocktakes.models.ts: the list, the windows and the
 *   selection of the items.
 * @dependencies src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { ComponentFixture, TestBed, fakeAsync, discardPeriodicTasks } from '@angular/core/testing';
import { of } from 'rxjs';

import { StocktakesComponent } from './stocktakes.component';
import { StocktakeItem, visibleItems } from './stocktakes.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('StocktakesComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<StocktakesComponent>;
  let component: StocktakesComponent;

  const setup = async (granted: string[] | 'all' = 'all') => {
    ctx = createAdminTestContext({ granted });
    await TestBed.configureTestingModule({ imports: [StocktakesComponent], providers: ctx.providers }).compileComponents();
    (ctx.dataHandler as any).get.and.returnValue(of({ id: 3, name: 'Year end', status: 'open', items: [] }));
    fixture = TestBed.createComponent(StocktakesComponent);
    component = fixture.componentInstance;
  };

  afterEach(() => fixture?.destroy());

  /**
   * @description Without the permission to change the stock nothing can be started.
   * @input  granted only shop-stock-view; action handleCreateFormOpened
   * @output the action hidden, no window
   */
  it('starts a stock-taking only with the permission', async () => {
    await setup(['shop-stock-view']);
    expect(component.toolbarButtons.find(b => b.action === 'handleCreateFormOpened')?.showIf).toBeFalse();
    component.handleToolbarAction('handleCreateFormOpened');
    expect(component.showStart).toBeFalse();
  });

  /**
   * @description The list shows the progress; a started stock-taking opens at once; the list is loaded again after a change.
   * @input  render; mapListRow(); startClosed(3); closeStocktake(false / true)
   * @output shop/stocktakes by id desc; "2 / 5"; the window of 3; two refreshes
   */
  it('lists, starts and opens', async () => {
    await setup();
    fakeAsync(() => {
      fixture.detectChanges();
      const call = ctx.genericTable.getPaginatedData.calls.mostRecent().args;
      expect([call[0], (call[3] as any).sort_direction]).toEqual(['shop/stocktakes', 'desc']);
      expect((component as any).mapListRow({ status: 'open', counted_count: 2, items_count: 5 })).toEqual(jasmine.objectContaining({ status_label: 'shop-stocktakes.status_open', progress: '2 / 5' }));

      const refresh = spyOn(component, 'refreshData');
      component.handleToolbarAction('handleCreateFormOpened');
      component.startClosed(3);
      fixture.detectChanges();
      expect([component.showStart, component.openedId]).toEqual([false, 3]);
      expect(fixture.nativeElement.querySelector('app-stocktake-modal')).not.toBeNull();
      component.closeStocktake(false);
      expect(refresh).toHaveBeenCalledTimes(1);
      component.closeStocktake(true);
      expect([component.openedId, refresh.calls.count()]).toEqual([null, 2]);
      discardPeriodicTasks();
    })();
  });

  /**
   * @description The views and the search by all words in the name, the variant and the code.
   * @input  not counted lamp, matching mug, shirt with a difference; views and searches
   * @output ids by view; "shirt blue" and "l-1" find one item
   */
  it('chooses the shown items', () => {
    const items = [
      { id: 1, product_name: 'Lamp', variant_name: null, sku: 'L-1', counted: null, difference: null },
      { id: 2, product_name: 'Mug', variant_name: null, sku: null, counted: 0, difference: 0 },
      { id: 3, product_name: 'Shirt', variant_name: 'Blue', sku: null, counted: 1, difference: -2 },
    ] as StocktakeItem[];
    const ids = (view: any, search = '') => visibleItems(items, view, search).map(i => i.id);
    expect([ids('all'), ids('uncounted'), ids('differences')]).toEqual([[1, 2, 3], [1], [3]]);
    expect([ids('all', ' shirt  BLUE'), ids('all', 'l-1'), ids('uncounted', 'mug')]).toEqual([[3], [1], []]);
  });
});
