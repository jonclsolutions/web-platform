/**
 * @file company-ids.ts
 * @path src/app/apps/shop/shared/company-ids.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Check digit of a Czech and a Slovak IČO, the same as in the API (App\Apps\Shop\Support\CompanyIds).
 * @dependencies None (pure function).
 */

/**
 * @description Whether a text is a Czech or a Slovak IČO: eight digits, the last one checks the others (weights 8-2, remainder by 11).
 * @param ico Digits without spaces.
 */
export function isIco(ico: string): boolean {
  if (!/^\d{8}$/.test(ico)) return false;
  const sum = [...ico.slice(0, 7)].reduce((total, digit, index) => total + Number(digit) * (8 - index), 0);
  return (11 - (sum % 11)) % 10 === Number(ico[7]);
}
