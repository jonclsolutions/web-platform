/**
 * @file shop-warehouses.service.spec.ts
 * @path src/app/apps/shop/admin/shared/shop-warehouses.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ShopWarehousesService and WarehouseSelectComponent: one warehouse asks nothing, more of them give a choice, a column and a filter.
 * @dependencies src/testing/admin-test-helpers.ts
 */

import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';
import { ShopWarehousesService } from './shop-warehouses.service';
import { WarehouseSelectComponent } from './warehouse-select/warehouse-select.component';

describe('ShopWarehousesService', () => {
  let ctx: AdminTestContext;
  let get: jasmine.Spy;
  const places = [{ id: 5, name: 'Brno', is_main: false }, { id: 1, name: 'Main', is_main: true }];

  beforeEach(() => {
    ctx = createAdminTestContext();
    get = (ctx.dataHandler as any).getInBackground = jasmine.createSpy('getInBackground').and.returnValue(of(places));
    TestBed.configureTestingModule({ imports: [WarehouseSelectComponent], providers: ctx.providers });
  });

  /**
   * @description Two places give a column behind the first one and a filter at the beginning; one place, a switched-off part or a failure nothing.
   * @input Two places; one; the part off; the API fails.
   * @output warehouse.name and warehouse_id with both options; the lists unchanged ×3, the API not asked for the part that is off.
   */
  it('offers more places only', () => {
    const service = TestBed.inject(ShopWarehousesService);
    const columns: any[] = [{ key: 'a' }, { key: 'b' }];
    const keys = () => [service.withColumn(columns).map(column => column.key), service.withFilter(columns).map(column => column.key)];
    service.places$.subscribe();
    expect(keys()).toEqual([['a', 'warehouse.name', 'b'], ['warehouse_id', 'a', 'b']]);
    expect(service.withFilter([])[0].options).toEqual([{ value: '5', label: 'Brno' }, { value: '1', label: 'Main' }] as any);
    get.and.returnValue(of([places[1]]));
    service.reload();
    expect(keys()).toEqual([['a', 'b'], ['a', 'b']]);
    get.and.returnValue(throwError(() => new Error('500')));
    service.reload();
    get.calls.reset();
    ctx.auth.session.offPages = { shop: ['warehouses'] };
    service.reload();
    expect(service.places).toEqual([]);
    expect(get).not.toHaveBeenCalled();
  });

  /**
   * @description The select starts with the main place and hands the chosen one over; with one place it is not there.
   * @input Two places; Brno chosen; one place.
   * @output "Main" shown; value 5; no select.
   */
  it('lets a place be chosen', async () => {
    const fixture = TestBed.createComponent(WarehouseSelectComponent);
    fixture.componentRef.setInput('fieldId', 'place');
    fixture.componentRef.setInput('label', 'Where');
    fixture.detectChanges();
    await fixture.whenStable();
    const select = () => fixture.nativeElement.querySelector('select') as HTMLSelectElement | null;
    expect(select()!.selectedOptions[0].textContent).toBe('Main');
    select()!.selectedIndex = 0;
    select()!.dispatchEvent(new Event('change'));
    expect(fixture.componentInstance.value()).toBe(5);
    get.and.returnValue(of([places[1]]));
    TestBed.inject(ShopWarehousesService).reload();
    fixture.detectChanges();
    expect(select()).toBeNull();
  });
});
