/**
 * @file stocktakes.models.ts
 * @path src/app/apps/shop/admin/stocktakes/stocktakes.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Types of the stock-taking and the selection of the items shown while counting.
 * @dependencies badge-tones.ts, API shop/stocktakes (ShopStocktakeController)
 */

import type { BadgeTones } from '../../../../admin/components/builders/badge-tones';

/** One item of a stock-taking. */
export interface StocktakeItem {
  id: number;
  product_name: string;
  variant_name: string | null;
  sku: string | null;
  /** Code of the package. */
  ean?: string | null;
  /** Found pieces, null = not counted yet. */
  counted: number | null;
  /** Pieces by the system when it was counted (only of a counted item). */
  expected: number | null;
  difference: number | null;
}

/** A stock-taking as the API returns it. */
export interface Stocktake {
  id: number;
  name: string;
  /** Counted place. */
  warehouse?: { id: number; name: string };
  status: string;
  status_label?: string;
  note: string | null;
  items_count: number;
  counted_count: number;
  difference_count: number;
  closed_at: string | null;
  created_at: string;
  items?: StocktakeItem[];
}

/** States (ShopStocktake::STATUSES) with their tones. */
export const STOCKTAKE_STATUSES = ['open', 'closed', 'canceled'];
export const STOCKTAKE_TONES: BadgeTones = { open: 'warning', closed: 'success', canceled: 'neutral' };

/** Items shown while counting. */
export type StocktakeView = 'all' | 'uncounted' | 'differences';

/**
 * @description Items of a view that match the search in the name, the variant and the codes (all words, any case).
 * @param items All items.
 * @param view Chosen view.
 * @param search Text of the search.
 */
export function visibleItems(items: StocktakeItem[], view: StocktakeView, search: string): StocktakeItem[] {
  const words = search.toLocaleLowerCase('cs').split(/\s+/).filter(Boolean);
  return items.filter(item => {
    if (view === 'uncounted' && item.counted !== null) return false;
    if (view === 'differences' && !item.difference) return false;
    const text = `${item.product_name} ${item.variant_name ?? ''} ${item.sku ?? ''} ${item.ean ?? ''}`.toLocaleLowerCase('cs');
    return words.every(word => text.includes(word));
  });
}
