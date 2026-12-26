/**
 * @file attributes.models.ts
 * @path src/app/apps/shop/admin/attributes/attributes.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Attributes of the variants (colour, size): types and the combinations of their values.
 * @dependencies translations.ts
 */

import type { Translations } from '../shared/translations';

/** A value of an attribute. */
export interface AttributeValue { id?: number; name: string; translations?: Translations; }

/** An attribute with its values in their order (ShopAttributeResource of the API). */
export interface ShopAttribute { id: number; name: string; translations?: Translations; values: AttributeValue[]; }

/** Cached choice of the attributes in the form of a product. */
export const ATTRIBUTES_CACHE_KEY = 'shop-products:attributes';
/** Most attributes of one product (ShopProductVariant::VALUE_FIELDS of the API). */
export const MAX_ATTRIBUTES = 3;

/** A combination of values: attribute id => value id. */
export type ValueChoice = Record<number, number | null | undefined>;

/**
 * @description All combinations of the ticked values (black M, black L, white M …).
 * @param attributes Attributes of the product.
 * @param ticked Ticked values by the attribute; one without a ticked value is left out.
 * @returns Combinations with the name of the variant ("Black - M").
 */
export function combinations(attributes: ShopAttribute[], ticked: Record<number, number[] | undefined>): { name: string; values: ValueChoice }[] {
  const used = attributes.filter(attribute => ticked[attribute.id]?.length);
  if (!used.length) return [];
  return used.reduce<{ name: string; values: ValueChoice }[]>((rows, attribute) => rows.flatMap(row => attribute.values
    .filter(value => ticked[attribute.id]!.includes(value.id!))
    .map(value => ({ name: row.name ? `${row.name} - ${value.name}` : value.name, values: { ...row.values, [attribute.id]: value.id } }))), [{ name: '', values: {} }]);
}

/** @description Whether two variants have the same values of the attributes. */
export function sameValues(attributes: ShopAttribute[], a: ValueChoice | undefined, b: ValueChoice | undefined): boolean {
  return attributes.every(attribute => (a?.[attribute.id] ?? null) === (b?.[attribute.id] ?? null));
}
