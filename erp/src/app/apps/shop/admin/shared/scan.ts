/**
 * @file scan.ts
 * @path src/app/apps/shop/admin/shared/scan.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Codes read by a scanner (or typed): the check digit, a scanner on the Czech keyboard, and finding the goods.
 * @dependencies None
 */

/** Goods with their codes. */
export interface CodedGoods { sku?: string | null; ean?: string | null; }

/** Digits the keys of the Czech keyboard give without Shift - a scanner "types" on it like a person. */
const CZECH_KEYS: Record<string, string> = { '+': '1', 'ě': '2', 'š': '3', 'č': '4', 'ř': '5', 'ž': '6', 'ý': '7', 'á': '8', 'í': '9', 'é': '0' };

/**
 * @description The code a scanner read: without spaces, with digits even when the computer has the Czech keyboard.
 * @param text Text of the field.
 */
export function scannedCode(text: string): string {
  const code = text.trim();
  return code && [...code.toLowerCase()].every(key => key in CZECH_KEYS) ? [...code.toLowerCase()].map(key => CZECH_KEYS[key]).join('') : code;
}

/** @description Whether an EAN has a possible length and the right check digit (Support/Ean of the API). */
export function isValidEan(text: string): boolean {
  const code = text.replace(/[\s-]+/g, '');
  if (!/^(\d{8}|\d{12,14})$/.test(code)) return false;
  const sum = [...code.slice(0, -1)].reverse().reduce((all, digit, index) => all + Number(digit) * (index % 2 ? 1 : 3), 0);
  return (10 - (sum % 10)) % 10 === Number(code.at(-1));
}

/** @description Whether the goods have the code: the EAN (12 digits = the same 13 with a zero in front) or the code of the shop. */
export function hasCode(goods: CodedGoods, code: string): boolean {
  const digits = (text: string) => (/^\d+$/.test(text) ? text.padStart(14, '0') : text.toLowerCase());
  return !!code && ((!!goods.ean && digits(goods.ean) === digits(code)) || goods.sku?.trim().toLowerCase() === code.toLowerCase());
}

/**
 * @description The goods a code belongs to. Variants without their own SKU share the one of the product - such a code does not say which one it is.
 * @param goods All goods.
 * @param code Read code.
 * @returns The goods, null = nobody has the code, 'ambiguous' = more of them have it.
 */
export function findByCode<T extends CodedGoods>(goods: T[], code: string): T | null | 'ambiguous' {
  const found = goods.filter(item => hasCode(item, code));
  return found.length > 1 ? 'ambiguous' : found[0] ?? null;
}
