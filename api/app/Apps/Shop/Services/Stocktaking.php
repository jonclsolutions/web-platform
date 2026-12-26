<?php

/**
 * @file Stocktaking.php
 * @path app/Apps/Shop/Services/Stocktaking.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The course of a stock-taking: choosing the goods, storing what was found and writing the differences to the stock.
 * @note Pieces of orders that have not left yet lie in the warehouse as well, so they are counted too: expected =
 *   for sale + set aside (StockOverview).
 * @dependencies StockOverview, Stock, ShopStocktake, ShopStocktakeItem
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Models\ShopStocktake;
use App\Apps\Shop\Models\ShopStocktakeItem;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Support\Refusal;
use App\Apps\Shop\Support\Stock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Stocktaking
{
    /**
     * @description Starts a stock-taking of the chosen goods of a warehouse. Only one may be open there: the same goods in two of them would
     *   have their difference written twice.
     * @param array{name: string, note?: string|null, warehouse_id?: int|null, category_id?: int|null, supplier_id?: int|null, include_inactive?: bool, include_empty?: bool} $data Chosen goods; outside the
     *   main warehouse only the ones that should be there, unless include_empty.
     * @return ShopStocktake
     * @throws ValidationException Another one is open, or no goods match.
     */
    public static function start(array $data): ShopStocktake
    {
        return DB::transaction(function () use ($data) {
            $warehouse = ShopWarehouse::referenceOf($data['warehouse_id'] ?? null);
            if (ShopStocktake::where('status', ShopStocktake::OPEN)->where('warehouse_id', $warehouse)->lockForUpdate()->exists()) {
                throw Refusal::because('SHOP_STOCKTAKE_OPEN', 'name', 'Another stock-taking is open.');
            }
            $goods = StockOverview::query($warehouse)
                ->when($warehouse !== null && empty($data['include_empty']), fn ($query) => StockOverview::present($query, $warehouse))
                ->when($data['category_id'] ?? null, fn ($query, $id) => $query->inCategory((int) $id))
                ->when($data['supplier_id'] ?? null, fn ($query, $id) => $query->where('shop_products.supplier_id', $id))
                ->when(empty($data['include_inactive']), fn ($query) => $query->where('shop_products.is_active', true))
                ->orderBy('product_name')->orderBy('shop_products.id')->orderBy('v.id')->get();
            if ($goods->isEmpty()) {
                throw Refusal::because('SHOP_STOCKTAKE_NO_GOODS', 'category_id', 'No goods match the choice.');
            }

            $stocktake = ShopStocktake::create(['warehouse_id' => $warehouse, 'name' => $data['name'], 'note' => $data['note'] ?? null]);
            foreach ($goods->chunk(500) as $chunk) {
                ShopStocktakeItem::insert($chunk->map(fn ($row) => [
                    'stocktake_id' => $stocktake->id, 'product_id' => $row->product_id, 'variant_id' => $row->variant_id,
                    'product_name' => $row->product_name, 'variant_name' => $row->variant_name, 'sku' => $row->sku, 'ean' => $row->ean,
                ])->values()->all());
            }

            return $stocktake;
        });
    }

    /**
     * @description Stores what was found together with what the system says at this moment.
     * @param ShopStocktake $stocktake An open stock-taking.
     * @param int $itemId Item id.
     * @param int|null $counted Found pieces, null = not counted after all.
     * @return ShopStocktakeItem
     * @throws ValidationException It is not open any more, or the goods were deleted.
     */
    public static function count(ShopStocktake $stocktake, int $itemId, ?int $counted): ShopStocktakeItem
    {
        return DB::transaction(function () use ($stocktake, $itemId, $counted) {
            self::lockOpen($stocktake->id);
            $item = $stocktake->items()->whereKey($itemId)->lockForUpdate()->firstOrFail();
            if ($counted === $item->counted) {
                return $item; // the same number again must not move the time of the counting
            }
            $row = $counted === null ? null : StockOverview::row($item->product_id, $item->variant_id, $stocktake->warehouse_id);
            if ($counted !== null && !$row) {
                throw Refusal::because('SHOP_GOODS_DELETED', 'counted', 'The goods were deleted.');
            }
            $item->update([
                'counted'    => $counted,
                'expected'   => $row ? (int) $row->available + (int) $row->reserved : null,
                'counted_at' => $counted === null ? null : now(),
            ]);

            return $item;
        });
    }

    /**
     * @description Writes the differences to the stock and closes the stock-taking; items that were not counted stay as
     *   they are. All differences or none.
     * @param ShopStocktake $stocktake An open stock-taking.
     * @return array<int, array{item: string, missing: int, available: int}> Goods with more missing pieces than are for
     *   sale - the rest is promised to customers; [] = closed.
     * @throws ValidationException It is not open any more, or nothing was counted.
     */
    public static function close(ShopStocktake $stocktake): array
    {
        return DB::transaction(function () use ($stocktake) {
            $stocktake = self::lockOpen($stocktake->id);
            $items = $stocktake->items()->whereNotNull('counted')->orderBy('product_id')->orderBy('variant_id')->get();
            if ($items->isEmpty()) {
                throw Refusal::because('SHOP_STOCKTAKE_EMPTY', 'items', 'Nothing was counted.');
            }
            $changed = $items->filter(fn (ShopStocktakeItem $item) => $item->difference() !== 0);

            $refused = [];
            foreach ($changed as $item) {
                $available = (int) (StockOverview::row($item->product_id, $item->variant_id, $stocktake->warehouse_id)?->available ?? 0);
                if ($available + $item->difference() < 0) {
                    $refused[] = ['item' => trim("{$item->product_name} {$item->variant_name}"), 'missing' => -$item->difference(), 'available' => $available];
                }
            }
            if ($refused) {
                return $refused;
            }
            foreach ($changed as $item) {
                Stock::change($item->product_id, $item->variant_id, $item->difference(), ShopStockMovement::INVENTORY, ['document' => $stocktake->name, 'warehouse_id' => $stocktake->warehouse_id]);
            }
            $stocktake->update(['status' => ShopStocktake::CLOSED, 'closed_at' => now()]);

            return [];
        });
    }

    /**
     * @description Gives a stock-taking up - the stock does not change.
     * @param ShopStocktake $stocktake An open stock-taking.
     * @return void
     * @throws ValidationException It is not open any more.
     */
    public static function cancel(ShopStocktake $stocktake): void
    {
        DB::transaction(fn () => self::lockOpen($stocktake->id)->update(['status' => ShopStocktake::CANCELED, 'closed_at' => now()]));
    }

    /**
     * @description The locked stock-taking, only while it is open.
     * @param int $id Id.
     * @return ShopStocktake
     * @throws ValidationException
     */
    private static function lockOpen(int $id): ShopStocktake
    {
        $stocktake = ShopStocktake::whereKey($id)->lockForUpdate()->firstOrFail();
        if ($stocktake->status !== ShopStocktake::OPEN) {
            throw Refusal::because('SHOP_STOCKTAKE_CLOSED', 'status', 'The stock-taking is not open any more.');
        }

        return $stocktake;
    }
}
