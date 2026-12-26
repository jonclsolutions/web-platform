/**
 * @file stocktake-modal.component.spec.ts
 * @path src/app/apps/shop/admin/stocktakes/stocktake-modal/stocktake-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of StocktakeModalComponent: saving the numbers, who may count, closing and its refusal.
 * @dependencies src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';

import { StocktakeModalComponent } from './stocktake-modal.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('StocktakeModalComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<StocktakeModalComponent>;
  let component: StocktakeModalComponent;
  let closed: boolean[];
  const dh = () => ctx.dataHandler as any;
  const inputs = (): HTMLInputElement[] => Array.from(fixture.nativeElement.querySelectorAll('.count-input'));
  const enter = (index: number, value: string) => { inputs()[index].value = value; inputs()[index].dispatchEvent(new Event('change')); };

  const setup = async (canUpdate = true, status = 'open') => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [StocktakeModalComponent], providers: ctx.providers }).compileComponents();
    dh().get.and.returnValue(of({ id: 3, name: 'Year end', status, note: null, items: [
      { id: 1, product_name: 'Lamp', variant_name: null, sku: 'L-1', counted: null, expected: null, difference: null },
      { id: 2, product_name: 'Mug', variant_name: null, sku: null, counted: 5, expected: 5, difference: 0 },
    ] }));
    fixture = TestBed.createComponent(StocktakeModalComponent);
    component = fixture.componentInstance;
    fixture.componentRef.setInput('stocktakeId', 3);
    fixture.componentRef.setInput('canUpdate', canUpdate);
    closed = [];
    component.closed.subscribe(value => closed.push(value));
    fixture.detectChanges();
  };

  /**
   * @description A number is saved when the field is left; the same or a wrong one is not sent; a refused one returns.
   * @input  Lamp 3; Mug 5 again; Lamp -1; Lamp 8 refused by the API; the window closed
   * @output one PUT with the difference taken over; no other; the field back at 3 twice; closed(true)
   */
  it('saves every number at once', async () => {
    await setup();
    dh().put.and.returnValue(of({ id: 1, counted: 3, expected: 4, difference: -1 }));
    enter(0, '3');
    expect(dh().put).toHaveBeenCalledOnceWith('shop/stocktakes/3/items/1', { counted: 3 });
    expect([component.counted, component.differences]).toEqual([2, 1]);
    enter(1, '5');
    enter(0, '-1');
    expect(dh().put).toHaveBeenCalledTimes(1);
    expect(inputs()[0].value).toBe('3');
    dh().put.and.returnValue(throwError(() => ({ error: {} })));
    enter(0, '8');
    expect(inputs()[0].value).toBe('3');
    component.dismiss();
    expect(closed).toEqual([true]);
  });

  /**
   * @description Without the permission, or after the closing, the numbers are only shown.
   * @input  canUpdate false; closed stock-taking
   * @output no fields, no closing button
   */
  it('only shows the numbers without the permission and after the closing', async () => {
    await setup(false);
    expect([inputs().length, component.editable]).toEqual([0, false]);
    fixture.destroy();
    TestBed.resetTestingModule();
    await setup(true, 'closed');
    expect([inputs().length, component.editable]).toEqual([0, false]);
  });

  /**
   * @description Closing asks first; missing pieces promised to customers are listed and the window stays open.
   * @input  close() refused by the admin; confirmed but refused by the API; confirmed
   * @output no request; the list of the goods; closed(true) with a message
   */
  it('closes the stock-taking', async () => {
    await setup();
    ctx.confirm.open.and.resolveTo(false);
    await component.close();
    expect(dh().post).not.toHaveBeenCalled();

    ctx.confirm.open.and.resolveTo(true);
    const items = [{ item: 'Lamp', missing: 2, available: 1 }];
    dh().post.and.returnValue(throwError(() => ({ error: { error_code: 'SHOP_STOCKTAKE_RESERVED', items } })));
    await component.close();
    expect([component.refused, closed]).toEqual([items, []]);

    dh().post.and.returnValue(of({}));
    await component.close();
    expect(dh().post).toHaveBeenCalledWith('shop/stocktakes/3/close', {});
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'shop-stocktakes.closed_message', 'success');
    expect(closed).toEqual([true]);
  });

  /**
   * @description The printed sheet of an open stock-taking does not say what the system expects; the record of a closed one has the differences.
   * @input  printed() of an open and of a closed stock-taking
   * @output 3 columns and empty found pieces; 5 columns, a dash for an item nobody counted
   */
  it('prints the sheet and the record', async () => {
    await setup();
    const sheet = component.printed(component.stocktake!);
    expect(sheet.headers).toEqual(['print_goods', 'print_code', 'print_counted'].map(key => `shop-stocktakes.${key}`));
    expect(sheet.rows).toEqual([['Lamp', 'L-1', ''], ['Mug', '', '']]);
    fixture.destroy();
    TestBed.resetTestingModule();
    await setup(true, 'closed');
    const record = component.printed(component.stocktake!);
    expect(record.headers.length).toBe(5);
    expect(record.rows).toEqual([['Lamp', 'L-1', '', '–', ''], ['Mug', '', 5, 5, '0']]);
  });

  /**
   * @description A read code adds a piece; codes read while one is being saved are saved together after it; a refusal says the stored number.
   * @input  the code of the lamp three times, the first save still runs; it finishes; an unknown code; a refused save
   * @output PUT with 1, then with 3; the refusal of the code; back at 3 pieces
   */
  it('counts the scanned goods', async () => {
    await setup();
    const answers: Subject<any>[] = [];
    dh().put.and.callFake(() => { const answer = new Subject<any>(); answers.push(answer); return answer; });
    ['L-1', 'l-1', 'L-1'].forEach(code => component.scan(code));
    expect(dh().put).toHaveBeenCalledOnceWith('shop/stocktakes/3/items/1', { counted: 1 });
    answers[0].next({ id: 1, counted: 1, expected: 4, difference: -3 });
    expect(dh().put.calls.mostRecent().args[1]).toEqual({ counted: 3 });
    answers[1].next({ id: 1, counted: 3, expected: 4, difference: -1 });
    expect([component.items[0].counted, component.pending.size]).toEqual([3, 0]);
    component.scan('nope');
    expect(component.answer).toEqual({ ok: false, text: 'shop-stocktakes.scan_unknown' });
    component.scan('L-1');
    answers[2].error(new Error('x'));
    expect([component.items[0].counted, component.answer!.ok]).toEqual([3, false]);
  });
});
