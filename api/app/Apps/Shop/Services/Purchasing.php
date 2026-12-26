<?php

/**
 * @file Purchasing.php
 * @path app/Apps/Shop/Services/Purchasing.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Orders of goods at the suppliers: what to order, the course of an order and the receipt to the stock.
 * @dependencies ShopPurchaseOrder, StockOverview, Stock, NumberSeries
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopProductPrice;
use App\Apps\Shop\Models\ShopPurchaseOrder;
use App\Apps\Shop\Models\ShopPurchaseOrderItem;
use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Models\ShopSupplier;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Support\NumberSeries;
use App\Apps\Shop\Support\Refusal;
use App\Apps\Shop\Support\Stock;
use App\Support\Time\AppTime;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Purchasing
{
    /** @description Prefix of the numbers of the orders. */
    private const PREFIX = 'PO';

    /**
     * @description Goods that can be ordered at a supplier - its own and the ones without a supplier - with the proposed pieces.
     *   Proposed are goods of the supplier on sale at / below their warning level, with the pieces on the way counted in: up to
     *   twice the level, at least the smallest quantity of the supplier.
     * @param int $supplierId Supplier.
     * @return Collection<int, array<string, mixed>>
     */
    public static function goods(int $supplierId): Collection
    {
        $rows = StockOverview::query()->addSelect(['shop_products.supplier_min_quantity', 'shop_products.supplier_delivery_days'])
            ->selectRaw('COALESCE(v.supplier_code, shop_products.supplier_code) AS supplier_code')
            ->where(fn ($query) => $query->where('shop_products.supplier_id', $supplierId)->orWhereNull('shop_products.supplier_id'))
            ->orderBy('product_name')->orderBy('shop_products.id')->orderBy('v.id')->get();
        $prices = ShopProductPrice::whereIn('product_id', $rows->pluck('product_id')->unique())->get(['product_id', 'variant_id', 'cost_price_eur']);
        $costs = $prices->mapWithKeys(fn (ShopProductPrice $price) => [($price->variant_id ? "v{$price->variant_id}" : "p{$price->product_id}") => (float) $price->cost_price_eur]);

        return $rows->map(function ($row) use ($supplierId, $costs) {
            [$level, $coming] = [(int) $row->warning_level, (int) $row->available + (int) $row->on_the_way];
            $needed = (int) $row->supplier_id === $supplierId && $row->is_active && $coming <= $level;
            $cost = ($row->variant_id ? $costs->get("v{$row->variant_id}") : null) ?: $costs->get("p{$row->product_id}");

            return [
                'product_id'    => (int) $row->product_id,
                'variant_id'    => $row->variant_id === null ? null : (int) $row->variant_id,
                'product_name'  => $row->product_name,
                'variant_name'  => $row->variant_name,
                'sku'           => $row->sku,
                'supplier_code' => $row->supplier_code,
                'available'     => (int) $row->available,
                'on_the_way'    => (int) $row->on_the_way,
                'warning_level' => $level,
                'min_quantity'  => $row->supplier_min_quantity === null ? null : (int) $row->supplier_min_quantity,
                'delivery_days' => $row->supplier_delivery_days === null ? null : (int) $row->supplier_delivery_days,
                'unit_cost'     => $cost ?: null,
                'proposed'      => $needed ? max(1, (int) $row->supplier_min_quantity, 2 * $level - $coming) : 0,
            ];
        });
    }

    /**
     * @description Creates or changes an order. The goods can be changed only before it goes to the supplier; later just the
     *   expected day, the warehouse and the note.
     * @param ShopPurchaseOrder|null $order The order, null = a new one.
     * @param array{supplier_id?: int, items?: array<int, array{product_id: int, variant_id?: int|null, quantity: int, unit_cost?: float|null}>, warehouse_id?: int|null, expected_on?: string|null, note?: string|null, ordered?: bool} $data Values.
     * @return ShopPurchaseOrder
     * @throws ValidationException Closed order, unknown or repeated goods.
     */
    public static function save(?ShopPurchaseOrder $order, array $data): ShopPurchaseOrder
    {
        return DB::transaction(function () use ($order, $data) {
            $order = $order ? self::lock($order->id, [ShopPurchaseOrder::DRAFT, ...ShopPurchaseOrder::OPEN]) : new ShopPurchaseOrder();
            $order->fill(['expected_on' => $data['expected_on'] ?? null, 'note' => $data['note'] ?? null]);
            if (array_key_exists('warehouse_id', $data)) {
                $order->warehouse_id = ShopWarehouse::referenceOf($data['warehouse_id']);
            }
            if ($order->status !== ShopPurchaseOrder::DRAFT) {
                $order->save();

                return $order;
            }

            $supplier = ShopSupplier::findOrFail($data['supplier_id']);
            $order->fill(['supplier_id' => $supplier->id, 'supplier_name' => $supplier->name]);
            if (!$order->exists) {
                $order->number = NumberSeries::yearly(self::PREFIX, AppTime::display(now(), 'Y'));
            }
            if (!empty($data['ordered'])) {
                $order->fill(['status' => ShopPurchaseOrder::ORDERED, 'ordered_at' => now()]);
            }
            $order->save();
            $order->items()->delete();
            foreach (self::lines($data['items']) as $line) {
                $order->items()->create($line);
            }

            return $order;
        });
    }

    /**
     * @description Lines of an order with the names and codes of the goods.
     * @param array<int, array<string, mixed>> $items Sent items.
     * @return array<int, array<string, mixed>>
     * @throws ValidationException
     */
    private static function lines(array $items): array
    {
        $lines = [];
        foreach ($items as $index => $item) {
            $variantId = empty($item['variant_id']) ? null : (int) $item['variant_id'];
            $row = StockOverview::query()->selectRaw('COALESCE(v.supplier_code, shop_products.supplier_code) AS supplier_code')->where('shop_products.id', $item['product_id'])
                ->when($variantId, fn ($query) => $query->where('v.id', $variantId), fn ($query) => $query->whereNull('v.id'))->first();
            $key = "{$item['product_id']}-{$variantId}";
            if (!$row || isset($lines[$key])) {
                throw ($row ? Refusal::because('SHOP_PURCHASE_TWICE', "items.{$index}.product_id", 'The goods are on more lines.') : Refusal::because('SHOP_GOODS_UNKNOWN', "items.{$index}.product_id", 'Unknown goods, or a product sold only by its variants.'));
            }
            $lines[$key] = [
                'product_id' => (int) $row->product_id, 'variant_id' => $variantId, 'product_name' => $row->product_name, 'variant_name' => $row->variant_name,
                'sku' => $row->sku, 'supplier_code' => $row->supplier_code, 'quantity' => (int) $item['quantity'], 'unit_cost' => $item['unit_cost'] ?? null,
            ];
        }

        return array_values($lines);
    }

    /**
     * @description Lines of a receipt with more pieces than are missing.
     * @param ShopPurchaseOrder $order The order.
     * @param array<int, array{id: int, pieces: int}> $items Received pieces.
     * @return array<int, array{item: string, missing: int, pieces: int}>
     */
    public static function overOrdered(ShopPurchaseOrder $order, array $items): array
    {
        $lines = $order->items()->whereKey(array_column($items, 'id'))->get()->keyBy('id');

        return collect($items)->filter(fn (array $item) => $lines->has($item['id']) && $item['pieces'] > $lines[$item['id']]->missing())
            ->map(fn (array $item) => ['item' => trim("{$lines[$item['id']]->product_name} {$lines[$item['id']]->variant_name}"), 'missing' => $lines[$item['id']]->missing(), 'pieces' => (int) $item['pieces']])->values()->all();
    }

    /**
     * @description Goods that came: each piece goes to the stock as a receipt with the number of the order. More pieces than ordered
     *   may come. When nothing is missing any more, the order is closed.
     * @param ShopPurchaseOrder $order A sent order.
     * @param array{items: array<int, array{id: int, pieces: int, unit_cost?: float|null}>, document?: string|null, update_cost?: bool} $data What came.
     * @return int Received pieces.
     * @throws ValidationException Not a sent order, foreign item, deleted goods.
     */
    public static function receive(ShopPurchaseOrder $order, array $data): int
    {
        return DB::transaction(function () use ($order, $data) {
            $order = self::lock($order->id, ShopPurchaseOrder::OPEN);
            $sent = collect($data['items'])->keyBy('id');
            // Always in the same order of the goods - two receipts cannot block each other.
            $items = $order->items()->whereKey($sent->keys())->orderBy('product_id')->orderBy('variant_id')->get();
            if ($items->count() !== $sent->count()) {
                throw Refusal::because('SHOP_PURCHASE_LINE', 'items', 'Unknown item of the order.');
            }
            foreach ($items as $item) {
                [$pieces, $cost] = [(int) $sent[$item->id]['pieces'], $sent[$item->id]['unit_cost'] ?? null];
                $movement = StockOverview::row($item->product_id, $item->variant_id) ? Stock::change($item->product_id, $item->variant_id, $pieces, ShopStockMovement::RECEIPT,
                    ['warehouse_id' => $order->warehouse_id, 'unit_cost' => $cost, 'document' => $data['document'] ?? $order->number, 'note' => $order->number]) : null;
                if (!$movement) {
                    throw Refusal::because('SHOP_GOODS_DELETED', 'items', "The goods were deleted: {$item->product_name}", ['goods' => $item->product_name]);
                }
                $item->update(['received' => $item->received + $pieces]);
                if ($cost !== null && !empty($data['update_cost'])) {
                    ShopProductPrice::storeCost($item->product_id, $item->variant_id, (float) $cost);
                }
            }
            $complete = $order->items()->get()->every(fn (ShopPurchaseOrderItem $item) => $item->missing() === 0);
            $order->update($complete ? ['status' => ShopPurchaseOrder::RECEIVED, 'closed_at' => now()] : ['status' => ShopPurchaseOrder::PARTIAL]);

            return (int) $sent->sum('pieces');
        });
    }

    /**
     * @description Nothing more will come: an order with some goods is received, one without any is canceled.
     * @param ShopPurchaseOrder $order A sent order.
     * @return ShopPurchaseOrder
     * @throws ValidationException Not a sent order.
     */
    public static function close(ShopPurchaseOrder $order): ShopPurchaseOrder
    {
        return DB::transaction(function () use ($order) {
            $order = self::lock($order->id, ShopPurchaseOrder::OPEN);
            $order->update(['status' => $order->status === ShopPurchaseOrder::PARTIAL ? ShopPurchaseOrder::RECEIVED : ShopPurchaseOrder::CANCELED, 'closed_at' => now()]);

            return $order;
        });
    }

    /**
     * @description Deletes an order the supplier does not know about.
     * @param ShopPurchaseOrder $order A draft.
     * @return void
     * @throws ValidationException It was sent already.
     */
    public static function delete(ShopPurchaseOrder $order): void
    {
        DB::transaction(fn () => self::lock($order->id, [ShopPurchaseOrder::DRAFT])->delete());
    }

    /**
     * @description The locked order, only in the given states.
     * @param int $id Id.
     * @param array<int, string> $states Allowed states.
     * @return ShopPurchaseOrder
     * @throws ValidationException
     */
    private static function lock(int $id, array $states): ShopPurchaseOrder
    {
        $order = ShopPurchaseOrder::whereKey($id)->lockForUpdate()->firstOrFail();
        if (!in_array($order->status, $states, true)) {
            throw Refusal::because('SHOP_PURCHASE_STATE', 'status', 'This is not possible in the state of the order.');
        }

        return $order;
    }
}
