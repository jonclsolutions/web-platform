<?php

/**
 * @file OrderPacking.php
 * @path app/Apps/Shop/Services/OrderPacking.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description What to take from the shelves and put into the parcels of the chosen orders: goods with their codes and waiting pieces, where they go and why an order should wait.
 * @dependencies ShopOrder, OrderProgress, OrderStock, ShopOrderEmailTemplate
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopShipment;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Models\ShopWithdrawal;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use App\Support\Time\AppTime;
use Illuminate\Support\Collection;

final class OrderPacking
{
    /** @description Goods can be packed. */
    public const READY = 'ready';
    /** @description The money has not come yet and is not paid at the handover. */
    public const UNPAID = 'unpaid';
    /** @description The buyer withdrew from the contract. */
    public const DUE = 'due';
    public const WITHDRAWN = 'withdrawn';
    /** @description Nothing waits: sent, canceled. */
    public const NOTHING = 'nothing';

    /** @description Labels of the packing slip; the ones of the e-mails, so they are in every language of the shop. */
    private const LABELS = ['order_number', 'date', 'product', 'quantity', 'shipping', 'delivery', 'pickup_point', 'contact', 'notes'];

    /**
     * @description The orders for packing, the oldest first.
     * @param array<int, int> $ids Order ids.
     * @param array<int, int|null>|null $places Only the goods of these warehouses (NULL = the main one), null = of all.
     * @return Collection<int, array<string, mixed>>
     */
    public static function of(array $ids, ?array $places = null): Collection
    {
        return ShopOrder::with(['customer', 'shippingMethod', 'paymentMethod', 'items.soldProduct', 'items.soldVariant', 'shipments.items', 'withdrawals'])
            ->whereKey($ids)->orderBy('id')->get()->map(fn (ShopOrder $order) => self::order($order, $places));
    }

    /**
     * @description One order. The slip goes to the buyer: names and labels are in the language of the order, without prices.
     * @param ShopOrder $order The order with everything of of().
     * @param array<int, int|null>|null $places As of().
     * @return array<string, mixed>
     */
    private static function order(ShopOrder $order, ?array $places): array
    {
        $sources = OrderStock::isOnSite($order->status) && ShopWarehouse::places()->count() > 1 ? OrderSources::waiting($order->items) : [];
        $mine = fn (int $itemId) => collect($sources[$itemId] ?? [])->filter(fn (int $pieces, int $place) => $places === null || in_array($place ?: null, $places, true));
        $sent = $order->shipments->flatMap->items->groupBy('order_item_id')->map->sum('quantity');
        $onSite = OrderStock::isOnSite($order->status);
        $items = $order->items->map(fn (ShopOrderItem $item) => [
            'id'            => $item->id,
            'name'          => implode(' – ', array_filter([$item->product_name, $item->variant_name])),
            'buyer_name'    => implode(' – ', array_filter([$item->buyerName(), $item->buyerVariant()])),
            'quantity'      => (int) $item->quantity,
            'waiting'       => !$onSite ? 0 : ($sources ? $mine($item->id)->sum() : max(0, $item->quantity - (int) ($sent[$item->id] ?? 0))),
            // [{name, pieces}] - where they lie, [] = the e-shop has one warehouse.
            'places'        => $mine($item->id)->map(fn (int $pieces, int $place) => ['name' => ShopWarehouse::named($place ?: null)['name'], 'pieces' => $pieces])->values()->all(),
            // On paper the SKU of the product helps to find the shelf.
            'sku'           => $item->codes()['sku'] ?? $item->soldProduct?->sku,
            'ean'           => $item->codes()['ean'],
        ])->values();
        $contact = $order->contact();
        $texts = ShopOrderEmailTemplate::forLang($order->lang)['labels'];

        return [
            'id'              => $order->id,
            'order_number'    => $order->order_number,
            'state'           => self::state($order, $items->sum('waiting')),
            'created_at'      => AppTime::api($order->created_at),
            'shipping_method' => $order->shippingMethod?->name,
            'buyer_shipping'  => $order->shippingMethod?->textIn('name', $order->lang),
            'recipient'       => implode(', ', array_filter([$contact['company'], $contact['full_name']])),
            'phone'           => $contact['phone'],
            'delivery'        => $order->addresses()['delivery'],
            'pickup_point'    => $order->pickup_point,
            'customer_note'   => $order->customer_note,
            'items'           => $items->all(),
            'parcels'         => $order->shipments->map(fn (ShopShipment $parcel) => ['id' => $parcel->id, 'items' => $parcel->items->map->only(['order_item_id', 'quantity'])->all()])->all(),
            'labels'          => collect(self::LABELS)->mapWithKeys(fn (string $key) => [$key => $texts["label_{$key}"]])->all(),
        ];
    }

    /**
     * @description Whether the order can be packed.
     * @param ShopOrder $order The order.
     * @param int $waiting Pieces that have not left yet.
     * @return string One of the states.
     */
    private static function state(ShopOrder $order, int $waiting): string
    {
        return match (true) {
            $waiting === 0 => self::NOTHING,
            $order->withdrawals->contains('status', ShopWithdrawal::STATUS_NEW) => self::WITHDRAWN,
            $order->payment_status === 'paid' && $order->amountToPay() > 0 => self::DUE,
            in_array(OrderProgress::PAY, OrderProgress::possible($order), true) && !OrderProgress::isPaidAtHandover($order) => self::UNPAID,
            default => self::READY,
        };
    }
}
