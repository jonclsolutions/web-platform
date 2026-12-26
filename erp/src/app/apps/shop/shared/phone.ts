/**
 * @file phone.ts
 * @path src/app/apps/shop/shared/phone.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Check of a phone number typed in the checkout, the same as in the API (App\Apps\Shop\Support\Phone), which also writes it with
 *   the code of the country.
 * @dependencies None (pure function).
 */

/**
 * @description Whether a text is a phone number: with a country code 8-15 digits, a Czech and a Slovak one nine digits after the code.
 * @param phone Typed number ("777 111 222", "00420 777 111 222", "0901/234 567").
 * @param country Country the number is from when it has no code.
 */
export function isValidPhone(phone: string, country: string): boolean {
  const number = phone.replace(/[\s().\/-]+/g, '').replace(/^00/, '+');
  if (number.startsWith('+')) return /^\+(42[01]\d{9}|(?!42[01])[1-9]\d{7,14})$/.test(number);
  const national = country === 'IT' ? number : number.replace(/^0/, '');
  return country === 'CZ' || country === 'SK' ? /^(42[01])?\d{9}$/.test(national) : /^\d{6,12}$/.test(national);
}
