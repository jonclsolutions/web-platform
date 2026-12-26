/**
 * @file unit-price.ts
 * @path src/app/apps/shop/public/components/unit-price.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Price of a unit of packed goods ("99,60 Kč za 100 ml") from the contents of the package.
 * @dependencies Support/UnitPrice of the API
 */

/** How much of the entered contents a unit is (UnitPrice::UNITS of the API). */
const UNITS: Record<string, number> = { kg: 1000, '100g': 100, l: 1000, '100ml': 100, m: 1, m2: 1, m3: 1, pc: 1, dose: 1 };

/**
 * @description Price of a unit.
 * @param price Price of the package.
 * @param unit Code of the unit.
 * @param contents Contents of the package (grams, millilitres, pieces…).
 * @returns The price, null = not told, or the same as the price of the package.
 */
export function unitPrice(price: number, unit: string | null | undefined, contents: number | null | undefined): number | null {
  const size = unit ? UNITS[unit] : undefined;
  return size && contents && contents > 0 && price > 0 && contents !== size ? (price * size) / contents : null;
}
