/**
 * @file attributes.component.spec.ts
 * @path src/app/apps/shop/admin/attributes/attributes.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the list of attributes and of the combinations of values.
 * @dependencies admin-test-helpers
 */

import { TestBed, discardPeriodicTasks, fakeAsync } from '@angular/core/testing';
import { AttributesComponent } from './attributes.component';
import { ShopAttribute, combinations, sameValues } from './attributes.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('AttributesComponent', () => {
  let ctx: AdminTestContext;
  const colour: ShopAttribute = { id: 1, name: 'Barva', values: [{ id: 10, name: 'Černá' }, { id: 11, name: 'Bílá' }] };
  const size: ShopAttribute = { id: 2, name: 'Velikost', values: [{ id: 20, name: 'M' }, { id: 21, name: 'L' }] };

  /**
   * @description Rows show the values; a row and the toolbar open the window; the list is loaded again only after a change.
   * @input  render; open a row; closed without and with a change; the toolbar; a person without the permission to create
   * @output 'Černá, Bílá'; the window; one refresh; a new one; no button
   */
  it('lists and opens the attributes', async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [AttributesComponent], providers: ctx.providers }).compileComponents();
    fakeAsync(() => {
      const fixture = TestBed.createComponent(AttributesComponent);
      const component = fixture.componentInstance;
      fixture.detectChanges();
      expect(ctx.genericTable.getPaginatedData.calls.mostRecent().args[0]).toBe('shop/attributes');
      expect((component as any).mapListRow(colour).values_label).toBe('Černá, Bílá');
      const refresh = spyOn(component, 'refreshData');
      component.open(colour);
      fixture.detectChanges();
      expect(fixture.nativeElement.querySelector('app-attribute-modal')).not.toBeNull();
      component.close({});
      expect([component.opened, refresh.calls.count()]).toEqual([null, 0]);
      component.handleToolbarAction('handleCreateFormOpened');
      expect(component.opened).toBe('new');
      component.close({ saved: colour });
      expect(refresh).toHaveBeenCalledTimes(1);
      ctx.permissions.granted = new Set(['shop-products-view']);
      ctx.i18n.translations$.next({});
      expect(component.toolbarButtons.find(button => button.action === 'handleCreateFormOpened')!.showIf).toBeFalse();
      fixture.destroy();
      discardPeriodicTasks();
    })();
  });

  /**
   * @description Combinations of the ticked values; an attribute without a ticked value is left out.
   * @input  both colours and M, L; only black; nothing; equal and different values
   * @output four named combinations; one; none; true, false
   */
  it('combines the values', () => {
    expect(combinations([colour, size], { 1: [10, 11], 2: [20, 21] }).map(row => row.name)).toEqual(['Černá - M', 'Černá - L', 'Bílá - M', 'Bílá - L']);
    expect(combinations([colour, size], { 1: [10] })).toEqual([{ name: 'Černá', values: { 1: 10 } }]);
    expect(combinations([colour], {})).toEqual([]);
    expect([sameValues([colour, size], { 1: 10 }, { 1: 10, 2: null }), sameValues([colour, size], { 1: 10 }, { 1: 10, 2: 20 })]).toEqual([true, false]);
  });
});
