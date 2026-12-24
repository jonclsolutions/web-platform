/**
 * @file currency-prices.spec.ts
 * @path src/app/apps/shop/admin/shared/currency-prices.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the prices in the other currencies in the forms of the shop.
 * @dependencies currency-prices.ts
 */

import { amountIn, gatherPrices, spreadPrices, withCurrencyDetails, withCurrencyFields } from './currency-prices';

describe('currency-prices', () => {
  const amounts = ['base_price', 'cod_price'];

  /**
   * @description Every amount gets an optional field per shown currency right below the one in EUR.
   * @input Fields name and base_price (EUR), currencies CZK, PLN; the same for details; no currencies.
   * @output 4 fields, label "Price (CZK)", not required; details keys; unchanged fields.
   */
  it('adds fields per currency', () => {
    const fields = [{ column_name: 'name', label: 'Name', type: 'text' }, { column_name: 'base_price', label: 'Price (EUR)', type: 'number', required: true }];
    const all = withCurrencyFields(fields, amounts, ['CZK', 'PLN']);
    expect(all.map(f => f.column_name)).toEqual(['name', 'base_price', 'amount__CZK__base_price', 'amount__PLN__base_price']);
    expect([all[2].label, all[2].required]).toEqual(['Price (CZK)', false]);
    expect(withCurrencyDetails([{ key: 'base_price', displayName: 'Price EUR' }], amounts, ['CZK'])[1]).toEqual({ key: 'amount__CZK__base_price', displayName: 'Price (CZK)' });
    expect(withCurrencyFields(fields, amounts, [])).toEqual(fields);
  });

  /**
   * @description The prices go to plain fields and back; an emptied one is null, a hidden currency keeps its prices.
   * @input CZK { base_price 99, cod_price 30 }, PLN stored but not in the form; cod_price emptied; one amount per currency.
   * @output CZK { 99, null }, PLN unchanged, no plain fields left; { CZK: 20 } → { CZK: 25 }; a form without them unchanged.
   */
  it('maps the prices from and to the API', () => {
    const record = spreadPrices({ id: 1, currency_prices: { CZK: { base_price: 99, cod_price: 30 }, PLN: { base_price: 20 } } } as any, amounts);
    expect(record['amount__CZK__cod_price']).toBe(30);
    const form: any = { ...record, amount__CZK__cod_price: '' };
    delete form.amount__PLN__base_price; delete form.amount__PLN__cod_price;
    expect(gatherPrices(form, amounts)).toEqual({ id: 1, currency_prices: { CZK: { base_price: 99, cod_price: null }, PLN: { base_price: 20 } } });
    const single: any = spreadPrices({ currency_prices: { CZK: 20 } }, ['price'], true);
    expect(single.amount__CZK__price).toBe(20);
    expect(gatherPrices({ ...single, amount__CZK__price: '25' }, ['price'], true)).toEqual({ currency_prices: { CZK: 25 } });
    expect(gatherPrices({ id: 3 }, amounts)).toEqual({ id: 3 });
  });

  /**
   * @description An amount in a currency.
   * @input EUR; CZK in a group; CZK alone; a missing one.
   * @output 5; 99; 20; null.
   */
  it('reads an amount', () => {
    expect([amountIn('5', null, 'EUR'), amountIn(5, { CZK: { base_price: 99 } }, 'CZK', 'base_price'), amountIn(5, { CZK: 20 }, 'CZK'), amountIn(5, {}, 'CZK')]).toEqual([5, 99, 20, null]);
  });
});
