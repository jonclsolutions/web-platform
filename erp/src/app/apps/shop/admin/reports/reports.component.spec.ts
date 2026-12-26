/**
 * @file reports.component.spec.ts
 * @path src/app/apps/shop/admin/reports/reports.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ReportsComponent: the three overviews, purchase prices only for who may see them, late answers, more rows.
 * @dependencies src/testing/admin-test-helpers.ts (the i18n double returns the key path)
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';

import { ShopCurrenciesService } from '../shared/shop-currencies.service';
import { ReportsComponent } from './reports.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ReportsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ReportsComponent>;
  let page: ReportsComponent;
  let get: jasmine.Spy;
  const text = () => fixture.nativeElement.textContent as string;

  /** Creates the page. */
  function create(mayCosts = true, answer: any = of([{ name: 'Mug', variant: 'Red', pieces: 1200, revenue: { CZK: 100, EUR: 5 } }])): void {
    ctx = createAdminTestContext({ granted: mayCosts ? 'all' : ['shop-view-reports'] });
    get = ctx.dataHandler.get as jasmine.Spy;
    get.and.returnValue(answer);
    TestBed.configureTestingModule({ imports: [ReportsComponent], providers: ctx.providers });
    fixture = TestBed.createComponent(ReportsComponent);
    page = fixture.componentInstance;
    fixture.detectChanges();
  }

  /**
   * @description The page opens with the best-selling goods of this month.
   * @input One product sold in two currencies; a reversed period; the last month.
   * @output Both amounts by themselves; nothing is asked for a wrong period; the last month is asked for.
   */
  it('shows the best-selling goods', () => {
    create();
    expect(get.calls.mostRecent().args[0]).toMatch(/^shop\/reports\/best\?from=\d{4}-\d\d-01&to=\d{4}-\d\d-\d\d$/);
    expect(fixture.nativeElement.querySelectorAll('td span').length).toBe(2);
    expect(text()).toContain('Mug');
    page.period = { from: '2026-02-01', to: '2026-01-01' };
    page.load();
    expect(get).toHaveBeenCalledTimes(1);
    page.choose(-1);
    expect(page.valid).toBeTrue();
    expect(get).toHaveBeenCalledTimes(2);
  });

  /**
   * @description Purchase prices are only for who may see them.
   * @input An account without and one with the permission; the idle goods; the value of the stock.
   * @output Two tabs and no value; three tabs, the value, a loss marked, the unknown price as "–" and a note about it.
   */
  it('keeps the purchase prices for who may see them', () => {
    create(false, of([{ name: 'Mug', variant: null, pieces: 2, last_sold: null, value: null }]));
    page.open('idle');
    fixture.detectChanges();
    expect(page.tabs.length).toBe(2);
    expect(get.calls.mostRecent().args[0]).toBe('shop/reports/idle?days=90');
    expect(text()).toContain('shop-reports.never');
    expect(text()).not.toContain('shop-reports.col_value');

    TestBed.resetTestingModule();
    const rows = [{ name: 'Mug', variant: null, pieces: 2, cost: 10, price: 8, margin: -2, margin_percent: -25, value: 20 }, { name: 'Cup', variant: null, pieces: 1, cost: null, price: 8, margin: null, margin_percent: null, value: null }];
    create(true, of({ rows, pieces: 3, value: 20, sale_value: 24, without_cost: 1 }));
    page.open('value');
    fixture.detectChanges();
    expect(page.tabs.length).toBe(3);
    expect(fixture.nativeElement.querySelectorAll('.reports-loss').length).toBe(1);
    expect(page.margin(page.rows()![1])).toBe('–');
    expect(text()).toContain('shop-reports.without_cost');
  });

  /**
   * @description The tab opened last wins; a failure says so; a long list goes by parts.
   * @input A slow answer of the first tab after the second one; an error; 120 rows.
   * @output The late answer is thrown away; the message; 50 and then 100 rows.
   */
  it('handles late answers, failures and long lists', () => {
    const slow = new Subject<any>();
    create(true, slow);
    get.and.returnValue(of([]));
    page.open('idle');
    slow.next([{ name: 'Late', variant: null, pieces: 1 }]);
    expect(page.rows()).toEqual([]);
    fixture.detectChanges();
    expect(text()).toContain('shop-reports.empty_idle');

    get.and.returnValue(throwError(() => new Error('500')));
    page.load();
    fixture.detectChanges();
    expect(text()).toContain('shop-reports.load_failed');

    get.and.returnValue(of(Array.from({ length: 120 }, (_, i) => ({ name: `P${i}`, variant: null, pieces: 1, last_sold: '2026-01-01T00:00:00Z' }))));
    page.load();
    expect(page.shown().length).toBe(50);
    page.more();
    expect(page.shown().length).toBe(100);
  });

  /**
   * @description A seller without VAT does not read about it.
   * @input A seller who is no VAT payer; a text of his own only for the best-selling goods.
   * @output That text; the common one elsewhere.
   */
  it('leaves VAT out for who does not charge it', () => {
    create();
    (ctx.i18n as any).findValue.and.callFake((path: string) => (path === 'shop-reports.hint_best_no_vat' ? 'Without tax' : null));
    (ctx.dataHandler as any).getInBackground.and.returnValue(of({ currencies: ['EUR'], vat_payer: false }));
    TestBed.inject(ShopCurrenciesService).reload();
    fixture.detectChanges();
    expect([page.t('hint_best'), page.t('hint_value')]).toEqual(['Without tax', 'shop-reports.hint_value']);
    expect(text()).toContain('Without tax');
  });
});
