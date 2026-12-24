/**
 * @file currency-prices.ts
 * @path src/app/apps/shop/admin/shared/currency-prices.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Prices in the other currencies of the shop, filled in by hand: fields of the generic form for every
 *   shown currency (`amount__CZK__base_price`) and their mapping from / to `currency_prices` of the API.
 * @dependencies InputDefinition, ColumnDefinition
 */

import { InputDefinition } from '../../../../shared/interfaces/input-definiton';

/** Base currency - its prices are the required fields of the forms. */
export const BASE_CURRENCY = 'EUR';

/** Currencies the shop supports (App\Apps\Shop\Support\Currencies::SUPPORTED). */
export const SHOP_CURRENCIES = ['EUR', 'CZK', 'PLN', 'HUF', 'RON', 'SEK', 'DKK'];

/** Prices by currency: one amount, or a group of amounts ({ CZK: { base_price: 99 } }). */
export type CurrencyPrices = Record<string, any>;

/** Name of the form field of an amount in a currency. */
const fieldName = (currency: string, amount: string) => `amount__${currency}__${amount}`;

/** Label without the base currency at its end ("Základní cena (EUR)" → "Základní cena"). */
const plainLabel = (label: string) => label.replace(/\s*\(?EUR\)?/, '').trim();

/**
 * @description The form with the amounts in the other shown currencies, each below the amount in EUR.
 * @param fields Fields of the form.
 * @param amounts Names of the fields that are amounts of money.
 * @param currencies Shown currencies other than the base one.
 */
export function withCurrencyFields(fields: InputDefinition[], amounts: string[], currencies: string[]): InputDefinition[] {
  return fields.flatMap(field => amounts.includes(field.column_name)
    ? [field, ...currencies.map(currency => ({
      ...field, column_name: fieldName(currency, field.column_name), label: `${plainLabel(field.label)} (${currency})`, required: false, placeholder: '', min: 0,
    }))]
    : [field]);
}

/**
 * @description Details with the amounts in the other shown currencies.
 * @param columns Columns of the details.
 * @param amounts Names of the amounts of money.
 * @param currencies Shown currencies other than the base one.
 */
export function withCurrencyDetails<T extends { key: string; displayName: string }>(columns: T[], amounts: string[], currencies: string[]): T[] {
  return columns.flatMap(column => amounts.includes(column.key)
    ? [column, ...currencies.map(currency => ({ ...column, key: fieldName(currency, column.key), displayName: `${plainLabel(column.displayName)} (${currency})` }))]
    : [column]);
}

/**
 * @description A record with its prices as plain fields for the form and the details.
 * @param record Record of the API with `currency_prices`.
 * @param amounts Names of the amounts; a single one is stored without its name ({ CZK: 20 }) when `single`.
 * @param single One amount per currency.
 */
export function spreadPrices<T>(record: T, amounts: string[], single = false): T {
  const fields: Record<string, unknown> = {};
  for (const [currency, value] of Object.entries((record as any)?.currency_prices ?? {})) {
    for (const amount of amounts) fields[fieldName(currency, amount)] = (single ? value : (value as any)?.[amount]) ?? null;
  }
  return { ...record, ...fields };
}

/**
 * @description The data to save: the plain fields put back into `currency_prices`. Prices of a currency that is
 *   not shown now are not in the form and stay as they were.
 * @param form Values of the form.
 * @param amounts Names of the amounts.
 * @param single One amount per currency.
 */
export function gatherPrices(form: any, amounts: string[], single = false): any {
  if (!Object.keys(form).some(name => name.startsWith('amount__'))) return form;
  const data = { ...form };
  const prices: CurrencyPrices = { ...(form.currency_prices ?? {}) };
  for (const key of Object.keys(form).filter(name => name.startsWith('amount__'))) {
    const [, currency, amount] = key.split('__');
    delete data[key];
    if (!amounts.includes(amount)) continue;
    const value = form[key] === '' || form[key] === null || form[key] === undefined ? null : Number(form[key]);
    prices[currency] = single ? value : { ...(prices[currency] ?? {}), [amount]: value };
  }
  return { ...data, currency_prices: prices };
}

/**
 * @description An amount of a record in a currency.
 * @param base Amount in EUR.
 * @param prices Prices in the other currencies.
 * @param currency Wanted currency.
 * @param amount Name of the amount in a group (none = one amount per currency).
 * @returns The amount, null = not filled in.
 */
export function amountIn(base: number | string | null | undefined, prices: CurrencyPrices | null | undefined, currency: string, amount?: string): number | null {
  const value = currency === BASE_CURRENCY ? base : amount ? prices?.[currency]?.[amount] : prices?.[currency];
  return value === null || value === undefined || value === '' ? null : Number(value);
}
