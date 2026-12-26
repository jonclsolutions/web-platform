/**
 * @file stock.models.ts
 * @path src/app/apps/shop/admin/stock/stock.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Types and rules of the stock shared by the pages Stock and Stock movements: a row of the overview, a
 *   movement, the reasons with their tones and the checks of the entered pieces.
 * @dependencies badge-tones.ts, API shop/stock (ShopStockController)
 */

import type { BadgeTones } from '../../../../admin/components/builders/badge-tones';
import type { AdminLocalizationService } from '../../../../core/services/admin-localization.service';

/** A product without variants, or one variant. */
export interface StockItem {
  /** "p5" = product 5, "v12" = variant 12. */
  id: string;
  product_id: number;
  variant_id: number | null;
  product_name: string;
  variant_name: string | null;
  sku: string | null;
  /** Code of the package. */
  ean?: string | null;
  /** Pieces for sale. */
  available: number;
  /** Pieces of orders that have not left yet. */
  reserved: number;
  /** Pieces that really lie in the warehouse = available + reserved. */
  physical: number;
  /** Pieces ordered at the suppliers that have not come yet. */
  on_the_way: number;
  warning_level: number;
  low: boolean;
  is_active: boolean;
  state?: string;
  state_label?: string;
}

/** A row of the book of movements. */
export interface StockMovement {
  id: number;
  product_id: number;
  variant_id: number | null;
  product_name: string;
  variant_name: string | null;
  sku: string | null;
  pieces: number;
  stock_after: number;
  reason: string;
  reason_label?: string;
  order_id: number | null;
  order_number: string | null;
  unit_cost: number | null;
  document: string | null;
  note: string | null;
  created_at: string;
  /** Where it happened. */
  warehouse?: { id: number; name: string };
}

/** Pieces of an item in one warehouse. */
export interface StockPlace {
  id: number;
  name: string;
  available: number;
  reserved: number;
}

/** Reasons of the movements (ShopStockMovement::REASONS). */
export const STOCK_REASONS = ['opening', 'receipt', 'correction', 'damage', 'loss', 'order', 'release', 'return', 'split', 'inventory', 'removed', 'restored', 'transfer'];

/** Reasons entered in the window of an item (a receipt has its own window). */
export const ITEM_REASONS = ['correction', 'damage', 'loss'];

/** Tones of the reasons: goods came in / left with an order / were lost. */
export const STOCK_REASON_TONES: BadgeTones = {
  receipt: 'success', return: 'success', release: 'info', order: 'neutral', opening: 'neutral', split: 'neutral', removed: 'warning', restored: 'info',
  correction: 'warning', inventory: 'info', transfer: 'info', damage: 'danger', loss: 'danger',
};

/** Highest number of pieces of one movement - the same limit as the API. */
export const MAX_PIECES = 100000;

/** @description Translated name of a reason. */
export function reasonLabel(i18n: AdminLocalizationService, reason: string): string {
  return i18n.getValue(`shop-stock-movements.reason_${reason}`);
}

/** @description Name of the goods with the variant. */
export function stockItemName(item: Pick<StockItem, 'product_name' | 'variant_name'>): string {
  return item.variant_name ? `${item.product_name} – ${item.variant_name}` : item.product_name;
}

/** @description Pieces with their sign ("+5", "−2"). */
export function signedPieces(pieces: number): string {
  return pieces > 0 ? `+${pieces}` : String(pieces).replace('-', '−');
}

/**
 * @description Whether the pieces of a movement can be sent: a whole number within the limit; only a correction can
 *   take pieces out by a minus.
 * @param reason Reason of the movement.
 * @param pieces Entered value.
 */
export function validPieces(reason: string, pieces: unknown): boolean {
  if (typeof pieces !== 'number' || !Number.isInteger(pieces) || Math.abs(pieces) > MAX_PIECES) return false;
  return reason === 'correction' ? pieces !== 0 : pieces > 0;
}
