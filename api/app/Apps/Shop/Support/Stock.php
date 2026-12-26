<?php

/**
 * @file Stock.php
 * @path app/Apps/Shop/Support/Stock.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The one place that moves pieces of a stored product or variant (orders, cancellations,
 *   returns, receipts and corrections): the row is locked, the stock never falls below zero, the sum
 *   of a product with variants follows and every change is written to the book of movements.
 * @note Always a difference, never an absolute number: a number read minutes ago would return the
 *   pieces sold meanwhile. Call it inside the transaction of the change it belongs to.
 * @dependencies ShopProduct, ShopProductVariant, ShopStockMovement, InsufficientStockException.
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Models\ShopStocktake;
use Illuminate\Support\Facades\DB;

/**
 * @description Changes the stock of a product or a variant by a number of pieces.
 */
final class Stock
{
    /**
     * @description Adds or takes pieces, also of goods in the trash: pieces of a canceled order are in the warehouse
     *   whether the goods are offered or not. Goods deleted for good are skipped (an old order of them can still be cancelled).
     * @param int $productId Product id.
     * @param int|null $variantId Variant id; null = the product itself.
     * @param int $pieces Pieces added (negative = taken out).
     * @param string $reason Why (ShopStockMovement::REASONS).
     * @param array{order_id?: int|null, unit_cost?: float|null, document?: string|null, note?: string|null} $details Details of the movement.
     * @return ShopStockMovement|null The movement, null = nothing changed.
     * @throws InsufficientStockException When fewer pieces are in stock than should be taken.
     */
    public static function change(int $productId, ?int $variantId, int $pieces, string $reason, array $details = []): ?ShopStockMovement
    {
        if ($pieces === 0) {
            return null;
        }

        return DB::transaction(function () use ($productId, $variantId, $pieces, $reason, $details) {
            $row = $variantId
                ? ShopProductVariant::withTrashed()->whereKey($variantId)->lockForUpdate()->first()
                : ShopProduct::withTrashed()->whereKey($productId)->lockForUpdate()->first();
            if (!$row) {
                return null;
            }
            // Only taking pieces out is refused - returning them is always possible.
            if ($pieces < 0 && $row->stock_quantity + $pieces < 0) {
                throw new InsufficientStockException(self::nameOf($row), max(0, (int) $row->stock_quantity));
            }

            $row->increment('stock_quantity', $pieces);
            if ($row instanceof ShopProductVariant) {
                ShopProductVariant::forceSyncParentStock($row->product_id);
            }
            $variant = $row instanceof ShopProductVariant ? $row : null;
            $product = $variant ? $variant->product()->withTrashed()->first() : $row;

            return ShopStockMovement::create([
                'product_id'   => $productId,
                'variant_id'   => $variant?->id,
                'product_name' => (string) $product?->name,
                'variant_name' => $variant?->variant_name,
                'sku'          => $variant?->sku_variant ?: $product?->sku,
                'pieces'       => $pieces,
                'stock_after'  => (int) $row->stock_quantity,
                'reason'       => $reason,
            ] + $details);
        });
    }

    /**
     * @description Deletes a variant (it can be restored): its pieces leave the book, so nobody looks for them later.
     * @param ShopProductVariant $variant The variant.
     * @return void
     */
    public static function deleteVariant(ShopProductVariant $variant): void
    {
        self::change($variant->product_id, $variant->id, -max(0, (int) $variant->fresh()->stock_quantity), ShopStockMovement::REMOVED);
        $variant->refresh()->delete();
    }

    /**
     * @description A deleted variant back with the pieces it had; pieces of orders canceled meanwhile are already there.
     * @param ShopProductVariant $variant The deleted variant.
     * @return void
     */
    public static function restoreVariant(ShopProductVariant $variant): void
    {
        $variant->restore();
        $last = ShopStockMovement::where('variant_id', $variant->id)->whereIn('reason', [ShopStockMovement::REMOVED, ShopStockMovement::RESTORED])->latest('id')->first();
        if ($last?->reason === ShopStockMovement::REMOVED) {
            self::change($variant->product_id, $variant->id, -$last->pieces, ShopStockMovement::RESTORED);
        }
    }

    /**
     * @description Pieces of a product that is getting its first variant: from now on only the variants have
     *   stock, so its own pieces leave the book.
     * @param ShopProduct $product The product.
     * @return void
     */
    public static function splitToVariants(ShopProduct $product): void
    {
        $own = (int) ShopProduct::whereKey($product->id)->value('stock_quantity');
        if ($own > 0 && !$product->variants()->exists()) {
            self::change($product->id, null, -$own, ShopStockMovement::SPLIT);
        }
    }

    /**
     * @description Pieces of a product without variants that wait in open orders - once it gets variants, they belong to one of them.
     * @param int $productId The product.
     * @return int
     */
    public static function waitingWithoutVariant(int $productId): int
    {
        return (int) DB::table('shop_order_items as i')->join('shop_orders as o', 'o.id', '=', 'i.order_id')
            ->where('i.product_id', $productId)->whereNull('i.product_variant_id')->whereNull('o.deleted_at')->whereIn('o.status', ShopOrder::AWAITING_STATES)->sum('i.quantity');
    }

    /**
     * @description Everything sold, ordered and being counted before the product got its variants belongs to one of them from now on: a
     *   canceled order or a return gives the pieces back to goods that are still sold. The names in the orders stay.
     * @param int $productId The product.
     * @param int $variantId The variant.
     * @return void
     */
    public static function giveLinesToVariant(int $productId, int $variantId): void
    {
        DB::table('shop_order_items')->where('product_id', $productId)->whereNull('product_variant_id')->update(['product_variant_id' => $variantId]);
        DB::table('shop_purchase_order_items')->where('product_id', $productId)->whereNull('variant_id')->update(['variant_id' => $variantId]);
        DB::table('shop_stocktake_items')->where('product_id', $productId)->whereNull('variant_id')
            ->whereIn('stocktake_id', DB::table('shop_stocktakes')->where('status', ShopStocktake::OPEN)->select('id'))->update(['variant_id' => $variantId]);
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
