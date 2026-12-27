/**
 * @file warehouses.component.spec.ts
 * @path src/app/apps/shop/admin/warehouses/warehouses.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of WarehousesComponent: texts and permissions, the fields of a store, what is saved for a warehouse, the choices of the other forms.
 * @dependencies src/testing/admin-test-helpers.ts (the i18n double returns the key path)
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of } from 'rxjs';

import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';
import { ShopWarehousesService } from '../shared/shop-warehouses.service';
import { WarehousesComponent } from './warehouses.component';

describe('WarehousesComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<WarehousesComponent>;
  let component: WarehousesComponent;
  const shown = () => component.shownFields.map(field => field.column_name);
  const OF_WAREHOUSE = ['name', 'type', 'address', 'sort_order', 'user_ids', 'notes'];

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [WarehousesComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(WarehousesComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => fixture.destroy());

  /**
   * @description Texts, permissions and the readable kind of a place.
   * @input Component created; the main warehouse and a store of the list.
   * @output Caption, permission of the changes; "warehouse (main)" and "store".
   */
  it('builds the configuration', () => {
    expect(component.tableCaption).toBe('shop-warehouses.table_header');
    expect(component.buttons.map(button => button.permission)).toEqual([undefined, 'shop-warehouses-update', 'shop-warehouses-update']);
    // The main warehouse cannot be closed.
    expect([{ is_main: true }, { is_main: false }].map(place => component.buttons.find(button => button.action === 'delete')!.visibleWhen!(place))).toEqual([false, true]);
    const label = (row: any) => (component as any).mapListRow(row).type_label;
    expect([label({ type: 'warehouse', is_main: true }), label({ type: 'store' })]).toEqual(['shop-warehouses.type_warehouse (shop-warehouses.main)', 'shop-warehouses.type_store']);
    expect(component.toolbarButtons.map(button => button.action)).toEqual(['handleCreateFormOpened', 'toggleTable']);
  });

  /**
   * @description Opening hours, phone and the pickup belong to a store.
   * @input New; "store" chosen; a stored store and a warehouse opened.
   * @output Without / with / with / without the three fields.
   */
  it('asks for the data of a store', () => {
    component.handleCreateFormOpened();
    expect(shown()).toEqual(OF_WAREHOUSE);
    component.onFieldChanged({ columnName: 'name', value: 'store' });
    expect(shown()).toEqual(OF_WAREHOUSE);
    component.onFieldChanged({ columnName: 'type', value: 'store' });
    expect(shown().length).toBe(9);
    component.handleEditFormOpened({ id: 2, type: 'warehouse' });
    expect(shown()).toEqual(OF_WAREHOUSE);
    component.handleEditFormOpened({ id: 1, type: 'store' });
    expect(shown().length).toBe(9);
  });

  /**
   * @description A warehouse is saved without what only a store has; the choices of the other forms are loaded again with the list.
   * @input A store and a warehouse submitted; refreshData().
   * @output The store as it is; the warehouse without the pickup and the hours; ShopWarehousesService.reload().
   */
  it('saves a warehouse without the data of a store', () => {
    const save = spyOn(BaseDataComponent.prototype, 'handleFormSubmitted');
    component.handleFormSubmitted({ name: 'Brno', type: 'store', pickup: '1' });
    component.handleFormSubmitted({ name: 'Hall', type: 'warehouse' });
    expect(save.calls.allArgs().map(([data]) => data)).toEqual([{ name: 'Brno', type: 'store', pickup: '1' }, { name: 'Hall', type: 'warehouse', pickup: '0', opening_hours: null, phone: null }]);
    const reload = spyOn(TestBed.inject(ShopWarehousesService), 'reload');
    component.refreshData();
    expect(reload).toHaveBeenCalledTimes(1);
  });

  /**
   * @description Accounts that can be limited to a place are offered in its form.
   * @input ngOnInit with the API answering one account.
   * @output The account among the options of `user_ids`.
   */
  it('offers the accounts', () => {
    (ctx.dataHandler as any).getInBackground = jasmine.createSpy().and.callFake((url: string) => of(url.endsWith('/users') ? [{ id: 4, name: 'Eva' }] : []));
    component.ngOnInit();
    expect(component.formFields.find(field => field.column_name === 'user_ids')!.options).toEqual([{ value: '4', label: 'Eva' }]);
  });
});
