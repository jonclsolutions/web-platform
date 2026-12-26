<?php

/**
 * @file StockPlaces.php
 * @path app/Apps/Shop/Support/StockPlaces.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Pieces for sale in the single warehouses and stores. The total is in the product / the variant; what lies outside the main warehouse is in
 *   shop_warehouse_stock and the rest is in the main one - so the sum always fits the total.
 * @dependencies ShopWarehouse, shop_warehouse_stock; changed only by Stock
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopWarehouse;
use Illuminate\Support\Facades\DB;

final class StockPlaces
{
    /** @description Table of the pieces outside the main warehouse. */
    public const TABLE = 'shop_warehouse_stock';

    /**
     * @description Pieces of an item by the place, in the order the places are used.
     * @param int $productId Product.
     * @param int|null $variantId Variant.
     * @param int $total Pieces for sale altogether.
     * @return array<int, int> Id of the warehouse, 0 = the main one => pieces.
     */
    public static function of(int $productId, ?int $variantId, int $total): array
    {
        $stored = DB::table(self::TABLE)->where(['product_id' => $productId, 'variant_id' => (int) $variantId])->pluck('pieces', 'warehouse_id');
        $pieces = [];
        foreach (ShopWarehouse::places() as $place) {
            $pieces[(int) $place->reference()] = $place->is_main ? $total - (int) $stored->sum() : (int) ($stored[$place->id] ?? 0);
        }

        return $pieces;
    }

    /**
     * @description Adds or takes pieces of a place; for the main one there is nothing to write.
     * @param int $warehouseId Warehouse, 0 = the main one.
     * @param int $productId Product.
     * @param int|null $variantId Variant.
     * @param int $pieces Pieces added (negative = taken).
     * @return void
     */
    public static function add(int $warehouseId, int $productId, ?int $variantId, int $pieces): void
    {
        if ($warehouseId === 0 || $pieces === 0) {
            return;
        }
        $key = ['warehouse_id' => $warehouseId, 'product_id' => $productId, 'variant_id' => (int) $variantId];
        DB::table(self::TABLE)->insertOrIgnore($key + ['pieces' => 0]);
        DB::table(self::TABLE)->where($key)->increment('pieces', $pieces);
    }

    /**
     * @description Divides pieces to be taken among the places: from the first ones that have them.
     * @param array<int, int> $have Place => pieces there (of()).
     * @param int $pieces Pieces to take.
     * @return array<int, int> Place => pieces.
     */
    public static function spread(array $have, int $pieces): array
    {
        $taken = [];
        foreach ($have as $place => $there) {
            $part = min(max(0, $there), $pieces);
            if ($part > 0) {
                $taken[$place] = $part;
                $pieces -= $part;
            }
        }

        return $taken;
    }
}
