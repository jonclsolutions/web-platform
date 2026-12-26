/**
 * @file stock-receipt-modal.component.spec.ts
 * @path src/app/apps/shop/admin/stock/stock-receipt-modal/stock-receipt-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of StockReceiptModalComponent: the goods, the lines, their checks and saving.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { StockReceiptModalComponent } from './stock-receipt-modal.component';
import { ShopWarehousesService } from '../../shared/shop-warehouses.service';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('StockReceiptModalComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<StockReceiptModalComponent>;
  let component: StockReceiptModalComponent;
  let closed: boolean[];

  beforeEach(async () => {
    ctx = createAdminTestContext();
    ctx.auth.session.offPages = { shop: ['warehouses'] };
    await TestBed.configureTestingModule({ imports: [StockReceiptModalComponent], providers: ctx.providers }).compileComponents();
    const goods = [
      { id: 'p1', product_id: 1, variant_id: null, product_name: 'Lamp', variant_name: null, sku: 'L1', ean: '96385074' },
      { id: 'v7', product_id: 3, variant_id: 7, product_name: 'Mug', variant_name: 'Blue', sku: null },
    ];
    // The API answers a code with its goods only, a text with all of them.
    (ctx.dataHandler as any).getInBackground = jasmine.createSpy().and.callFake((url: string) => {
      const code = url.split('&code=')[1];
      return of(code ? goods.filter(item => [item.ean, item.sku?.toLowerCase()].includes(code)) : goods);
    });
    (ctx.dataHandler as any).post.and.returnValue(of([]));
    fixture = TestBed.createComponent(StockReceiptModalComponent);
    component = fixture.componentInstance;
    closed = [];
    component.closed.subscribe(value => closed.push(value));
    fixture.detectChanges();
  });

  /**
   * @description Goods are offered with the variant and the code; the last line cannot be removed.
   * @input  the text "a b"; the lamp chosen; removeLine(0); addLine(); removeLine(0)
   * @output nothing loaded before; "Lamp (L1)", "Mug – Blue"; the name in the field; 1, 2, 1 lines
   */
  it('offers the goods and edits the lines', () => {
    const search = (ctx.dataHandler as any).getInBackground;
    expect(search).not.toHaveBeenCalled();
    let found: any[] = [];
    component.searchGoods('a b').subscribe(goods => found = goods);
    expect(search).toHaveBeenCalledOnceWith('shop/stock?per_page=20&purpose=receipt&search=a%20b');
    expect(found.map(c => c.label)).toEqual(['Lamp (L1)', 'Mug – Blue']);
    component.choose(component.lines[0], found[0]);
    expect(component.nameOf(component.lines[0])).toBe('Lamp (L1)');
    component.removeLine(0);
    expect(component.lines.length).toBe(1);
    component.addLine();
    expect(component.lines.length).toBe(2);
    component.removeLine(0);
    expect(component.lines.length).toBe(1);
  });

  /**
   * @description Every line needs goods and whole pieces, the goods only once, the price is optional but not negative.
   * @input  empty line; Lamp 5; 0 pcs; cost -1; Lamp on two lines
   * @output false, true, false, false, false
   */
  it('checks the lines', () => {
    component.searchGoods('').subscribe(goods => component.choose(component.lines[0], goods[0]));
    const valid = (...lines: any[]) => { component.lines = lines; return component.valid; };
    const line = (more = {}) => ({ item: 'p1', pieces: 5, cost: null, ...more });
    expect([valid({ item: '', pieces: null, cost: null }), valid(line()), valid(line({ pieces: 0 })), valid(line({ cost: -1 })), valid(line(), line())])
      .toEqual([false, true, false, false, false]);
    expect(component.isRepeated(component.lines[0])).toBeTrue();
  });

  /**
   * @description Saving sends all lines with the document; nothing is sent while a line is wrong.
   * @input  save() of an empty line; two lines with the document
   * @output no request; one POST with the ids, prices and update_cost; closed(true)
   */
  it('saves the receipt', () => {
    component.save();
    expect((ctx.dataHandler as any).post).not.toHaveBeenCalled();
    component.searchGoods('').subscribe(goods => goods.forEach(item => component.choose(component.lines[0], item)));
    component.lines = [{ item: 'v7', pieces: 2, cost: 40.5 }, { item: 'p1', pieces: 5, cost: null }];
    component.document = ' DL 12 ';
    component.save();
    expect((ctx.dataHandler as any).post).toHaveBeenCalledOnceWith('shop/stock/movements', {
      reason: 'receipt', warehouse_id: null, document: 'DL 12', note: null, update_cost: true,
      items: [{ product_id: 3, variant_id: 7, pieces: 2, unit_cost: 40.5 }, { product_id: 1, variant_id: null, pieces: 5, unit_cost: null }],
    });
    expect(closed).toEqual([true]);
  });

  /**
   * @description Without the permission for the purchase prices the form has no price.
   * @input  render with it and without it
   * @output the price field and the choice to save it; none of them
   */
  it('hides the purchase prices without the permission', () => {
    const el: HTMLElement = fixture.nativeElement;
    expect([!!el.querySelector('#receipt-cost-0'), !!el.querySelector('[name=updateCost]')]).toEqual([true, true]);
    ctx.permissions.granted = new Set(['shop-stock-update']);
    const other = TestBed.createComponent(StockReceiptModalComponent);
    other.detectChanges();
    expect([!!other.nativeElement.querySelector('#receipt-cost-0'), !!other.nativeElement.querySelector('[name=updateCost]')]).toEqual([false, false]);
  });

  /**
   * @description A scanner fills the lines: the empty one first, a piece more for the same goods.
   * @input  the EAN of the lamp twice; its code; an unknown code
   * @output one line with 3 pieces; the answer with the name; the refusal
   */
  it('adds the scanned goods', () => {
    ['96385074', '96385074', 'l1'].forEach(code => component.scan(code));
    expect(component.lines).toEqual([{ item: 'p1', pieces: 3, cost: null }]);
    expect(component.answer!.ok).toBeTrue();
    component.scan('nope');
    expect(component.answer).toEqual({ ok: false, text: 'shop-stock.scan_unknown' });
    expect(component.lines.length).toBe(1);
    expect((ctx.dataHandler as any).getInBackground.calls.count()).toBe(3); // the second reading of the EAN needs no request
  });

  /**
   * @description An account of one place takes goods only from it, unless it may move them between all places.
   * @input Two places, one of them of the account; all permissions; only the change of the stock.
   * @output Both offered; its own one.
   */
  it('takes goods from a foreign place only with the permission', () => {
    const service = { mine: [], places: [], places$: of([{ id: 1, name: 'Main', is_main: true, mine: false }, { id: 5, name: 'Brno', is_main: false, mine: true }]) };
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({ imports: [StockReceiptModalComponent], providers: [...ctx.providers, { provide: ShopWarehousesService, useValue: service }] });
    const offered = () => {
      const other = TestBed.createComponent(StockReceiptModalComponent);
      other.componentRef.setInput('mode', 'transfer');
      other.detectChanges();
      return [...other.nativeElement.querySelectorAll('#transfer-from option')].map((option: any) => option.textContent.trim());
    };
    expect(offered()).toEqual(['Main', 'Brno']);
    ctx.permissions.granted = new Set(['shop-stock-update']);
    expect(offered()).toEqual(['Brno']);
  });

  /**
   * @description A transfer starts with the main warehouse and the first other place, looks for the goods there and needs two different places.
   * @input Two places; the lamp, 2 pcs; the same place twice; save.
   * @output The search with warehouse_id; not valid; POST shop/stock/transfers without prices; a refusal says how many pieces there are.
   */
  it('moves goods between the warehouses', () => {
    const places = [{ id: 1, name: 'Main', is_main: true }, { id: 5, name: 'Brno', is_main: false }];
    spyOnProperty(TestBed.inject(ShopWarehousesService), 'places').and.returnValue(places as any);
    component.mode = 'transfer';
    component.ngOnInit();
    expect([component.fromId, component.warehouseId, component.seesCosts]).toEqual([1, 5, false]);
    component.searchGoods('lamp').subscribe(goods => component.choose(component.lines[0], goods[0]));
    expect((ctx.dataHandler as any).getInBackground).toHaveBeenCalledWith('shop/stock?per_page=20&purpose=transfer&warehouse_id=1&search=lamp');
    // A code is looked up again when the goods are taken from another place.
    component.scan('l1');
    component.fromId = 5;
    component.scan('l1');
    expect((ctx.dataHandler as any).getInBackground.calls.mostRecent().args[0]).toBe('shop/stock?per_page=2&purpose=transfer&warehouse_id=5&code=l1');
    component.fromId = 1;
    component.lines[0].pieces = 2;
    component.warehouseId = 1;
    expect(component.valid).toBeFalse();
    component.warehouseId = 5;
    (ctx.dataHandler as any).post.and.returnValue(throwError(() => ({ error: { error_code: 'SHOP_OUT_OF_STOCK', item: 'Lamp', available: 1 } })));
    component.save();
    expect((ctx.dataHandler as any).post).toHaveBeenCalledWith('shop/stock/transfers', { from: 1, to: 5, document: null, note: null, items: [{ product_id: 1, variant_id: null, pieces: 2 }] });
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'shop-stock.transfer_error_message', 'danger');
    expect(closed).toEqual([]);
  });
});
