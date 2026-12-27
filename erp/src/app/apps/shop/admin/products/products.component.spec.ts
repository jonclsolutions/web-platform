/**
 * @file products.component.spec.ts
 * @path src/app/apps/shop/admin/products/products.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ProductsComponent and products.config.ts – the product catalogue:
 *   translated configuration, toolbar by permission, list rows with price / category / supplier,
 *   category and supplier lookups, trash, details / edit / variants / images modals (prices from
 *   nested or flat values), variant and image editing, chosen files, validation rules
 *   and the multipart payload sent when saving (POST, _method=PUT for edits).
 * @dependencies
 * - src/testing/admin-test-helpers.ts (all admin doubles), LoadingService (real, spied on),
 *   ResourceCacheService (real)
 */

import { ChangeDetectorRef } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, discardPeriodicTasks } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';

import { ProductsComponent } from './products.component';
import { ShopWarehousesService } from '../shared/shop-warehouses.service';
import { LoadingService } from '../../../../core/services/loading.service';
import { AdminTestContext, createAdminTestContext, paginated } from '../../../../../testing/admin-test-helpers';

describe('ProductsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ProductsComponent>;
  let component: ProductsComponent;

  const dh = () => ctx.dataHandler as any;
  const categories = [{ id: 1, name: 'Telefony', slug: 'telefony' }, { id: 2, name: 'Příslušenství', slug: 'prislusenstvi' }];
  const suppliers = [{ id: 7, name: 'ACME' }];
  /** Product as returned by GET shop/products/{id}. */
  const full = (): any => ({
    id: 5, name: 'Pixel', sku: 'PX', category_id: 1, category: { name: 'Telefony' }, supplier: { name: 'ACME' },
    prices: { price_eur_with_vat: 121, cost_price_eur: 80, vat_rate: 21 },
    images: [{ id: 30, image_path: 'a.jpg', alt_text: '', is_primary: true, sort_order: 0 }],
    variants: [
      { id: 40, variant_name: '128 GB', prices: { vat_rate: 10, price_eur_with_vat: 110, price_eur_without_vat: 100, cost_price_eur: 70 } },
      { id: 41, variant_name: '256 GB', vat_rate: 15, price_with_vat_eur: 115, price_without_vat_eur: 100 },
      { variant_name: 'new' }
    ]
  });
  const fileInput = (size: number, name = 'a.png') => {
    const f = new File(['x'], name, { type: 'image/png' });
    Object.defineProperty(f, 'size', { value: size });
    return { target: { files: [f], value: 'C:\\fake\\a.png' } };
  };
  const fd = () => dh().postQuietly.calls.mostRecent().args[1] as FormData;
  const valid = (): any => ({ name: 'Pixel', sku: 'PX', price_eur: 100, category_id: 1, is_active: true, variants: [], images: [] });

  beforeEach(async () => {
    ctx = createAdminTestContext();
    dh().getCollection.and.callFake((url: string) =>
      of(url.startsWith('shop/categories') ? categories : url.startsWith('shop/suppliers') ? suppliers : []));
    dh().getOne.and.callFake(() => of(full()));
    await TestBed.configureTestingModule({ imports: [ProductsComponent], providers: ctx.providers }).compileComponents();
    spyOn(TestBed.inject(LoadingService), 'show');
    spyOn(TestBed.inject(LoadingService), 'hide');
    fixture = TestBed.createComponent(ProductsComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => { fixture.destroy(); });

  describe('configuration and list', () => {
    /**
     * @description Parts the e-shop does not use are not in the form, the filter or the actions, and nothing is loaded for them.
     * @input suppliers, manufacturers and attributes off.
     * @output No supplier field / filter / column, no manufacturer filter, no variants button and tab; no request for them.
     */
    it('leaves out the switched-off parts', () => {
      ctx.auth.session.offPages = { shop: ['suppliers', 'manufacturers', 'attributes'] };
      fixture.destroy();
      dh().getCollection.calls.reset();
      fixture = TestBed.createComponent(ProductsComponent);
      component = fixture.componentInstance;
      fixture.detectChanges();
      expect(component.formFields.map(f => f.column_name)).not.toContain('supplier_id');
      expect(component.filterColumns.map(c => c.key)).not.toContain('supplier_id');
      expect(component.filterColumns.map(c => c.key)).not.toContain('manufacturer_id');
      expect(component.buttons.map(b => b.action)).not.toContain('custom_prod_var');
      expect(component.formTabs.find(tab => tab.value === 'variants')?.hidden).toBeTrue();
      expect(dh().getCollection.calls.allArgs().filter(([url]: string[]) => /suppliers|manufacturers|attributes/.test(url))).toEqual([]);
    });

    /**
     * @description The configuration is built from the 'shop-products' translations.
     * @input  component created
     * @output caption; row buttons details / edit / variants / images / extras / copy / delete with permissions; 10 form fields; filters incl. price range, low stock and sort-only columns
     */
    it('builds the configuration from translations', () => {
      expect(component.tableCaption).toBe('shop-products.table_header');
      expect(component.buttons.map(b => [b.action, b.permission])).toEqual([
        ['details', undefined], ['edit', 'shop-products-update'], ['custom_prod_var', 'shop-products-update'],
        ['custom_prod_img', 'shop-products-update'], ['custom_prod_extras', 'shop-products-update'], ['custom_prod_copy', 'shop-products-create'], ['delete', 'shop-products-delete']
      ]);
      expect(component.formFields.map(f => f.column_name)).toEqual(['name', 'sku', 'category_id', 'supplier_id', 'price_eur', 'cost_price_eur', 'stock_quantity', 'description', 'is_active', 'is_featured']);
      expect(component.filterColumns.map(c => c.key)).toEqual(['category_id', 'supplier_id', 'manufacturer_id', 'name', 'sku', 'price', 'stock_quantity',
        'is_active', 'is_featured', 'low_stock', 'id', 'price_eur', 'created_by_type', 'created_by_label', 'updated_by_type', 'updated_by_label']);
      expect(component.productColumns.map(c => c.key)).toEqual(['id', 'primary_image.url', 'name', 'sku', 'category_name', 'price_eur', 'stock_quantity', 'is_active', 'created_by_label', 'updated_by_label']);
      expect(component.trashProductColumns.length).toBeGreaterThan(0);
      expect(component.graphColumns.map(g => g.key)).toContain('category_name');
      expect(component.t('btn_edit')).toBe('shop-products.btn_edit');
    });

    /**
     * @description Toolbar buttons without permission get showIf false (rebuilt with the translations).
     * @input  granted []; translations$.next({})
     * @output create, import, reports and trash showIf false; filters and export unchanged
     */
    it('hides toolbar buttons without permission', () => {
      ctx.permissions.granted = new Set();
      ctx.i18n.translations$.next({});
      const t = Object.fromEntries(component.toolbarButtons.map(b => [b.action, b]));
      expect(['handleCreateFormOpened', 'openGraphBuilder', 'toggleTrash'].map(a => t[a].showIf)).toEqual([false, false, false]);
      expect(t['triggerImport']).toBeUndefined();
      expect(t['exportActiveTable'].showIf).toBeTrue();
      expect(t['toggleFilters'].showIf).toBeUndefined();
    });

    /**
     * @description The hint at the pieces says where the change belongs.
     * @input  One warehouse; two of them; an account that works only in the second one.
     * @output The common hint; the one about the main warehouse; the name of the place.
     */
    it('says where changed pieces belong', () => {
      expect(component.stockHint).toBe('shop-products.hint_stock_change');
      const places = [{ id: 1, name: 'Main', type: 'warehouse', is_main: true, address: null, pickup: false }, { id: 2, name: 'Brno', type: 'store', is_main: false, address: null, pickup: true }];
      const show = (mine?: boolean) => (TestBed.inject(ShopWarehousesService) as any).loadedPlaces.next(places.map(place => ({ ...place, mine: place.id === 2 || mine })));
      show(true);
      expect(component.stockHint).toBe('shop-products.hint_stock_places');
      show(false);
      ctx.i18n.getValue.and.returnValue('In {place}');
      expect(component.stockHint).toBe('In Brno');
    });

    /**
     * @description Loaded rows get price, category and supplier columns from the nested API data.
     * @input  ngOnInit(); API page [{ prices: { price_eur_with_vat: 99 }, category: { name: 'Telefony' }, supplier: { name: 'ACME' } }, { }]
     * @output data[0] price_eur 99, category_name 'Telefony', supplier_name 'ACME'; data[1] 0, '-', '-'
     */
    it('maps the list rows', fakeAsync(() => {
      ctx.genericTable.getPaginatedData.and.returnValue(of(paginated<any>([
        { id: 1, prices: { price_eur_with_vat: 99 }, category: { name: 'Telefony' }, supplier: { name: 'ACME' } }, { id: 2 }
      ])));
      component.ngOnInit();
      expect(ctx.genericTable.getPaginatedData.calls.first().args[0]).toBe('shop/products');
      expect(component.data.map((r: any) => [r.price_eur, r.category_name, r.supplier_name])).toEqual([[99, 'Telefony', 'ACME'], [0, '-', '-']]);
      discardPeriodicTasks();
    }));

    /**
     * @description Categories and suppliers are loaded once and fill the form and filter selects; failures are logged.
     * @input  ngOnInit(); then a second init with failing lookups
     * @output category_id / supplier_id options in form and filters; console.error on failure
     */
    it('loads category and supplier options', fakeAsync(() => {
      component.ngOnInit();
      expect(dh().getCollection).toHaveBeenCalledWith('shop/categories?no_pagination=true');
      expect(dh().getCollection).toHaveBeenCalledWith('shop/suppliers?no_pagination=true');
      const opts = (list: any[], key: string, prop: string) => list.find(x => x[prop] === key).options;
      expect(opts(component.formFields, 'category_id', 'column_name')).toEqual([{ value: 1, label: 'Telefony' }, { value: 2, label: 'Příslušenství' }]);
      expect(opts(component.formFields, 'supplier_id', 'column_name')).toEqual([{ value: 7, label: 'ACME' }]);
      expect(opts(component.filterColumns, 'category_id', 'key').length).toBe(2);
      expect(opts(component.filterColumns, 'supplier_id', 'key').length).toBe(1);
      discardPeriodicTasks();
    }));

    /**
     * @description Failing lookups are only logged.
     * @input  categories, suppliers, manufacturers and attributes requests fail
     * @output console.error called four times; options empty
     */
    it('logs failing lookups', fakeAsync(() => {
      dh().getCollection.and.returnValue(throwError(() => new Error('x')));
      const err = spyOn(console, 'error');
      component.ngOnInit();
      expect(err).toHaveBeenCalledTimes(4);
      expect(component.categories).toEqual([]);
      discardPeriodicTasks();
    }));

    /**
     * @description Toolbar actions; nothing runs while a product is being loaded.
     * @input  handleToolbarAction(each action) with an activeTable spy; then while processing
     * @output toggleFilters opens the filter panel; create opens the form; trash, report, export run; no import (finding #25); ignored while processing
     */
    it('dispatches the toolbar actions', () => {
      const table = jasmine.createSpyObj('TableBuilderComponent', ['exportToCSV', 'importData']);
      component.activeTable = table;
      component.handleToolbarAction('toggleFilters');
      expect(component.showFiltersPanel).toBeTrue();
      const trash = spyOn(component, 'toggleTrash');
      ['handleCreateFormOpened', 'toggleTrash', 'openGraphBuilder', 'exportActiveTable', 'triggerImport', 'unknown'].forEach(a => component.handleToolbarAction(a));
      expect(component.showProductForm).toBeTrue();
      expect(trash).toHaveBeenCalled();
      expect(component.showGraphBuilder).toBeTrue();
      expect(table.exportToCSV).toHaveBeenCalled();
      expect(table.importData).not.toHaveBeenCalled();
      (component as any).isProcessing = true;
      component.handleToolbarAction('toggleFilters');
      expect(component.showFiltersPanel).toBeTrue();
    });

    /**
     * @description Export without a table is logged; import without a table does nothing.
     * @input  no activeTable; exportActiveTable(); handleToolbarAction('triggerImport')
     * @output console.error('Active table not found for export.'); no exception
     */
    it('handles export and import without a table', () => {
      const err = spyOn(console, 'error');
      component.activeTable = undefined as any;
      component.exportActiveTable();
      expect(err).toHaveBeenCalledWith('Active table not found for export.');
      expect(() => component.handleToolbarAction('triggerImport')).not.toThrow();
    });

    /**
     * @description The trash view reloads with only_trashed; back to active reloads normally; clearing resets to id desc.
     * @input  toggleTrash() twice; clearFilters()
     * @output reload with only_trashed 'true'; then normal reload; filters { sort_by: 'id', sort_direction: 'desc' }
     */
    it('switches the trash view and clears filters', () => {
      component.ngDoCheck(); // the first check of Angular remembers the defaults of the page
      component.toggleTrash();
      expect(component.showTrashTable).toBeTrue();
      expect(ctx.genericTable.getPaginatedData.calls.allArgs().some(a => a[3]?.['only_trashed'] === 'true')).toBeTrue();
      component.toggleTrash();
      expect(component.showTrashTable).toBeFalse();
      component.filters = { search: 'x' };
      component.clearFilters();
      expect(component.filters).toEqual({ sort_by: 'id', sort_direction: 'desc' });
    });
  });

  describe('details, edit, variants and images modals', () => {
    /**
     * @description Details are loaded and prices of the product and its variants are normalized.
     * @input  handleViewDetails({ id: 5 }) – variant 40 nested prices, 41 flat values, 3rd without prices
     * @output price_eur 121, cost 80, category 'Telefony', supplier 'ACME'; variants vat 10 / 15 / 21, price 110 / 115 / 0, without VAT 100 / 100 / 0; modal open
     */
    it('shows the details with normalized prices', () => {
      component.handleViewDetails({ id: 5 });
      const p = component.selectedProductForDetail;
      expect([p.price_eur, p.cost_price_eur, p.category_name, p.supplier_name]).toEqual([121, 80, 'Telefony', 'ACME']);
      expect(p.variants.map((v: any) => [v.vat_rate, v.price_with_vat_eur, v.price_without_vat_eur])).toEqual([[10, 110, 100], [15, 115, 100], [21, 0, 0]]);
      expect(component.showDetailsModal).toBeTrue();
      component.closeDetailsModal();
      expect(component.selectedProductForDetail).toBeNull();
    });

    /**
     * @description Who may only see the products is not offered to edit the opened one.
     * @input  the detail with all permissions; with `shop-products-view` only
     * @output the edit button; only Close
     */
    it('offers the editing only to who may edit', fakeAsync(() => {
      const buttons = (granted: 'all' | string[]) => {
        ctx.permissions.granted = granted === 'all' ? 'all' : new Set(granted);
        component.handleViewDetails({ id: 5 });
        fixture.debugElement.injector.get(ChangeDetectorRef).markForCheck();
        fixture.detectChanges();
        const found = Array.from<HTMLElement>(fixture.nativeElement.querySelectorAll('.am-footer .am-btn')).map(button => button.textContent!.trim());
        component.closeDetailsModal();
        return found;
      };
      expect(buttons('all')).toEqual(['shared.close', 'shop-products.btn_edit_label']);
      expect(buttons(['shop-products-view'])).toEqual(['shared.close']);
      discardPeriodicTasks();
    }));

    /**
     * @description A product without prices, category, supplier and variants shows defaults; guards stop double loading.
     * @input  getOne returns { id: 6 }; handleViewDetails({ id: 6 }); then without id and while processing
     * @output 0 / 0 / '-' / '-'; getOne called once
     */
    it('shows defaults for missing details and guards the load', () => {
      dh().getOne.and.returnValue(of({ id: 6 }));
      component.handleViewDetails({ id: 6 });
      const p = component.selectedProductForDetail;
      expect([p.price_eur, p.cost_price_eur, p.category_name, p.supplier_name, p.variants]).toEqual([0, 0, '-', '-', undefined]);
      component.handleViewDetails({});
      (component as any).isProcessing = true;
      component.handleViewDetails({ id: 6 });
      expect(dh().getOne).toHaveBeenCalledTimes(1);
    });

    /**
     * @description The edit form loads the full product with normalized variant prices incl. cost.
     * @input  openEditProductForm({ id: 5 }, click); then a product without variants / prices; guards
     * @output stopPropagation; editingProduct variants cost 70 / 0 / 0; form open; defaults 0; no load without id or while processing
     */
    it('opens the edit form', () => {
      const event = jasmine.createSpyObj('Event', ['stopPropagation']);
      component.openEditProductForm({ id: 5 } as any, event);
      expect(event.stopPropagation).toHaveBeenCalled();
      expect(component.editingProduct.price_eur).toBe(121);
      expect(component.editingProduct.variants.map((v: any) => [v.vat_rate, v.price_with_vat_eur, v.price_without_vat_eur, v.cost_price_eur])).toEqual([[10, 110, 100, 70], [15, 115, 100, 0], [21, 0, 0, 0]]);
      expect(component.showProductForm).toBeTrue();
      dh().getOne.and.returnValue(of({ id: 6, categories: [categories[1]] }));
      component.openEditProductForm({ id: 6 } as any);
      expect(component.selectedFormCategories).toEqual([categories[1]] as any);
      expect([component.editingProduct.price_eur, component.editingProduct.cost_price_eur]).toEqual([0, 0]);
      component.openEditProductForm({} as any);
      (component as any).isProcessing = true;
      component.openEditProductForm({ id: 6 } as any);
      expect(dh().getOne).toHaveBeenCalledTimes(2);
    });

    /**
     * @description Variants and images are parts of the same form; the row actions open it on them, switching keeps what was entered.
     * @input  openVariantsModal(5, click), openImagesModal(5); a new name and the basic part; failing and running loads
     * @output the form on the part, tabs with the numbers; the name kept; the guard released; no second load
     */
    it('opens the form on its variants and images', () => {
      const event = jasmine.createSpyObj('Event', ['stopPropagation']);
      component.openVariantsModal({ id: 5 } as any, event);
      expect(event.stopPropagation).toHaveBeenCalled();
      expect([component.showProductForm, component.formTab]).toEqual([true, 'variants']);
      expect(component.editingProduct.variants.map((v: any) => v.vat_rate)).toEqual([10, 15, 21]);
      expect(component.formTabs.filter(tab => !tab.hidden).map(tab => tab.value)).toEqual(['basic', 'variants', 'images']);
      expect(component.formTabs[1].count).toBe(3);
      component.editingProduct.name = 'New';
      component.showTab('basic');
      expect([component.formTab, component.editingProduct.name]).toEqual(['basic', 'New']);
      component.openImagesModal({ id: 5 } as any);
      expect(component.formTab).toBe('images');
      spyOn(console, 'error');
      dh().getOne.and.returnValue(throwError(() => new Error('x')));
      component.openVariantsModal({ id: 6 } as any);
      expect((component as any).isProcessing).toBeFalse();
      (component as any).isProcessing = true;
      dh().getOne.calls.reset();
      component.openVariantsModal({ id: 6 } as any);
      expect(dh().getOne).not.toHaveBeenCalled();
    });

    /**
     * @description The translations are a part of the form when the shop has another language; the tab says what is missing and the texts go with the
     *   product and its variants.
     * @input  English; a product with a name and a description, a variant "Red" in English; saved
     * @output the tab, 1 missing text; translations[name][en] and variants[0][translations][variant_name][en] sent
     */
    it('translates the product and its variants', () => {
      component.languages = [{ code: 'en', name: 'English' }];
      component.translationLang = 'en';
      component.editingProduct = component['editable']({
        id: 5, name: 'Hrnek', sku: 'H', description: 'Velký', category_id: 1, prices: { vat_rate: 21, price_eur_with_vat: 121 }, translations: { name: { en: 'Mug' } }, images: [],
        variants: [{ id: 1, variant_name: 'Červený', sku_variant: 'H-1', prices: { vat_rate: 21, price_eur_with_vat: 121 }, translations: { variant_name: { en: 'Red' } } }],
      });
      expect(component.formTabs.filter(tab => !tab.hidden).map(tab => tab.value)).toContain('translations');
      expect(component.languageTabs.map(tab => [tab.label, tab.count])).toEqual([['English', 1]]);
      expect(component.variantFields(component.editingProduct.variants[0])[0].source).toBe('Červený');
      component.selectedFormCategories = [{ id: 1 }] as any;
      dh().postQuietly.and.returnValue(of({}));
      component.saveProduct();
      const sent = dh().postQuietly.calls.mostRecent().args[1] as FormData;
      expect([sent.get('translations[name][en]'), sent.get('variants[0][translations][variant_name][en]')]).toEqual(['Mug', 'Red']);
    });

    /**
     * @description A deleted variant is restored at once and joins the edited ones; the rest of the form stays.
     * @input  product 5 with one deleted variant; the API answers with it; then an error
     * @output POST of the restore; the variant with its price in the form, not among the deleted; still one when it fails
     */
    it('restores a deleted variant', () => {
      component.editingProduct = { id: 5, name: 'Edited', variants: [], deleted_variants: [{ id: 9, variant_name: 'S' }] };
      dh().post.and.returnValue(of({ id: 9, variant_name: 'S', stock_quantity: 2, prices: { vat_rate: '12.00', price_eur_with_vat: 60 } }));
      component.restoreVariant({ id: 9 });
      expect(dh().post).toHaveBeenCalledWith('shop/products/5/variants/9/restore', {});
      expect(component.editingProduct.variants[0]).toEqual(jasmine.objectContaining({ id: 9, vat_rate: 12, price_with_vat_eur: 60, stock_loaded: 2 }));
      expect([component.editingProduct.deleted_variants, component.editingProduct.name]).toEqual([[], 'Edited']);
      spyOn(console, 'error');
      dh().post.and.returnValue(throwError(() => new Error('x')));
      component.editingProduct.deleted_variants = [{ id: 10 }];
      component.restoreVariant({ id: 10 });
      expect(component.editingProduct.deleted_variants.length).toBe(1);
    });

    /**
     * @description Restored goods whose EAN other goods have got meanwhile come back without it, and the page says so.
     * @input  a variant and a product restored without a code; a product without a conflict
     * @output the warning with the codes; the list loaded again; no warning
     */
    it('tells about a code taken by other goods', () => {
      component.editingProduct = { id: 5, name: 'X', variants: [], deleted_variants: [{ id: 9 }] };
      dh().post.and.returnValue(of({ id: 9, variant_name: 'S', stock_quantity: 0, prices: null, ean_removed: ['4006381333931'] }));
      component.restoreVariant({ id: 9 });
      expect(ctx.alert.open).toHaveBeenCalledWith('shop-products.ean_removed_title', 'shop-products.ean_removed_message', 'warning');
      ctx.alert.open.calls.reset();
      const refresh = spyOn(component, 'refreshData');
      component.productRestored({ id: 1, ean_removed: ['1', '2'] });
      component.productRestored({ id: 1, ean_removed: [] });
      expect([ctx.alert.open.calls.count(), refresh.calls.count()]).toEqual([1, 2]);
    });
  });

  describe('variants and images editing', () => {
    /**
     * @description Variants are added with defaults; saved variants are marked for deletion, new ones removed.
     * @input  no product → addVariant(); product without variants → addVariant(); delete saved (id 40) and new variant; cancelled delete
     * @output nothing without product; variant with vat 21 added; id 40 _delete true; new removed; cancel keeps it; confirm text with the name
     */
    it('adds and deletes variants', async () => {
      component.addVariant();
      expect(component.editingProduct).toBeNull();
      await component.deleteVariant(0);
      component.editingProduct = { name: 'X' };
      component.addVariant();
      expect(component.editingProduct.variants[0]).toEqual(jasmine.objectContaining({ vat_rate: 21, stock_quantity: 0, images: [] }));
      ctx.i18n.getValue.and.callFake((p: string) => (p === 'shop-products.confirm_delete_variant_message' ? 'Smazat {name}?' : p));
      component.editingProduct.variants = [{ id: 41, variant_name: 'L', stock_quantity: 3 }];
      await component.deleteVariant(0);
      expect(ctx.confirm.open.calls.mostRecent().args[1]).toBe('Smazat L?\nshop-products.confirm_delete_variant_pieces');
      component.editingProduct.variants = [{ id: 40, variant_name: '128 GB' }, { variant_name: '' }];
      await component.deleteVariant(0);
      expect(ctx.confirm.open).toHaveBeenCalledWith('shop-products.confirm_delete_variant_title', 'Smazat 128 GB?');
      expect(component.editingProduct.variants[0]._delete).toBeTrue();
      await component.deleteVariant(1);
      expect(ctx.confirm.open).toHaveBeenCalledWith('shop-products.confirm_delete_variant_title', 'Smazat ?');
      expect(component.editingProduct.variants.length).toBe(1);
      ctx.confirm.open.and.returnValue(Promise.resolve(false));
      component.editingProduct.variants.push({ variant_name: 'keep' });
      await component.deleteVariant(1);
      expect(component.editingProduct.variants.length).toBe(2);
    });

    /**
     * @description Variant images are edited on a copy and written back with the variant id.
     * @input  variant 40 with one image; editVariantImages(0, click); add image; delete saved and new image; saveVariantImages()
     * @output copy (not the same array); new image sort_order 1; saved image _delete; new one removed; written back with variant_id 40; editing closed
     */
    it('edits the images of a variant', () => {
      component.editingProduct = { variants: [{ id: 40, variant_name: 'A', images: [{ id: 1, image_path: 'v.jpg' }] }, { variant_name: 'B' }] };
      const event = jasmine.createSpyObj('Event', ['stopPropagation']);
      component.editVariantImages(0, event);
      expect(component.currentEditingVariant.id).toBe(40);
      expect(component.editingVariantImages).not.toBe(component.editingProduct.variants[0].images);
      component.addVariantImage();
      expect(component.editingVariantImages[1].sort_order).toBe(1);
      component.deleteVariantImage(1);
      component.deleteVariantImage(0);
      expect(component.editingVariantImages).toEqual([jasmine.objectContaining({ id: 1, _delete: true })]);
      component.saveVariantImages();
      expect(component.editingProduct.variants[0].images[0].variant_id).toBe(40);
      expect(component.editingVariantIdx).toBeNull();
      component.editVariantImages(1);
      expect(component.editingVariantImages).toEqual([]);
      component.editVariantImages(9);
      expect(component.editingVariantImages).toEqual([]);
      component.saveVariantImages();
      expect(component.editingVariantIdx).toBe(9);
    });

    /**
     * @description currentEditingVariant is null without an index or without variants; saving without an index does nothing.
     * @input  editingVariantIdx null; product without variants
     * @output null both times
     */
    it('has no current variant without index or variants', () => {
      expect(component.currentEditingVariant).toBeNull();
      component.editingProduct = {};
      component.editingVariantIdx = 0;
      expect(component.currentEditingVariant).toBeNull();
      component.editingVariantIdx = null;
      component.saveVariantImages();
      expect(component.editingVariantIdx).toBeNull();
    });

    /**
     * @description Changing VAT or price recomputes the price without VAT (2 decimals); without a VAT rate nothing changes.
     * @input  { vat_rate: 21, price_with_vat_eur: 121 }; price 0; vat_rate null
     * @output 100; 0; unchanged
     */
    it('recomputes variant prices without VAT', () => {
      const v: any = { vat_rate: 21, price_with_vat_eur: 121 };
      component.onVATRateChange(v);
      expect(v.price_without_vat_eur).toBe(100);
      v.price_with_vat_eur = 0;
      component.onPriceWithVATChange(v);
      expect(v.price_without_vat_eur).toBe(0);
      const none: any = { vat_rate: null, price_without_vat_eur: 5 };
      component.onVATRateChange(none);
      expect(none.price_without_vat_eur).toBe(5);
    });

    /**
     * @description Product images: first image is primary; saved images are marked for deletion, new removed; order renumbered; one primary.
     * @input  no product; product without images → addImage() twice; deleteImage(0) for saved / new; setPrimaryImage(1); cancelled delete
     * @output nothing without product; first primary, second not; saved marked _delete; new removed and sort orders renumbered; only index 1 primary
     */
    it('adds, deletes and orders product images', async () => {
      component.addImage();
      component.setPrimaryImage(0);
      component.editingProduct = {};
      component.addImage();
      component.addImage();
      expect(component.editingProduct.images.map((i: any) => i.is_primary)).toEqual([true, false]);
      component.editingProduct.images = [
        { id: 1, image_path: 'a', is_primary: true, sort_order: 0 }, { image_path: 'b', sort_order: 1 },
        { image_path: 'c', sort_order: 2 }, { id: 9, variant_id: 40, image_path: 'v', sort_order: 7 }
      ];
      await component.deleteImage(0);
      expect(component.editingProduct.images[0]._delete).toBeTrue();
      await component.deleteImage(1);
      expect(component.editingProduct.images.map((i: any) => i.sort_order)).toEqual([0, 1, 7]);
      component.setPrimaryImage(1);
      expect(component.editingProduct.images.map((i: any) => i.is_primary)).toEqual([false, true, false]);
      ctx.confirm.open.and.returnValue(Promise.resolve(false));
      await component.deleteImage(1);
      expect(component.editingProduct.images.length).toBe(3);
      component.editingProduct = {};
      ctx.confirm.open.and.returnValue(Promise.resolve(true));
      await component.deleteImage(0);
      expect(component.editingProduct.images).toBeUndefined();
    });

    /**
     * @description A chosen image gets into its row with a preview, a refused one changes nothing; the inputs offer only the types the API takes.
     * @input  a GIF; 1 KB for an image of the product and of a variant; empty selection; 1 KB without a row
     * @output a warning; name and data URL in the rows; nothing; imageAccept 'image/jpeg,image/png,image/webp'
     */
    it('puts the chosen image files into their rows', async () => {
      expect(component.imageAccept).toBe('image/jpeg,image/png,image/webp');
      component.editingProduct = { images: [{ image_path: '' }] };
      component.editingVariantImages = [{ image_path: '', alt_text: '', is_primary: false, sort_order: 0 }];
      const [image, variantImage] = [component.editingProduct.images[0], component.editingVariantImages[0]];
      await component.onFileSelected({ target: { files: [new File(['x'], 'a.gif', { type: 'image/gif' })], value: 'x' } }, 0);
      expect(ctx.alert.open).toHaveBeenCalledWith('image-files.type_title', 'image-files.type_message', 'warning');
      await component.onFileSelected({ target: { files: [] } }, 0);
      expect(image.image_path).toBe('');
      await component.onFileSelected(fileInput(1024), 0);
      await component.onVariantImageFileSelected(fileInput(1024, 'v.png'), 0);
      expect([image.image_path, variantImage.image_path]).toEqual(['a.png', 'v.png']);
      await new Promise(r => setTimeout(r, 50));
      expect(image.url).toMatch(/^data:/);
      expect(variantImage.url).toMatch(/^data:/);
      await expectAsync(component.onVariantImageFileSelected(fileInput(1024), 5)).toBeResolved();
      component.editingProduct = {};
      await expectAsync(component.onFileSelected(fileInput(1024), 0)).toBeResolved();
    });

    /**
     * @description A new image of a variant stays a file when the images of the variant are opened again before the product is saved.
     * @input  a variant with a chosen file; editVariantImages twice with a save between
     * @output the same File
     */
    it('keeps a new image of a variant', () => {
      const file = new File(['x'], 'v.png', { type: 'image/png' });
      component.editingProduct = { variants: [{ variant_name: 'A', images: [{ image_path: 'v.png', file }] }] };
      component.editVariantImages(0);
      component.saveVariantImages();
      component.editVariantImages(0);
      expect(component.editingVariantImages[0].file).toBe(file);
    });
  });

  describe('validation', () => {
    /**
     * @description The product needs a name; the part of the form with the problem is shown.
     * @input  no product; name '  ' on the images
     * @output false; warning 'shop-products.validation_name_required' and the basic part
     */
    it('requires a name', () => {
      expect(component.validateProduct()).toBeFalse();
      component.editingProduct = { name: '  ' };
      component.formTab = 'images';
      expect(component.validateProduct()).toBeFalse();
      expect(ctx.alert.open).toHaveBeenCalledWith('shop-products.validation_title', 'shop-products.validation_name_required', 'warning');
      expect(component.formTab).toBe('basic');
    });

    /**
     * @description In the product form: a price without variants, valid variants otherwise, a SKU and no invalid category.
     * @input  no price; variant without name; variant price -1; valid variant; no SKU; category -1; valid product
     * @output warnings validation_price_required, validation_variant_name_required, validation_variant_price_required, validation_sku_required, validation_category_invalid; true at the end
     */
    it('validates the product form', () => {
      const check = (p: any) => { component.editingProduct = p; return component.validateProduct(); };
      expect(check({ name: 'X', price_eur: 0 })).toBeFalse();
      expect(ctx.alert.open.calls.mostRecent().args[1]).toBe('shop-products.validation_price_required');
      expect(check({ name: 'X', variants: [{ variant_name: '' }] })).toBeFalse();
      expect(ctx.alert.open.calls.mostRecent().args[1]).toBe('shop-products.validation_variant_name_required');
      expect(check({ name: 'X', variants: [{ variant_name: 'A', price_with_vat_eur: -1 }] })).toBeFalse();
      expect(ctx.alert.open.calls.mostRecent().args[1]).toBe('shop-products.validation_variant_price_required');
      expect(component.formTab).toBe('variants');
      expect(check({ name: 'X', variants: [{ variant_name: 'A', prices: { price_eur_with_vat: 5 } }, { variant_name: '', _delete: true }] })).toBeFalse();
      expect(ctx.alert.open.calls.mostRecent().args[1]).toBe('shop-products.validation_sku_required');
      expect(check({ ...valid(), category_id: -1 })).toBeFalse();
      expect(ctx.alert.open.calls.mostRecent().args[1]).toBe('shop-products.validation_category_invalid');
      expect(check(valid())).toBeTrue();
      expect(check({ ...valid(), category_id: null, is_active: false })).toBeTrue();
    });
  });

  /**
   * @description A sale: lower than the regular price, its days in order; the note says what the customer sees; the days of a variant are the
   *   ones of the product; empty fields end the sale.
   * @input  prices 100 with a sale 80 (lowest 100), 95 (lowest 90), without a lowest price; a changed price; wrong price and days; saved.
   * @output 20 % from 100, not announced ×2, '' ; warnings; sale fields and days in the saved data.
   */
  it('enters a sale', () => {
    ctx.i18n.getValue.and.callFake((key: string) => key === 'shop-products.sale_shown' ? '{percent} % from {price}' : key);
    const row = (sale: number, lowest?: number) => ({ prices: { vat_rate: 21, price_eur_with_vat: 100, sale_price_eur: sale, sale_reference: lowest ? { EUR: lowest } : {} } }) as any;
    expect(component.saleNote(row(80, 100))).toContain('20 % from 100');
    expect(component.saleNote(row(95, 90))).toBe('shop-products.sale_not_lower');
    expect(component.saleNote(row(95))).toBe('shop-products.sale_no_reference');
    expect(component.saleNote({ ...row(80, 100), sale_price_eur: 70 })).toBe('');

    const edited = (component as any).editable({ id: 1, ...valid(), prices: { vat_rate: 21, price_eur_with_vat: 100 },
      variants: [{ id: 2, variant_name: 'Red', prices: { vat_rate: 21, price_eur_with_vat: 50, sale_price_eur: 40, sale_from: '2027-02-01', sale_to: null } }] });
    expect([edited.sale_from, edited.sale_to, edited.sale_price_eur, edited.variants[0].sale_price_eur]).toEqual(['2027-02-01', '', null, 40]);
    const refused = (change: any) => { component.editingProduct = { ...edited, ...change }; expect(component.validateProduct()).toBeFalse(); return ctx.alert.open.calls.mostRecent().args[1]; };
    expect(refused({ sale_price_eur: 100 })).toBe('shop-products.error_sale_price');
    expect(refused({ sale_currency_prices: { CZK: 5 } })).toBe('shop-products.error_sale_price');
    expect(refused({ variants: [{ ...edited.variants[0], sale_price_eur: 60 }] })).toBe('shop-products.error_sale_price');
    expect(refused({ sale_to: '2027-01-01' })).toBe('shop-products.error_sale_days');

    component.editingProduct = { ...edited, sale_price_eur: 90 };
    (ctx.dataHandler as any).postQuietly.and.returnValue(of({}));
    component.saveProduct();
    const sent = (ctx.dataHandler as any).postQuietly.calls.mostRecent().args[1] as FormData;
    expect(['prices[sale_price_eur]', 'prices[sale_from]', 'prices[sale_to]', 'variants[0][prices][sale_price_eur]'].map(key => sent.get(key))).toEqual(['90', '2027-02-01', '', '40']);
  });

  /**
   * @description A variant with another price in euro but none in a shown currency costs as much there as the product: the form says so and asks
   *   before it is saved.
   * @input  product 10 EUR / 250 CZK, variants 50 EUR (none, own CZK) and 10 EUR; the save refused, then confirmed
   * @output the note only at the first variant; nothing sent; sent
   */
  it('asks before a variant borrows the price of the product', async () => {
    const variant = (price: number, prices = {}) => ({ variant_name: 'V' + price, price_with_vat_eur: price, currency_prices: prices, values: {} });
    component.currencies = ['CZK'];
    component.editingProduct = { ...valid(), price_eur: 10, currency_prices: { CZK: 250 }, variants: [variant(50), variant(50, { CZK: 1250 }), variant(10)] };
    expect(component.editingProduct.variants.map((v: any) => !!component.borrowedPrices(v))).toEqual([true, false, false]);
    (ctx.dataHandler as any).postQuietly.and.returnValue(of({}));
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    component.saveProduct();
    await fixture.whenStable();
    expect((ctx.dataHandler as any).postQuietly).not.toHaveBeenCalled();
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    component.saveProduct();
    await fixture.whenStable();
    expect((ctx.dataHandler as any).postQuietly).toHaveBeenCalledTimes(1);
  });

  /**
   * @description A stored product that gets its first variants divides its pieces: the first variant takes them, the form says how many are left,
   *   the orders go to the chosen variant and pieces nobody has taken are written off only after a question.
   * @input  product 5 with 7 pieces; two variants added, the first lowered to 4; the API refuses with 3 pieces left, then the user agrees
   * @output 7 and 0 pieces; 3 left; orders_variant 1 without a consent; the same with split_confirmed; a new product divides nothing
   */
  it('divides the pieces among the first variants', async () => {
    component.editingProduct = { ...valid(), id: 5, stock_quantity: 7, variants: [], waiting_pieces: 2 };
    component.addVariant();
    component.addVariant();
    const [small, large] = component.editingProduct.variants;
    expect([small.stock_quantity, large.stock_quantity, component.piecesLeft]).toEqual([7, 0, 0]);
    Object.assign(small, { variant_name: 'S', price_with_vat_eur: 10, stock_quantity: 4 });
    Object.assign(large, { variant_name: 'L', price_with_vat_eur: 10 });
    component.editingProduct.orders_variant = large;
    expect(component.piecesLeft).toBe(3);
    const post = (ctx.dataHandler as any).postQuietly;
    post.and.returnValues(throwError(() => ({ error: { error_code: 'SHOP_STOCK_SPLIT', pieces: 3 } })), of({}));
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    component.saveProduct();
    await fixture.whenStable();
    const sent = post.calls.allArgs().map((args: any[]) => [args[1].get('orders_variant'), args[1].get('split_confirmed')]);
    expect(sent).toEqual([['1', null], ['1', '1']]);
    component.editingProduct = { ...valid(), stock_quantity: 7, variants: [] };
    expect(component.isSplit).toBeFalse();
  });

  describe('saving', () => {
    /**
     * @description An active product needs a category; an invalid product is not sent.
     * @input  saveProduct() without product; invalid product; active product without category
     * @output post not called; warning 'shop-products.validation_active_needs_category'
     */
    it('does not save invalid or uncategorized active products', () => {
      component.saveProduct();
      component.editingProduct = { name: '' };
      component.saveProduct();
      component.editingProduct = { ...valid(), category_id: 0 };
      component.saveProduct();
      expect(ctx.alert.open).toHaveBeenCalledWith('shop-products.validation_title', 'shop-products.validation_active_needs_category', 'warning');
      expect(dh().postQuietly).not.toHaveBeenCalled();
    });

    /**
     * @description A new product is sent as multipart FormData with computed prices and a generated slug.
     * @input  { name: 'Nový Telefon 5G', sku: 'NT', price_eur: 121, category_id: 1, supplier_id: 7, inactive, featured, image with file }
     * @output post('shop/products', fd); an empty slug (the API makes it); prices 21 / 121; is_active '0'; is_featured '1'; supplier '7'; category_ids ''; image file; no _method; modals closed; reload
     */
    it('creates a product as multipart FormData', () => {
      const file = new File(['x'], 'a.jpg');
      component.showProductForm = true;
      component.editingProduct = {
        name: 'Nový Telefon 5G', sku: 'NT', price_eur: 121, category_id: 1, supplier_id: 7, is_active: false, is_featured: true,
        images: [{ image_path: 'a.jpg', file, is_primary: true }], variants: []
      };
      component.saveProduct();
      const [url, body] = dh().postQuietly.calls.mostRecent().args;
      expect(url).toBe('shop/products');
      expect(body.get('slug')).toBe('');
      expect([body.get('prices[vat_rate]'), body.get('prices[price_eur_with_vat]'), body.get('prices[price_eur_without_vat]'), body.get('prices[cost_price_eur]')]).toEqual(['21', '121', null, '0']);
      expect([body.get('is_active'), body.get('is_featured'), body.get('supplier_id'), body.get('category_id'), body.get('category_ids')]).toEqual(['0', '1', '7', '1', '']);
      expect(body.get('images[0][file]')).toEqual(jasmine.any(File));
      expect([body.get('images[0][alt_text]'), body.get('images[0][sort_order]'), body.get('images[0][is_primary]')]).toEqual(['', '0', '1']);
      expect(body.get('_method')).toBeNull();
      expect(component.showProductForm).toBeFalse();
      expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'shop-products.product_saved_message', 'success');
    });

    /**
     * @description Attributes of a product: chosen from its variants, at most three, taken away only after a question; new variants get the price.
     * @input  a loaded product with a black M variant; Střih and Délka ticked; Barva unticked: no, yes; two new variants; a new attribute; the list missing
     * @output [1, 2]; three; still there, then gone with the values; names, values and prices; offered and chosen; the values are not sent
     */
    it('works with the attributes', async () => {
      component.attributes = [1, 2, 3, 4].map(id => ({ id, name: `A${id}`, values: [{ id: id * 10, name: `V${id}` }] }));
      component.editingProduct = (component as any).editable({ id: 5, name: 'P', prices: { price_eur_with_vat: 121 }, variants: [{ id: 1, variant_name: 'V', options: [{ attribute_id: 1, value_id: 10 }, { attribute_id: 2, value_id: 20 }] }] });
      const product = component.editingProduct;
      expect([product.attribute_ids, product.variants[0].values]).toEqual([[1, 2], { 1: 10, 2: 20 }]);
      await component.toggleAttribute(3);
      await component.toggleAttribute(4);
      expect(component.productAttributes.map(attribute => attribute.id)).toEqual([1, 2, 3]);
      ctx.confirm.open.and.returnValue(Promise.resolve(false));
      await component.toggleAttribute(1);
      expect(product.attribute_ids).toEqual([1, 2, 3]);
      ctx.confirm.open.and.returnValue(Promise.resolve(true));
      await component.toggleAttribute(1);
      expect([product.attribute_ids, product.variants[0].values]).toEqual([[2, 3], { 2: 20 }]);
      component.createVariants([{ name: 'V2 - V3', values: { 2: 20, 3: 30 } }]);
      expect(product.variants[1]).toEqual(jasmine.objectContaining({ variant_name: 'V2 - V3', values: { 2: 20, 3: 30 }, price_with_vat_eur: 121, price_without_vat_eur: 100 }));
      component.openAttribute(null);
      component.attributeClosed({ saved: { id: 9, name: 'Nová', values: [] } });
      expect([component.attributes.at(-1)!.id, product.attribute_ids, component.editedAttribute]).toEqual([9, [2, 3, 9], null] as any);
      component.openAttribute(component.attributes.at(-1)!);
      component.attributeClosed({ deleted: true });
      expect([component.attributes.length, product.attribute_ids]).toEqual([4, [2, 3]]);
      const fd = new FormData();
      component.attributes = [];
      (component as any).appendValues(fd, 'x', { 2: 20 });
      expect([...fd.keys()]).toEqual([]);
    });

    /**
     * @description An edit is sent as POST + _method=PUT with categories, images, variants and deletions.
     * @input  product 5 with own slug, extra categories [1, 2], saved / deleted images, variants (saved, deleted, new with images)
     * @output post('shop/products/5'); _method 'PUT'; category_ids[] ['1', '2']; delete_images[] ['31']; variant fields; delete_variants[] ['41']; variant image deletion
     */
    it('updates a product with variants and images', () => {
      component.selectedFormCategories = [categories[0], categories[1]] as any;
      component.editingProduct = {
        id: 5, name: 'Pixel', slug: 'pixel', sku: 'PX', price_eur: 110, vat_rate: 10, cost_price_eur: 50, category_id: 1,
        is_active: true, stock_warning_level: 3, short_description: 's', description: 'd', attribute_ids: [8, 7],
        images: [{ id: 30, alt_text: 'front', sort_order: 0, is_primary: true }, { id: 50, variant_id: 40 }, { id: 31, _delete: true }],
        variants: [
          { id: 40, variant_name: 'A', values: { 7: 70, 8: 80, 9: 90 }, sku_variant: 'PX-A',
            stock_quantity: 4, stock_loaded: 1, vat_rate: 10, price_with_vat_eur: 110, price_without_vat_eur: 100, cost_price_eur: 60,
            images: [{ id: 50, alt_text: 'a', sort_order: 1 }, { id: 51, _delete: true }, { file: new File(['x'], 'n.jpg') }] },
          { id: 41, variant_name: 'B', _delete: true },
          { variant_name: 'C', prices: { vat_rate: 15, price_eur_with_vat: 115, price_eur_without_vat: 100 } },
          { variant_name: 'D', price_with_vat_eur: 5 }
        ]
      };
      component.attributes = [{ id: 7, name: 'Barva', values: [] }, { id: 8, name: 'Paměť', values: [] }];
      component.saveProduct();
      const [url, body] = dh().postQuietly.calls.mostRecent().args;
      expect(url).toBe('shop/products/5');
      expect(body.get('_method')).toBe('PUT');
      expect(body.get('variants[1][attribute_value_ids]')).toBe('');
      expect(body.get('slug')).toBe('pixel');
      expect(body.getAll('category_ids[]')).toEqual(['1', '2']);
      expect(body.get('is_active')).toBe('1');
      expect(body.get('supplier_id')).toBe('');
      expect(['manufacturer_id', 'model_type', 'safety_info', 'gpsr_exempt'].map(key => body.get(key))).toEqual(['', '', '', '0']);
      expect([body.get('images[0][id]'), body.get('images[1][id]'), body.has('images[2][id]')]).toEqual(['30', '31', false]); // without the image of a variant
      expect(body.getAll('delete_images[]')).toEqual(['31']);
      expect([body.get('variants[0][id]'), body.getAll('variants[0][attribute_value_ids][]'), body.get('variants[0][prices][cost_price_eur]')]).toEqual(['40', ['80', '70'], '60'] as any);
      expect([body.get('variants[0][stock_change]'), body.get('variants[0][stock_quantity]')]).toEqual(['3', null]);
      expect(body.get('variants[0][stock_warning_level]')).toBe('');
      expect(body.get('variants[0][images][0][id]')).toBe('50');
      expect(body.getAll('variants[0][delete_images][]')).toEqual(['51']);
      expect(body.get('variants[0][images][2][file]')).toEqual(jasmine.any(File));
      expect([body.get('variants[1][variant_name]'), body.get('variants[1][prices][vat_rate]'), body.get('variants[1][prices][price_eur_with_vat]')]).toEqual(['C', '15', '115']);
      expect([body.get('variants[2][prices][vat_rate]'), body.get('variants[2][prices][price_eur_with_vat]'), body.get('variants[2][prices][price_eur_without_vat]'), body.get('variants[2][stock_quantity]'), body.get('variants[2][sku_variant]')]).toEqual(['10', '5', null, '0', '']);
      expect([body.get('variants[0][images][0][alt_text]'), body.get('variants[0][images][0][sort_order]'), body.get('variants[0][images][2][alt_text]'), body.get('variants[0][images][2][sort_order]')]).toEqual(['a', '1', '', '0']);
      expect(body.getAll('delete_variants[]')).toEqual(['41']);
    });

    /**
     * @description Missing optional values are sent as empty strings / zeros; a product with only extra categories may be active.
     * @input  active product with no category_id but selected categories, no images / variants arrays, minimal fields
     * @output category_id ''; category_ids[] ['2']; is_active '1'; stock_warning_level '0'; short_description ''
     */
    it('sends defaults for missing values', () => {
      component.selectedFormCategories = [categories[1]] as any;
      component.editingProduct = { name: 'X', sku: 'S', price_eur: 10, category_id: 0, is_active: true };
      component.saveProduct();
      const body = fd();
      expect([body.get('category_id'), body.get('is_active'), body.get('stock_warning_level'), body.get('short_description'), body.get('description')]).toEqual(['', '1', '0', '', '']);
      expect(body.getAll('category_ids[]')).toEqual(['2']);
    });

    /**
     * @description A product with variants may leave its own price empty; a double click saves it once.
     * @input  variants 30 and 20 without a price of the product; saveProduct() twice before the answer; the answer
     * @output price '20', one request, the button locked; released after the answer
     */
    it('takes the lowest price of the variants and saves once', () => {
      const answer = new Subject<any>();
      dh().postQuietly.and.returnValue(answer);
      component.editingProduct = { ...valid(), price_eur: 0, weight: 1.5, unit_code: '100ml', unit_quantity: 250, variants: [{ variant_name: 'A', price_with_vat_eur: 30 }, { variant_name: 'B', price_with_vat_eur: 20, weight: 2, unit_quantity: 500 }, { variant_name: 'C', price_with_vat_eur: 1, _delete: true }] };
      component.saveProduct();
      component.saveProduct();
      expect(dh().postQuietly).toHaveBeenCalledTimes(1);
      expect([fd().get('prices[price_eur_with_vat]'), component.saving]).toEqual(['20', true]);
      expect([fd().get('weight'), fd().get('variants[0][weight]'), fd().get('variants[1][weight]')]).toEqual(['1.5', '', '2']);
      expect([fd().get('unit_code'), fd().get('unit_quantity'), fd().get('variants[0][unit_quantity]'), fd().get('variants[1][unit_quantity]')]).toEqual(['100ml', '250', '', '500']);
      expect(['kg', '100ml', 'pc'].map(unit => component.contentsOf(unit))).toEqual(['g', 'ml', 'pc']);
      answer.next({});
      answer.complete();
      expect(component.saving).toBeFalse();
    });

    /**
     * @description Saving a product keeps what the administrator did not change (shop audit 2026-12-24):
     *   the VAT rate (Z-01), the purchase price of the variants (W-15) and the stock - only the entered
     *   difference is sent (W-01, W-02); a product with variants sends no stock of its own.
     * @input  row of the list: 12 % VAT, 10 pcs → saved unchanged; stock 12; stock 7; product with variants (5 / 0 pcs,
     *         cost 70) from the Variants editor, first +2, own stock 9
     * @output VAT '12', the price with VAT, no stock; stock_change '2'; '-3'; variant 0 stock_change '2', cost '70', none for the others
     */
    it('saves the stored VAT rate and only the difference of the stock', () => {
      const item: any = { id: 5, name: 'Kniha', sku: 'K', category_id: 1, categories: [categories[0]], stock_quantity: 10, prices: { price_eur_with_vat: '112.00', vat_rate: '12.00', cost_price_eur: '50.00' } };
      dh().getOne.and.callFake(() => of({ ...item, edit_version: 'v1' }));
      const saved = (stock?: number) => {
        component.handleEditFormOpened(item);
        if (stock !== undefined) component.editingProduct.stock_quantity = stock;
        component.saveProduct();
        return ['prices[vat_rate]', 'prices[price_eur_with_vat]', 'prices[cost_price_eur]', 'stock_change', 'stock_quantity'].map(key => fd().get(key));
      };
      expect(saved()).toEqual(['12', '112.00', '50.00', null, null]);
      expect(saved(12)[3]).toBe('2');
      expect(saved(7)[3]).toBe('-3');
      expect(fd().get('edit_version')).toBe('v1'); // a change of another person is not undone (Z-16)

      const product = full();
      product.variants = [{ ...product.variants[0], stock_quantity: 5 }, { ...product.variants[1], stock_quantity: 0 }];
      dh().getOne.and.returnValue(of(product));
      component.openVariantsModal({ id: 5 } as any);
      component.editingProduct.variants[0].stock_quantity = 7;
      component.editingProduct.stock_quantity = 9;
      component.saveProduct();
      expect(['stock_change', 'variants[0][stock_change]', 'variants[0][prices][cost_price_eur]', 'variants[1][stock_change]', 'variants[1][stock_quantity]'].map(key => fd().get(key)))
        .toEqual([null, '2', '70', null, null]);
    });

    /**
     * @description A new product is saved with its pieces and VAT rate; wrong numbers are refused; pieces
     *   missing for the change are explained by the global dialog.
     * @input  new product 8 pcs at 12 %; stock −1 / 1.5, rate 101; API 422 SHOP_OUT_OF_STOCK
     * @output stock_quantity '8', VAT '12'; two + one warnings, no request; the refusal given to the data handler, no further dialog
     */
    it('checks the stock and the VAT rate', () => {
      component.handleCreateFormOpened();
      Object.assign(component.editingProduct, valid(), { stock_quantity: 8, vat_rate: 12 });
      component.saveProduct();
      expect([fd().get('stock_quantity'), fd().get('prices[vat_rate]')]).toEqual(['8', '12']);

      dh().postQuietly.calls.reset();
      const warning = (data: any) => { component.editingProduct = { ...valid(), id: 5, ...data }; component.saveProduct(); return ctx.alert.open.calls.mostRecent().args[1]; };
      expect([warning({ stock_quantity: -1 }), warning({ stock_quantity: 1.5 }), warning({ vat_rate: 101 })])
        .toEqual(['shop-products.validation_stock_invalid', 'shop-products.validation_stock_invalid', 'shop-products.validation_vat_invalid']);
      expect(dh().postQuietly).not.toHaveBeenCalled();

      ctx.alert.open.calls.reset();
      const refusal = { error: { error_code: 'SHOP_OUT_OF_STOCK', item: 'Kniha', available: 3 } };
      dh().postQuietly.and.returnValue(throwError(() => refusal));
      component.editingProduct = { ...valid(), id: 5 };
      component.saveProduct();
      expect(dh().reportError).toHaveBeenCalledOnceWith(refusal);
      expect(ctx.alert.open).not.toHaveBeenCalled();
    });

    /**
     * @description The preview of the address is the one the API makes: without accents, words joined with single dashes.
     * @input  'Ahoj  Světe -- 2026!'; 'Káva 250 g'; nothing
     * @output 'ahoj-svete-2026'; 'kava-250-g'; ''
     */
    it('previews the address', () => {
      expect(['Ahoj  Světe -- 2026!', 'Káva 250 g', undefined as any].map(name => component.generateSlug(name))).toEqual(['ahoj-svete-2026', 'kava-250-g', '']);
    });
  });

  describe('form helpers', () => {
    /**
     * @description A new product starts empty and active; editing always loads the whole product - a row of the list has not all of it.
     * @input  handleCreateFormOpened(); handleEditFormOpened(row); closeProductForm()
     * @output defaults; the detail loaded, price 121, cost 80, categories copied; closed
     */
    it('opens the create and edit form', () => {
      component.handleCreateFormOpened();
      expect(component.editingProduct).toEqual(jasmine.objectContaining({ is_active: true, images: [], variants: [], price_eur: 0 }));
      expect(component.showProductForm).toBeTrue();
      const item: any = { id: 5, name: 'Pixel', category_id: 1, prices: { price_eur_with_vat: 121, cost_price_eur: 80 }, categories: [categories[0]] };
      dh().getOne.and.returnValue(of(item));
      component.handleEditFormOpened({ id: 5, name: 'Pixel' } as any);
      expect(dh().getOne).toHaveBeenCalledWith('shop/products/5');
      expect([component.editingProduct.price_eur, component.editingProduct.cost_price_eur]).toEqual([121, 80]);
      expect(component.selectedFormCategories).toEqual([categories[0]] as any);
      expect(component.editingProduct).not.toBe(item);
      component.closeProductForm();
      expect([component.showProductForm, component.editingProduct, component.selectedFormCategories]).toEqual([false, null, []]);
    });

    /**
     * @description Escape, the cross and Cancel close the form at once only when nothing was entered.
     * @input  an opened form; a name typed and the question refused / confirmed; a category added; while saving
     * @output closed without a question; still open; closed; the question; nothing
     */
    it('asks before entered values are lost', async () => {
      component.openEditProductForm({ id: 5 } as any);
      await component.askCloseProductForm();
      expect([component.showProductForm, ctx.confirm.open.calls.count()]).toEqual([false, 0]);

      component.openEditProductForm({ id: 5 } as any);
      component.editingProduct.name = 'Typed';
      ctx.confirm.open.and.resolveTo(false);
      await component.askCloseProductForm();
      expect(component.showProductForm).toBeTrue();
      ctx.confirm.open.and.resolveTo(true);
      component.saving = true;
      await component.askCloseProductForm();
      expect(component.showProductForm).toBeTrue();
      component.saving = false;
      await component.askCloseProductForm();
      expect(component.showProductForm).toBeFalse();

      component.handleCreateFormOpened();
      component.selectedFormCategories.push({ id: 9 } as any);
      ctx.confirm.open.calls.reset();
      await component.askCloseProductForm();
      expect(ctx.confirm.open).toHaveBeenCalledTimes(1);
    });

    /**
     * @description A copy is made by the API and opens in the form; a failure changes nothing.
     * @input  the action of the opened product; the API answers with product 8; then an error
     * @output POST of the copy; the message; the form of product 8; no further window; nothing while the entered values are kept
     */
    it('copies a product', async () => {
      dh().post.and.returnValue(of({ id: 8, name: 'Pixel (2)' }));
      const opened = spyOn(component, 'openEditProductForm');
      component.recordItem = { id: 5 } as any;
      component.onRecordAction('custom_prod_copy');
      await Promise.resolve();
      expect(dh().post).toHaveBeenCalledWith('shop/products/5/copy', {});
      expect(opened).toHaveBeenCalledOnceWith({ id: 8, name: 'Pixel (2)' } as any);
      expect(ctx.alert.open).toHaveBeenCalledWith('shop-products.copied_title', 'shop-products.copied_message', 'success');
      dh().post.and.returnValue(throwError(() => new Error('x')));
      await component.copyProduct({ id: 5 } as any);
      expect(opened).toHaveBeenCalledTimes(1);
      dh().post.calls.reset();
      component.handleCreateFormOpened();
      component.editingProduct.name = 'Typed';
      ctx.confirm.open.and.resolveTo(false);
      await component.copyProduct({ id: 5 } as any);
      expect(dh().post).not.toHaveBeenCalled();
    });

    /**
     * @description Extra categories: added once, the first becomes the main category; removing the main one picks the next.
     * @input  categories loaded; select value '0', '1', '1' again, '2'; remove 1; remove 2; setMainCategory(2)
     * @output nothing for 0; [1] main 1; no duplicate; [1, 2]; after removing 1 main 2; after removing 2 main 0; available excludes selected
     */
    it('manages extra categories in the form', fakeAsync(() => {
      component.ngOnInit();
      component.handleCreateFormOpened();
      const select = document.createElement('select');
      ['0', '1', '2', '99'].forEach(v => { const o = document.createElement('option'); o.value = v; select.appendChild(o); });
      select.value = '0';
      component.addCategoryToForm(select);
      expect(component.selectedFormCategories).toEqual([]);
      select.value = '1';
      component.addCategoryToForm(select);
      expect(component.editingProduct.category_id).toBe(1);
      expect(select.value).toBe('0');
      select.value = '1';
      component.addCategoryToForm(select);
      select.value = '2';
      component.addCategoryToForm(select);
      select.value = '99';
      component.addCategoryToForm(select);
      expect(component.selectedFormCategories.map(c => c.id)).toEqual([1, 2]);
      expect(component.editingProduct.category_id).toBe(1);
      expect(component.getAvailableCategoriesForForm()).toEqual([]);
      component.removeCategoryFromForm(1);
      expect(component.editingProduct.category_id).toBe(2);
      component.removeCategoryFromForm(5);
      component.removeCategoryFromForm(2);
      expect(component.editingProduct.category_id).toBe(0);
      component.setMainCategory(2);
      expect(component.editingProduct.category_id).toBe(2);
      component.editingProduct = null;
      component.setMainCategory(1);
      select.value = '1';
      component.addCategoryToForm(select);
      expect(component.selectedFormCategories.map(c => c.id)).toEqual([1]);
      component.removeCategoryFromForm(1);
      discardPeriodicTasks();
    }));

    /**
     * @description Display helpers: supplier name, currency, visible variants and images.
     * @input  getSupplierName(7), (8), (); formatCurrency(10), (10, 'CZK'), (null); visible variants / images of a product
     * @output 'ACME', 'N/A', '-'; cs-CZ EUR / CZK; '-'; deleted hidden; product images without variant; variant images with path
     */
    it('formats display values', fakeAsync(() => {
      component.ngOnInit();
      expect([component.getSupplierName(7), component.getSupplierName(8), component.getSupplierName()]).toEqual(['ACME', 'N/A', '-']);
      expect(component.formatCurrency(10)).toBe(new Intl.NumberFormat('cs-CZ', { style: 'currency', currency: 'EUR' }).format(10));
      expect(component.formatCurrency(10, 'CZK')).toBe(new Intl.NumberFormat('cs-CZ', { style: 'currency', currency: 'CZK' }).format(10));
      expect(component.formatCurrency(null as any)).toBe('-');
      const product = {
        variants: [{ id: 1 }, { id: 2, _delete: true }],
        images: [{ id: 1, image_path: 'p' }, { id: 2, image_path: 'v', variant_id: 1 }, { id: 3, image_path: '', variant_id: 1 }, { id: 4, _delete: true }]
      };
      expect(component.getVisibleVariants(product).map((v: any) => v.id)).toEqual([1]);
      expect(component.getVisibleVariants(null)).toEqual([]);
      expect(component.getVisibleImages(product).map((i: any) => i.id)).toEqual([1]);
      expect(component.getVisibleImages(product, 1).map((i: any) => i.id)).toEqual([2]);
      expect(component.getVisibleImages(null)).toEqual([]);
      discardPeriodicTasks();
    }));
  });

  /**
   * @description The list, the detail and the form with its parts render; the images of a variant open over the form as a prompt
   *   and Escape closes only them.
   * @input  detectChanges(); detail; form; its images and variants; images of a variant; Escape
   * @output 'shop-products.table_header'; sizes lg / xl; image and variant cards; a prompt over the form; the form stays on variants
   */
  it('renders the page and its modals', fakeAsync(() => {
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('shop-products.table_header');
    const sizes: string[] = [];
    for (const open of [() => component.handleViewDetails({ id: 5 }), () => component.openEditProductForm({ id: 5 } as any)]) {
      open();
      fixture.detectChanges();
      const el: HTMLElement = fixture.nativeElement;
      expect(el.textContent!.includes('Pixel') || !!el.querySelector('input[name="name"]')).toBeTrue();
      sizes.push(el.querySelector('.am-card')!.getAttribute('data-size')!);
      component.closeDetailsModal();
      component.closeProductForm();
    }
    expect(sizes).toEqual(['lg', 'xl']);
    component.openImagesModal({ id: 5 } as any);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.image-card')).not.toBeNull();
    component.showTab('variants');
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelectorAll('.variant-card').length).toBe(3);
    component.editVariantImages(0);
    (component as any).cd.markForCheck();
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const overlays = el.querySelectorAll('.am-overlay');
    expect(overlays.length).toBe(2);
    expect(overlays[1].getAttribute('data-level')).toBe('prompt');
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    (component as any).cd.markForCheck();
    fixture.detectChanges();
    expect(component.editingVariantIdx).toBeNull();
    expect([component.showProductForm, component.formTab]).toEqual([true, 'variants']);
    discardPeriodicTasks();
  }));

  /**
   * @description Variants and Images in the detail open the form of the product on that part; the form itself has them as tabs, so only
   *   the other actions stay in its footer.
   * @input record 5 with its detail open; custom_prod_img; the actions of the form; closeRecordView()
   * @output the detail closed and the form asked for the images; extras and delete; closed
   */
  it('opens variants and images of the open product', () => {
    const page = component as any;
    page.recordItem = { id: 5 };
    page.showDetailsModal = true;
    const open = spyOn(component, 'openEditProductForm');
    component.onRecordAction('custom_prod_img');
    expect(page.showDetailsModal).toBeFalse();
    expect(open).toHaveBeenCalledWith({ id: 5 } as any, undefined, 'images');
    page.recordItem = { id: 5, name: 'Mug' };
    component.onRecordAction('custom_prod_extras');
    expect(component.extrasOf).toEqual({ id: 5, name: 'Mug' });
    component.extrasOf = null;
    spyOnProperty(page, 'recordActions').and.returnValue([{ action: 'custom_prod_var' }, { action: 'custom_prod_img' }, { action: 'custom_prod_extras' }, { action: 'delete' }]);
    expect(component.formActions.map(button => button.action)).toEqual(['custom_prod_extras', 'delete']);
    page.showProductForm = true;
    expect(page.isRecordViewOpen()).toBeTrue();
    page.closeRecordView();
    expect(page.showProductForm).toBeFalse();
  });

  /**
   * @description The report window of the toolbar opens over the page.
   * @input showGraphBuilder off / on
   * @output no app-graph-builder / one
   */
  it('opens the report window', fakeAsync(() => {
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-graph-builder')).toBeNull();
    (component as any).showGraphBuilder = true;
    (component as any).cd.markForCheck();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-graph-builder')).not.toBeNull();
    discardPeriodicTasks();
  }));
});
