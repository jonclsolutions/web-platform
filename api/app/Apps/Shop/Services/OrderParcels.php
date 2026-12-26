<?php

/**
 * @file OrderParcels.php
 * @path app/Apps/Shop/Services/OrderParcels.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Sending an order in more parts: what is in each parcel and what still waits. The order stays among the ones to be sent until everything has left.
 * @dependencies ShopShipment, ShopOrder, OrderStock
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopShipment;
use App\Apps\Shop\Models\ShopShipmentItem;
use App\Apps\Shop\Support\Refusal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OrderParcels
{
    /**
     * @description Sends goods of an order. Everything at once makes no parcel - the number is then the one of the order.
     * @param ShopOrder $order The locked order with its lines.
     * @param array<int, array{id: int, quantity: int}>|null $lines Pieces by line, null = everything that has not left yet.
     * @param string|null $number Number of the parcel.
     * @return bool Whether everything has left.
     * @throws ValidationException Foreign line, more pieces than wait, nothing chosen, a part of an order picked up in the store.
     */
    public static function send(ShopOrder $order, ?array $lines, ?string $number): bool
    {
        $waiting = self::waiting($order);
        $chosen = $lines === null ? $waiting : collect($lines)->pluck('quantity', 'id')->map(fn ($quantity) => (int) $quantity)->filter();
        foreach ($chosen as $id => $quantity) {
            if ($quantity > ($waiting[$id] ?? 0)) {
                throw Refusal::because('SHOP_PARCEL_PIECES', 'items', 'More pieces than wait to be sent.');
            }
        }
        if ($chosen->isEmpty() && $waiting->isNotEmpty()) {
            throw Refusal::because('SHOP_PARCEL_EMPTY', 'items', 'Choose the goods that are sent.');
        }
        $all = $chosen->sum() === $waiting->sum();
        if ($all && !$order->shipments()->exists()) {
            return true;
        }
        if (!$all && OrderProgress::isStorePickup($order)) {
            throw Refusal::because('SHOP_PICKUP_WHOLE', 'items', 'An order picked up in the store is prepared as a whole.');
        }
        self::create($order, $chosen, $number);

        return $all;
    }

    /**
     * @description The state says that everything has left: what still waited becomes the last parcel.
     * @param ShopOrder $order The order with its lines.
     * @return void
     */
    public static function closeRest(ShopOrder $order): void
    {
        $waiting = self::waiting($order);
        if ($waiting->isNotEmpty() && $order->shipments()->exists()) {
            self::create($order, $waiting, null);
        }
    }

    /**
     * @description Changes the number of a parcel.
     * @param int $orderId Order id.
     * @param int $id Parcel id.
     * @param string|null $number New number.
     * @return ShopOrder The order.
     */
    public static function renumber(int $orderId, int $id, ?string $number): ShopOrder
    {
        $order = ShopOrder::findOrFail($orderId);
        $order->shipments()->findOrFail($id)->update(['tracking_number' => $number ?: null]);

        return $order;
    }

    /**
     * @description Takes a parcel back that was entered by mistake - its goods never left and wait to be sent again.
     * @param int $orderId Order id.
     * @param int $id Parcel id.
     * @return ShopOrder The order.
     * @throws ValidationException The order is finished or canceled, or some of the goods have already come back.
     */
    public static function takeBack(int $orderId, int $id): ShopOrder
    {
        return DB::transaction(function () use ($orderId, $id): ShopOrder {
            $order = ShopOrder::whereKey($orderId)->lockForUpdate()->firstOrFail()->load('items');
            $parcel = $order->shipments()->with('items')->findOrFail($id);
            if ($order->status !== 'shipped' && !OrderStock::isOnSite($order->status)) {
                throw Refusal::because('SHOP_PARCEL_FINISHED', 'shipment', 'The parcel of a finished order cannot be taken back.');
            }
            foreach ($parcel->items as $line) {
                $item = $order->items->firstWhere('id', $line->order_item_id);
                if ($item && $item->sentQuantity() - $line->quantity < $item->restocked_quantity + $item->discarded_quantity) {
                    throw Refusal::because('SHOP_PARCEL_RETURNED', 'shipment', 'Goods of the parcel have already come back.');
                }
            }
            $parcel->delete();
            // The pieces were set aside all the time, nothing moves in the stock.
            $order->status === 'shipped' ? $order->update(['status' => 'processing']) : $order->touch();

            return $order;
        });
    }

    /**
     * @description Pieces that have not left yet, by line.
     * @param ShopOrder $order The order with its lines.
     * @return Collection<int, int> Line id => pieces, only the ones above zero.
     */
    public static function waiting(ShopOrder $order): Collection
    {
        $sent = ShopShipmentItem::whereIn('order_item_id', $order->items->modelKeys())->groupBy('order_item_id')->selectRaw('order_item_id, SUM(quantity) AS pieces')->pluck('pieces', 'order_item_id');

        return $order->items->mapWithKeys(fn (ShopOrderItem $item) => [$item->id => $item->quantity - (int) ($sent[$item->id] ?? 0)])->filter(fn (int $pieces) => $pieces > 0);
    }

    /**
     * @description Writes a parcel.
     * @param ShopOrder $order The order.
     * @param Collection<int, int> $pieces Line id => pieces.
     * @param string|null $number Number of the parcel.
     * @return void
     */
    private static function create(ShopOrder $order, Collection $pieces, ?string $number): void
    {
        $order->shipments()->create(['tracking_number' => $number ?: null])
            ->items()->createMany($pieces->map(fn (int $quantity, int $id) => ['order_item_id' => $id, 'quantity' => $quantity])->values()->all());
    }
}
