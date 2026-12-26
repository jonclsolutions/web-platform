/**
 * @file manufacturers.component.spec.ts
 * @path src/app/apps/shop/admin/manufacturers/manufacturers.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ManufacturersComponent: configuration, the responsible person only outside the EU,
 *   the electronic address, toolbar by permission and view, reloading.
 * @dependencies src/testing/admin-test-helpers.ts
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync } from '@angular/core/testing';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';
import { ManufacturersComponent } from './manufacturers.component';

describe('ManufacturersComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ManufacturersComponent>;
  let component: ManufacturersComponent;
  const shown = () => component.shownFields.map(field => field.column_name);
  const IN_EU = ['name', 'address', 'contact', 'outside_eu', 'notes'];

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [ManufacturersComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(ManufacturersComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => fixture.destroy());

  /**
   * @description Texts and permissions of the page.
   * @input  component created
   * @output caption, permissions of the products, columns
   */
  it('builds the configuration', () => {
    expect(component.tableCaption).toBe('shop-manufacturers.table_header');
    expect(component.buttons.map(b => b.permission)).toEqual([undefined, 'shop-products-update', 'shop-products-delete']);
    expect(component.manufacturerColumns.map(c => c.key)).toEqual(['id', 'name', 'address', 'contact', 'outside_eu', 'products_count', 'created_by_label', 'updated_by_label']);
    expect(component.formFields.length).toBe(8);
  });

  /**
   * @description The responsible person is asked for only outside the EU.
   * @input  new; "outside" chosen and taken back; a stored manufacturer outside the EU
   * @output without / with / without / with the three fields
   */
  it('asks for the responsible person outside the EU', () => {
    component.handleCreateFormOpened();
    expect(shown()).toEqual(IN_EU);
    component.onFieldChanged({ columnName: 'name', value: '1' });
    expect(shown()).toEqual(IN_EU);
    component.onFieldChanged({ columnName: 'outside_eu', value: '1' });
    expect(shown().length).toBe(8);
    component.onFieldChanged({ columnName: 'outside_eu', value: '0' });
    expect(shown()).toEqual(IN_EU);
    component.handleEditFormOpened({ id: 1, outside_eu: true });
    expect(shown().length).toBe(8);
  });

  /**
   * @description Electronic address: an e-mail or a web page with https://.
   * @input  addresses
   * @output accepted / refused
   */
  it('checks the electronic address', () => {
    const pattern = new RegExp((component.formFields.find(f => f.column_name === 'contact') as any).pattern);
    expect(['info@firma.cz', 'https://firma.cz/kontakt'].every(v => pattern.test(v))).toBeTrue();
    expect(['firma.cz', 'info@firma', 'javascript:alert(1)'].some(v => pattern.test(v))).toBeFalse();
  });

  /**
   * @description Toolbar by permission and view.
   * @input  no permission; all; the trash with open filters
   * @output adding and the trash hidden; shown; adding and export hidden, other labels
   */
  it('builds the toolbar', () => {
    const toolbar = () => Object.fromEntries(component.toolbarButtons.map(b => [b.action, b]));
    ctx.permissions.granted = new Set();
    expect([toolbar()['handleCreateFormOpened'].showIf, toolbar()['toggleTable'].showIf]).toEqual([false, false]);
    ctx.permissions.granted = 'all';
    expect([toolbar()['handleCreateFormOpened'].showIf, toolbar()['exportActiveTable'].showIf]).toEqual([true, true]);
    component.showTrashTable = true;
    component.isFilterVisible = true;
    expect([toolbar()['handleCreateFormOpened'].showIf, toolbar()['exportActiveTable'].showIf]).toEqual([false, false]);
    expect([toolbar()['toggleTable'].label, toolbar()['toggleFilters'].label]).toEqual(['shop-manufacturers.toolbar_show_active', 'shop-manufacturers.toolbar_hide_filters']);
  });

  /**
   * @description The page renders, loads the list and reloads it with the filters.
   * @input  detectChanges(); refreshData() with a filter
   * @output header; shop/manufacturers with the filter
   */
  it('renders and reloads', fakeAsync(() => {
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('shop-manufacturers.table_header');
    component.filters = { name: 'Alfa' };
    component.refreshData();
    const args = ctx.genericTable.getPaginatedData.calls.mostRecent().args;
    expect([args[0], args[3]]).toEqual(['shop/manufacturers', jasmine.objectContaining({ name: 'Alfa' })]);
    discardPeriodicTasks();
  }));
});
