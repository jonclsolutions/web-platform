<?php

/**
 * @file OrderSources.php
 * @path app/Apps/Shop/Services/OrderSources.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description From which warehouse the goods of an order are: the proposal at the order (one warehouse that has everything, otherwise as few parcels as possible) and
 *   the pieces set aside in the single warehouses.
 * @note Pieces of the main warehouse are not stored, they are the rest: waiting pieces of the line without the stored ones. A row disappears with its pieces - sent in a
 *   parcel, given back, returned.
 * @dependencies Stock, StockPlaces, ShopWarehouse, shop_order_item_sources
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Support\InsufficientStockException;
use App\Apps\Shop\Support\Refusal;
use App\Apps\Shop\Support\Stock;
use App\Apps\Shop\Support\StockPlaces;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class OrderSources
{
    /** @description Table of the pieces set aside outside the main warehouse. */
    private const TABLE = 'shop_order_item_sources';

    /**
     * @description Sets pieces of the lines aside, from the proposed places.
     * @param ShopOrder $order The order.
     * @param iterable<int, array{0: ShopOrderItem, 1: int}> $needs Lines with the pieces to take.
     * @return void
     * @throws InsufficientStockException Fewer pieces are for sale.
     */
    public static function take(ShopOrder $order, iterable $needs): void
    {
        $needs = collect($needs)->filter(fn (array $need) => $need[1] > 0 && $need[0]->product_id)->values();
        if ($needs->isEmpty()) {
            return;
        }
        $goods = $needs->map(fn (array $need) => "{$need[0]->product_id}-{$need[0]->product_variant_id}")->all();
        $have = [];
        foreach ($needs->groupBy(fn (array $need, int $i) => $goods[$i])->sortKeys() as $key => $same) {
            $have[$key] = Stock::places((int) $same[0][0]->product_id, self::variantOf($same[0][0]), $same->sum(1));
        }
        [$first, $rest] = self::atStore($order, $needs->pluck(1)->all(), $goods, $have);
        foreach (self::propose($rest, $goods, $have, self::usedBy($order, $needs->pluck(0)->filter(fn (ShopOrderItem $item) => $item->wasRecentlyCreated)->pluck('id')->all())) as $i => $parts) {
            foreach ($first[$i] as $place => $pieces) {
                $parts[$place] = ($parts[$place] ?? 0) + $pieces;
            }
            /** @var ShopOrderItem $item */
            $item = $needs[$i][0];
            foreach ($parts as $place => $pieces) {
                Stock::change((int) $item->product_id, self::variantOf($item), -$pieces, ShopStockMovement::ORDER, ['order_id' => $item->order_id, 'warehouse_id' => $place ?: null]);
                self::add($item->id, $place, $pieces);
            }
        }
    }

    /**
     * @description Goods the buyer picks up in a store are taken there first - as many as there are, the rest has to be brought.
     * @param ShopOrder $order The order.
     * @param array<int, int> $needs Pieces by line.
     * @param array<int, string> $goods Goods by line.
     * @param array<string, array<int, int>> $have By goods: place => pieces for sale; reduced by what is taken.
     * @return array{0: array<int, array<int, int>>, 1: array<int, int>} Taken by line (place => pieces), pieces still needed by line.
     */
    private static function atStore(ShopOrder $order, array $needs, array $goods, array &$have): array
    {
        $taken = array_fill_keys(array_keys($needs), []);
        if (!$order->pickup_warehouse_id) {
            return [$taken, $needs];
        }
        $store = (int) ShopWarehouse::referenceOf($order->pickup_warehouse_id);
        foreach ($needs as $i => $need) {
            $pieces = min($need, max(0, $have[$goods[$i]][$store] ?? 0));
            if ($pieces > 0) {
                $taken[$i][$store] = $pieces;
                $needs[$i] -= $pieces;
                $have[$goods[$i]][$store] -= $pieces;
            }
        }

        return [$taken, $needs];
    }

    /**
     * @description The goods of an order picked up in a store are there: everything that waited elsewhere was brought.
     * @param ShopOrder $order The order.
     * @return void
     */
    public static function gather(ShopOrder $order): void
    {
        if (!$order->pickup_warehouse_id) {
            return;
        }
        $store = (int) ShopWarehouse::referenceOf($order->pickup_warehouse_id);
        foreach (self::waiting($order->items()->get()) as $itemId => $places) {
            foreach ($places as $place => $pieces) {
                if ($place !== $store) {
                    self::add($itemId, $place, -$pieces);
                    self::add($itemId, $store, $pieces);
                }
            }
        }
    }

    /**
     * @description Somebody decided to send goods from another warehouse: the pieces return for sale in the first one and are set aside in the other.
     * @param ShopOrder $order The locked order with its lines.
     * @param int|null $from Warehouse the goods wait in, NULL = the main one.
     * @param int|null $to Warehouse they will be sent from.
     * @param array<int, int>|null $chosen Line id => pieces, null = everything that waits in the first one.
     * @return int Moved pieces.
     * @throws InsufficientStockException The other warehouse does not have them.
     * @throws \Illuminate\Validation\ValidationException The order does not wait any more, or nothing of it waits there.
     */
    public static function change(ShopOrder $order, ?int $from, ?int $to, ?array $chosen): int
    {
        if (!OrderStock::isOnSite($order->status)) {
            throw Refusal::because('SHOP_SOURCE_STATE', 'from', 'The goods of the order do not wait any more.');
        }
        $sum = 0;
        foreach (self::waiting($order->items) as $itemId => $places) {
            $pieces = min($places[(int) $from] ?? 0, $chosen === null ? PHP_INT_MAX : ($chosen[$itemId] ?? 0));
            if ($pieces <= 0) {
                continue;
            }
            /** @var ShopOrderItem $item */
            $item = $order->items->find($itemId);
            $goods = [(int) $item->product_id, self::variantOf($item)];
            Stock::change(...$goods, pieces: $pieces, reason: ShopStockMovement::RELEASE, details: ['order_id' => $order->id, 'warehouse_id' => $from]);
            Stock::change(...$goods, pieces: -$pieces, reason: ShopStockMovement::ORDER, details: ['order_id' => $order->id, 'warehouse_id' => $to]);
            self::add($itemId, (int) $from, -$pieces);
            self::add($itemId, (int) $to, $pieces);
            $sum += $pieces;
        }
        if ($sum === 0) {
            throw Refusal::because('SHOP_SOURCE_EMPTY', 'items', 'No such goods of the order wait in the warehouse.');
        }
        $order->touch();

        return $sum;
    }

    /**
     * @description Proposal: the first place that has everything (a place the order already uses goes first), otherwise the place that covers the most, then
     *   the next one.
     * @param array<int, int> $needs Pieces by line.
     * @param array<int, string> $goods Goods by line - more lines may have the same.
     * @param array<string, array<int, int>> $have By goods: place => pieces for sale, in the order the places are used.
     * @param array<int, int> $used Places the order already uses.
     * @return array<int, array<int, int>> By line: place => pieces; pieces nobody has are left out.
     */
    public static function propose(array $needs, array $goods, array $have, array $used = []): array
    {
        $places = array_keys(array_replace([], ...array_values($have)));
        $places = [...array_values(array_intersect($used, $places)), ...array_values(array_diff($places, $used))];
        $parts = array_fill_keys(array_keys($needs), []);
        while ($places && array_sum($needs) > 0) {
            $offers = [];
            foreach ($places as $place) {
                [$offer, $left] = [[], $have];
                foreach ($needs as $i => $need) {
                    $offer[$i] = min($need, max(0, $left[$goods[$i]][$place] ?? 0));
                    $left[$goods[$i]][$place] = ($left[$goods[$i]][$place] ?? 0) - $offer[$i];
                }
                $offers[$place] = $offer;
            }
            $covered = array_map(array_sum(...), $offers);
            $best = array_search(max($covered), $covered, true);
            foreach (array_filter($offers[$best]) as $i => $pieces) {
                $parts[$i][$best] = $pieces;
                $needs[$i] -= $pieces;
            }
            $places = array_values(array_diff($places, [$best]));
        }

        return $parts;
    }

    /**
     * @description Gives pieces of a line back to where they were set aside; the smallest part first, so that fewer parcels are left.
     * @param ShopOrderItem $item The line.
     * @param int $pieces Pieces given back.
     * @return void
     */
    public static function giveBack(ShopOrderItem $item, int $pieces): void
    {
        $places = self::waiting(collect([$item]))[$item->id];
        asort($places);
        $parts = StockPlaces::spread($places, $pieces);
        $parts[0] = ($parts[0] ?? 0) + $pieces - array_sum($parts);
        foreach (array_filter($parts) as $place => $part) {
            Stock::change((int) $item->product_id, self::variantOf($item), $part, ShopStockMovement::RELEASE, ['order_id' => $item->order_id, 'warehouse_id' => $place ?: null]);
            self::add($item->id, $place, -$part);
        }
    }

    /**
     * @description Pieces of the lines set aside in the single places and not sent in a parcel yet.
     * @param Collection<int, ShopOrderItem> $items Lines of one or more orders.
     * @return array<int, array<int, int>> Line id => place (0 = the main one) => pieces above zero.
     */
    public static function waiting(Collection $items): array
    {
        $ids = $items->pluck('id')->all();
        $stored = DB::table(self::TABLE)->whereIn('order_item_id', $ids)->where('pieces', '>', 0)->orderBy('warehouse_id')->get()->groupBy('order_item_id');
        $sent = DB::table('shop_shipment_items')->whereIn('order_item_id', $ids)->groupBy('order_item_id')->selectRaw('order_item_id, SUM(quantity) AS pieces')->pluck('pieces', 'order_item_id');

        return $items->mapWithKeys(function (ShopOrderItem $item) use ($stored, $sent) {
            $places = ($stored[$item->id] ?? collect())->mapWithKeys(fn ($row) => [(int) $row->warehouse_id => (int) $row->pieces]);
            // What came back was in a parcel, it is not counted twice.
            $main = (int) $item->quantity - max((int) ($sent[$item->id] ?? 0), (int) $item->restocked_quantity + (int) $item->discarded_quantity) - $places->sum();

            return [$item->id => ($main > 0 ? [0 => $main] : []) + $places->all()];
        })->all();
    }

    /**
     * @description What of an order waits in which warehouse.
     * @param ShopOrder $order The order with its lines.
     * @return array<int, array{id: int, name: string, items: array<int, array{id: int, pieces: int}>}> [] = one warehouse only, or nothing waits.
     */
    public static function overview(ShopOrder $order): array
    {
        $places = ShopWarehouse::places();
        if ($places->count() < 2 || !OrderStock::isOnSite($order->status) || $order->trashed()) {
            return [];
        }
        $waiting = self::waiting($order->items);

        return $places->map(fn (ShopWarehouse $place) => [
            'id' => $place->id, 'name' => $place->name,
            'items' => collect($waiting)->map(fn (array $parts, int $id) => ['id' => $id, 'pieces' => $parts[(int) $place->reference()] ?? 0])->where('pieces', '>', 0)->values()->all(),
        ])->filter(fn (array $place) => $place['items'] !== [])->values()->all();
    }

    /**
     * @description Pieces of a line left in a parcel (negative = the parcel was taken back), or came back from an order sent at once.
     * @param int $itemId Line.
     * @param int $place Place, 0 = the main one.
     * @param int $pieces Pieces set aside there from now on (negative = fewer).
     * @return void
     */
    public static function add(int $itemId, int $place, int $pieces): void
    {
        if ($place === 0 || $pieces === 0) {
            return;
        }
        $key = ['order_item_id' => $itemId, 'warehouse_id' => $place];
        DB::table(self::TABLE)->insertOrIgnore($key + ['pieces' => 0]);
        DB::table(self::TABLE)->where($key)->increment('pieces', $pieces);
        DB::table(self::TABLE)->where($key)->where('pieces', '<=', 0)->delete();
    }

    /**
     * @description Not more pieces set aside than the line still waits for.
     * @param ShopOrderItem $item The line.
     * @return void
     */
    public static function fit(ShopOrderItem $item): void
    {
        $stored = DB::table(self::TABLE)->where('order_item_id', $item->id)->orderBy('warehouse_id')->pluck('pieces', 'warehouse_id')->map(fn ($pieces) => (int) $pieces)->all();
        $over = array_sum($stored) - ($item->quantity - max($item->sentQuantity(), $item->restocked_quantity + $item->discarded_quantity));
        foreach ($over > 0 ? StockPlaces::spread($stored, $over) : [] as $place => $part) {
            self::add($item->id, $place, -$part);
        }
    }

    /**
     * @description Pieces that came back from an order sent at once are set aside no more.
     * @param ShopOrderItem $item The line before its returned pieces are written.
     * @param int $pieces Returned pieces.
     * @return void
     */
    public static function drop(ShopOrderItem $item, int $pieces): void
    {
        foreach (self::waiting(collect([$item]))[$item->id] as $place => $there) {
            $part = min($there, $pieces);
            self::add($item->id, $place, -$part);
            $pieces -= $part;
        }
    }

    /**
     * @description Where goods that come back belong unless somebody says otherwise: to the place they were sent from.
     * @param ShopOrderItem $item The line.
     * @return int|null NULL = the main one.
     */
    public static function home(ShopOrderItem $item): ?int
    {
        $parcel = DB::table('shop_shipment_items as i')->join('shop_shipments as s', 's.id', '=', 'i.shipment_id')->where('i.order_item_id', $item->id)->orderByDesc('i.quantity')->first('s.warehouse_id');
        if ($parcel) {
            return $parcel->warehouse_id === null ? null : (int) $parcel->warehouse_id;
        }
        $places = self::waiting(collect([$item]))[$item->id];
        arsort($places);

        return array_key_first($places) ?: null;
    }

    /**
     * @description Places the order already takes goods from, the ones with the most pieces first.
     * @param ShopOrder $order The order.
     * @param array<int, int> $new Lines nothing is set aside for yet.
     * @return array<int, int>
     */
    private static function usedBy(ShopOrder $order, array $new): array
    {
        $items = $order->items()->whereKeyNot($new)->get();
        $pieces = [];
        foreach (self::waiting($items) as $places) {
            foreach ($places as $place => $there) {
                $pieces[$place] = ($pieces[$place] ?? 0) + $there;
            }
        }
        arsort($pieces);

        return array_keys($pieces);
    }

    /** @description Variant of a line. */
    private static function variantOf(ShopOrderItem $item): ?int
    {
        return $item->product_variant_id ? (int) $item->product_variant_id : null;
    }
}
