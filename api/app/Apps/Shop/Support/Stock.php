<?php

/**
 * @file Stock.php
 * @path app/Apps/Shop/Support/Stock.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The one place that moves pieces of a stored product or variant (orders of the
 *   administration, cancellations, returns and the stock field of the product form): the row is
 *   locked, the stock never falls below zero and the sum of a product with variants follows.
 * @note Always a difference, never an absolute number: a number read minutes ago would return the
 *   pieces sold meanwhile. Call it inside the transaction of the change it belongs to.
 * @dependencies ShopProduct, ShopProductVariant, InsufficientStockException.
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductVariant;
use Illuminate\Support\Facades\DB;

/**
 * @description Changes the stock of a product or a variant by a number of pieces.
 */
final class Stock
{
    /**
     * @description Adds or takes pieces. A product / variant that does not exist any more is
     *   skipped (an old order of a removed product can still be cancelled).
     * @param int $productId Product id.
     * @param int|null $variantId Variant id; null = the product itself.
     * @param int $pieces Pieces added (negative = taken out).
     * @return void
     * @throws InsufficientStockException When fewer pieces are in stock than should be taken.
     */
    public static function change(int $productId, ?int $variantId, int $pieces): void
    {
        if ($pieces === 0) {
            return;
        }

        DB::transaction(function () use ($productId, $variantId, $pieces) {
            $row = $variantId
                ? ShopProductVariant::whereKey($variantId)->lockForUpdate()->first()
                : ShopProduct::whereKey($productId)->lockForUpdate()->first();
            if (!$row) {
                return;
            }
            // Only taking pieces out is refused - returning them is always possible.
            if ($pieces < 0 && $row->stock_quantity + $pieces < 0) {
                throw new InsufficientStockException(self::nameOf($row), max(0, (int) $row->stock_quantity));
            }

            $row->increment('stock_quantity', $pieces);
            if ($row instanceof ShopProductVariant) {
                ShopProductVariant::forceSyncParentStock($row->product_id);
            }
        });
    }

    /**
     * @description Name of the product (with its variant) for the refusal.
     * @param ShopProduct|ShopProductVariant $row The locked row.
     * @return string
     */
    private static function nameOf(ShopProduct|ShopProductVariant $row): string
    {
        return $row instanceof ShopProductVariant
            ? trim(($row->product?->name ?? '') . " ({$row->variant_name})")
            : $row->name;
    }
}
