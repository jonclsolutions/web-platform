<?php

/**
 * @file StockOverview.php
 * @path app/Apps/Shop/Services/StockOverview.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Stock of everything that is sold: a row per variant, or per product without variants, with the pieces
 *   for sale, the pieces set aside for orders that have not left yet and their sum - what really lies in
 *   the warehouse.
 * @note `stock_quantity` in the database are the pieces for sale: an order takes them at once.
 * @dependencies ShopProduct, ShopOrder
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopPurchaseOrder;
use Illuminate\Database\Eloquent\Builder;

final class StockOverview
{
    /** @description Pieces for sale of a row. */
    public const AVAILABLE = 'COALESCE(v.stock_quantity, shop_products.stock_quantity)';

    /** @description Whether a row has low stock: its own level, or the level of the whole product. */
    private const LOW = '(shop_products.stock_quantity <= shop_products.stock_warning_level OR (v.id IS NOT NULL AND v.stock_quantity <= COALESCE(v.stock_warning_level, 0)))';

    /**
     * @description Query of the rows: key ("v12" / "p5"), product_id, variant_id, names, codes (sku, ean), available, reserved, on_the_way,
     *   warning_level, low, is_active, supplier_id.
     * @return Builder<ShopProduct>
     */
    public static function query(): Builder
    {
        return ShopProduct::query()
            ->leftJoin('shop_product_variants as v', fn ($join) => $join->on('v.product_id', '=', 'shop_products.id')->whereNull('v.deleted_at'))
            ->select(['shop_products.id as product_id', 'v.id as variant_id', 'shop_products.name as product_name', 'v.variant_name', 'shop_products.is_active', 'shop_products.supplier_id'])
            ->selectRaw('COALESCE(v.sku_variant, shop_products.sku) AS sku')
            // The code of the product says nothing about which of its variants it is.
            ->selectRaw('CASE WHEN v.id IS NULL THEN shop_products.ean ELSE v.ean END AS ean')
            ->selectRaw(self::AVAILABLE . ' AS available')
            ->selectRaw('CASE WHEN v.id IS NULL THEN shop_products.stock_warning_level ELSE COALESCE(v.stock_warning_level, 0) END AS warning_level')
            ->selectRaw('CASE WHEN ' . self::LOW . ' THEN 1 ELSE 0 END AS low')
            ->selectRaw('(' . self::reservedSql() . ') AS reserved', ShopOrder::AWAITING_STATES)
            ->selectRaw('(' . self::onTheWaySql() . ') AS on_the_way', ShopPurchaseOrder::OPEN);
    }

    /**
     * @description Only the rows with low stock of products on sale.
     * @param Builder $query query().
     * @return Builder
     */
    public static function low(Builder $query): Builder
    {
        return $query->where('shop_products.is_active', true)->whereRaw(self::LOW);
    }

    /**
     * @description Only the rows with a code: the EAN (zeros in front do not matter, 12 digits are the same code as 13) or the SKU.
     * @param Builder $query query().
     * @param string $code Read code.
     * @return Builder
     */
    public static function withCode(Builder $query, string $code): Builder
    {
        $digits = ctype_digit($code) ? ltrim($code, '0') : '';
        $eans = $digits === '' ? [] : array_values(array_unique(array_map(fn (int $length) => str_pad($digits, $length, '0', STR_PAD_LEFT), [8, 12, 13, 14])));

        return $query->where(function ($q) use ($code, $eans) {
            $q->whereRaw('LOWER(COALESCE(v.sku_variant, shop_products.sku)) = ?', [mb_strtolower($code)]);
            if ($eans) {
                $q->orWhereRaw('CASE WHEN v.id IS NULL THEN shop_products.ean ELSE v.ean END IN (' . implode(', ', array_fill(0, count($eans), '?')) . ')', $eans);
            }
        });
    }

    /**
     * @description One row.
     * @param int $productId Product id.
     * @param int|null $variantId Variant id, null = a product without variants.
     * @return ShopProduct|null Null = unknown, or a product that is sold only by its variants.
     */
    public static function row(int $productId, ?int $variantId): ?ShopProduct
    {
        return self::query()->where('shop_products.id', $productId)
            ->when($variantId, fn ($query) => $query->where('v.id', $variantId), fn ($query) => $query->whereNull('v.id'))->first();
    }

    /**
     * @description Pieces of the row held by orders that wait for the shop (OrderStock; an order in the trash
     *   gave its pieces back) without the ones that have already left in a parcel (OrderParcels).
     * @return string SQL with one parameter per state of ShopOrder::AWAITING_STATES.
     */
    private static function reservedSql(): string
    {
        $states = implode(', ', array_fill(0, count(ShopOrder::AWAITING_STATES), '?'));

        $sent = '(SELECT COALESCE(SUM(si.quantity), 0) FROM shop_shipment_items si WHERE si.order_item_id = oi.id)';
        $back = '(oi.restocked_quantity + oi.discarded_quantity)';

        // What came back from the customer was in a parcel - it is not counted twice.
        return "SELECT COALESCE(SUM(oi.quantity - CASE WHEN {$sent} > {$back} THEN {$sent} ELSE {$back} END), 0) FROM shop_order_items oi JOIN shop_orders o ON o.id = oi.order_id
            WHERE o.status IN ({$states}) AND o.deleted_at IS NULL AND oi.product_id = shop_products.id AND COALESCE(oi.product_variant_id, 0) = COALESCE(v.id, 0)";
    }

    /**
     * @description Pieces of the row ordered at the suppliers that have not come yet.
     * @return string SQL with one parameter per state of ShopPurchaseOrder::OPEN.
     */
    private static function onTheWaySql(): string
    {
        $states = implode(', ', array_fill(0, count(ShopPurchaseOrder::OPEN), '?'));

        return "SELECT COALESCE(SUM(CASE WHEN pi.quantity > pi.received THEN pi.quantity - pi.received ELSE 0 END), 0) FROM shop_purchase_order_items pi
            JOIN shop_purchase_orders po ON po.id = pi.purchase_order_id
            WHERE po.status IN ({$states}) AND pi.product_id = shop_products.id AND COALESCE(pi.variant_id, 0) = COALESCE(v.id, 0)";
    }
}
