/**
 * @file sales-settings.component.spec.ts
 * @path src/app/apps/shop/admin/sales-settings/sales-settings.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of SalesSettingsComponent: loading, ticking currencies, the default one, saving and rights.
 * @dependencies src/testing/admin-test-helpers.ts (the i18n double returns the key path)
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { SalesSettingsComponent } from './sales-settings.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('SalesSettingsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<SalesSettingsComponent>;
  let page: SalesSettingsComponent;
  let data: any;

  const vat = {
    oss_enabled: false, vat_rates: { SK: { standard: 23, reduced: null, zero: null }, AT: { standard: 20, reduced: 10, zero: null } },
    max_per_item: null, sales_abroad: { limit: 10000, years: [{ year: 2026, amounts: { CZK: 5000, EUR: 12000 } }, { year: 2025, amounts: {} }] }
  };

  /** Creates the page; `answer` = the stored settings. */
  function create(answer: any = of({ currencies: ['EUR'], default_currency: 'EUR', supported_currencies: ['EUR', 'CZK', 'PLN'], ...vat })): void {
    ctx = createAdminTestContext();
    data = ctx.dataHandler;
    data.get.and.returnValue(answer);
    TestBed.configureTestingModule({ imports: [SalesSettingsComponent], providers: ctx.providers });
    fixture = TestBed.createComponent(SalesSettingsComponent);
    page = fixture.componentInstance;
    fixture.detectChanges();
  }

  /**
   * @description Currencies are ticked on and off; the last one stays and a default that was switched off is replaced.
   * @input toggle EUR (the only one); toggle CZK; default CZK; toggle CZK.
   * @output still EUR; EUR + CZK in the list; default CZK; back to EUR.
   */
  it('chooses currencies', () => {
    create();
    expect(data.get).toHaveBeenCalledWith('shop/settings/sales');
    expect(fixture.nativeElement.querySelectorAll('.sales-currencies input').length).toBe(3);
    page.toggle('EUR');
    expect(page.settings()!.currencies).toEqual(['EUR']);
    page.toggle('CZK');
    page.setDefault('CZK');
    expect([page.shown(page.settings()!), page.settings()!.default_currency]).toEqual([['EUR', 'CZK'], 'CZK']);
    page.toggle('CZK');
    expect(page.settings()!.default_currency).toBe('EUR');
    expect(page.nameOf('CZK')).not.toBe('');
  });

  /**
   * @description Saving sends the settings, says so and loads the currencies of the forms again.
   * @input CZK added, at most 5 pieces, the address for new orders and for goods running out, save().
   * @output PUT shop/settings/sales; success message; shop/settings/currencies loaded.
   */
  it('saves the settings', () => {
    create();
    data.put.and.returnValue(of({ ...page.settings(), currencies: ['EUR', 'CZK'] }));
    page.toggle('CZK');
    page.settings()!.max_per_item = 5;
    page.settings()!.new_order_email = ' orders@example.com ';
    page.settings()!.low_stock_email = ' stock@example.com ';
    page.save();
    expect(data.put).toHaveBeenCalledOnceWith('shop/settings/sales', { currencies: ['EUR', 'CZK'], default_currency: 'EUR', oss_enabled: false, vat_rates: vat.vat_rates, max_per_item: 5, new_order_email: 'orders@example.com', low_stock_email: 'stock@example.com' });
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'shop-sales-settings.saved_message', 'success');
    expect(data.getInBackground).toHaveBeenCalledWith('shop/settings/currencies');
  });

  /**
   * @description VAT by country: the rates are shown only when it is on, countries by their name; the sales abroad over
   *   the limit are marked.
   * @input off; toggleOss(); sales 12 000 EUR + 5 000 CZK and nothing.
   * @output no table; 2 rows, 6 fields, first Rakousko / Austria; marked; '0 €' for a year without sales.
   */
  it('shows the VAT by country', () => {
    create();
    const element: HTMLElement = fixture.nativeElement;
    expect(element.querySelector('table')).toBeNull();
    expect(element.querySelector('.sales-abroad--over')).not.toBeNull();
    expect(page.salesOf({ CZK: 5000, EUR: 12000 })).toContain(' · ');
    expect(page.salesOf({})).toContain('0');
    page.toggleOss();
    fixture.detectChanges();
    expect([element.querySelectorAll('tbody tr').length, element.querySelectorAll('tbody input').length]).toEqual([2, 6]);
    expect(page.countries(page.settings()!).map(c => c.code)).toEqual(['AT', 'SK']);
  });

  /**
   * @description Settings that could not be loaded say so.
   * @input a failing request
   * @output the message of the page, no form
   */
  it('says that the settings could not be loaded', () => {
    create(throwError(() => new Error('x')));
    expect(fixture.nativeElement.textContent).toContain('shop-sales-settings.load_failed');
    expect(fixture.nativeElement.querySelector('form')).toBeNull();
  });
});
