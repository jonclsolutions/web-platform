<?php

/**
 * @file PickupStores.php
 * @path app/Apps/Shop/Services/PickupStores.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Picking an order up in a store of the shop: the stores a customer chooses from, whether the goods are there, and the store written to the order.
 * @dependencies ShopWarehouse, StockPlaces, ShopShippingMethod
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Support\StockPlaces;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PickupStores
{
    /** @description All goods of the cart are in the store / a part of them / nothing. */
    public const ALL = 'all';
    public const PART = 'part';
    public const NONE = 'none';

    /**
     * @description The stores with the state of the goods of a cart. Numbers of pieces are never told.
     * @param array<int, array<string, mixed>> $lines Lines of OrderPricing (product, variant, quantity).
     * @return array<int, array{id: int, name: string, address: ?string, opening_hours: ?string, phone: ?string, stock: string}>
     */
    public static function forCart(array $lines): array
    {
        $stores = ShopWarehouse::pickupStores();
        if ($stores->isEmpty()) {
            return [];
        }
        $needs = [];
        $stored = self::stored(array_column($lines, 'product_id'));
        foreach ($lines as $line) {
            if ($goods = $line['variant'] ?? $line['product']) {
                $key = ($line['variant'] ?? null ? 'v' : 'p') . $goods->id;
                $needs[$key] = ['pieces' => ($needs[$key]['pieces'] ?? 0) + (int) $line['quantity'], 'places' => self::placesOf($goods, $stored)];
            }
        }

        return $stores->map(function (ShopWarehouse $store) use ($needs) {
            $place = (int) $store->reference();
            $there = collect($needs)->map(fn (array $need) => $need['places'][$place] ?? 0);
            $stock = match (true) {
                $needs !== [] && collect($needs)->every(fn (array $need) => ($need['places'][$place] ?? 0) >= $need['pieces']) => self::ALL,
                $there->max() > 0 => self::PART,
                default           => self::NONE,
            };

            return self::card($store) + ['stock' => $stock];
        })->values()->all();
    }

    /**
     * @description The stores and in which of them a product (by its variants) is.
     * @param ShopProduct $product The product with its variants.
     * @return array<int, array<string, mixed>> card() + product: is the product there (without variants), variants: ids of the variants that are there.
     */
    public static function forProduct(ShopProduct $product): array
    {
        $stores = ShopWarehouse::pickupStores();
        if ($stores->isEmpty()) {
            return [];
        }
        $stored = self::stored([$product->id]);
        $variants = $product->variants->mapWithKeys(fn (ShopProductVariant $variant) => [$variant->id => self::placesOf($variant, $stored)]);
        $own = $variants->isEmpty() ? self::placesOf($product, $stored) : [];

        return $stores->map(fn (ShopWarehouse $store) => self::card($store) + [
            'in_stock' => $variants->isEmpty() ? ($own[(int) $store->reference()] ?? 0) > 0 : $variants->contains(fn (array $places) => ($places[(int) $store->reference()] ?? 0) > 0),
            'variants' => $variants->filter(fn (array $places) => ($places[(int) $store->reference()] ?? 0) > 0)->keys()->all(),
        ])->values()->all();
    }

    /**
     * @description What is written to an order: the store and its name with the address as they are now.
     * @param ShopShippingMethod|null $shipping Shipping method of the order.
     * @param int|null $id Chosen store.
     * @return array{pickup_warehouse_id: int|null, pickup_point?: string} Without a store nothing but the empty id.
     */
    public static function fields(?ShopShippingMethod $shipping, ?int $id): array
    {
        $store = $shipping?->shipping_type === ShopShippingMethod::STORE_PICKUP && $id ? ShopWarehouse::withTrashed()->find($id) : null;

        return $store ? ['pickup_warehouse_id' => $store->id, 'pickup_point' => mb_substr(implode(', ', array_filter([$store->name, $store->address])), 0, 255)] : ['pickup_warehouse_id' => null];
    }

    /**
     * @description What a customer sees about a store.
     * @param ShopWarehouse $store The store.
     * @return array{id: int, name: string, address: ?string, opening_hours: ?string, phone: ?string}
     */
    public static function card(ShopWarehouse $store): array
    {
        return $store->only(['id', 'name', 'address', 'opening_hours', 'phone']);
    }

    /**
     * @description Pieces outside the main warehouse of some products, read at once - a page has many variants.
     * @param array<int, int|null> $productIds Products.
     * @return Collection<string, Collection<int, int>> "product-variant" => warehouse => pieces.
     */
    private static function stored(array $productIds): Collection
    {
        return DB::table(StockPlaces::TABLE)->whereIn('product_id', array_filter($productIds))->get()
            ->groupBy(fn ($row) => "{$row->product_id}-{$row->variant_id}")->map(fn (Collection $rows) => $rows->pluck('pieces', 'warehouse_id'));
    }

    /**
     * @description Pieces of goods by the place; the main warehouse (0) has the rest of the total.
     * @param ShopProduct|ShopProductVariant $goods The goods.
     * @param Collection<string, Collection<int, int>> $stored stored().
     * @return array<int, int>
     */
    private static function placesOf(ShopProduct|ShopProductVariant $goods, Collection $stored): array
    {
        $there = $stored->get($goods instanceof ShopProductVariant ? "{$goods->product_id}-{$goods->id}" : "{$goods->id}-0", collect());

        return $there->all() + [0 => (int) $goods->stock_quantity - (int) $there->sum()];
    }
}
