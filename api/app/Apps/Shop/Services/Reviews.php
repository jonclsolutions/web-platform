<?php

/**
 * @file Reviews.php
 * @path app/Apps/Shop/Services/Reviews.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reviews of the goods: who can write one, what the page of an order offers and the average of the goods.
 * @dependencies ShopReview, ShopFeatures
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopReview;
use App\Apps\Shop\Support\ShopFeatures;

final class Reviews
{
    /**
     * @description Goods of the order the buyer may review: once they were handed over. What he has written stays his also when the order changes later (goods sent back).
     * @param ShopOrder $order Order.
     * @return array<int, int> Ids of the products.
     */
    private static function openGoods(ShopOrder $order): array
    {
        return match (true) {
            !ShopFeatures::on(ShopFeatures::REVIEWS) || $order->anonymized_at => [],
            $order->status === 'delivered' => $order->items->pluck('product_id')->filter()->unique()->values()->all(),
            default => ShopReview::where('order_id', $order->id)->pluck('product_id')->all(),
        };
    }

    /**
     * @description Goods of the order for its page, each once, with what the buyer has written.
     * @param ShopOrder $order Order with items.
     * @return array<int, array{product_id: int, name: string, rating: ?int, author: ?string, content: ?string}>
     */
    public static function ofOrder(ShopOrder $order): array
    {
        $open = self::openGoods($order);
        if (!$open) {
            return [];
        }
        $written = ShopReview::where('order_id', $order->id)->get()->keyBy('product_id');

        return $order->items->whereIn('product_id', $open)->unique('product_id')->values()->map(fn (ShopOrderItem $item) => [
            'product_id' => $item->product_id, 'name' => $item->buyerName(),
            'rating'     => $written->get($item->product_id)?->rating,
            'author'     => $written->get($item->product_id)?->author,
            'content'    => $written->get($item->product_id)?->content,
        ])->all();
    }

    /**
     * @description Stores the review of goods of the order; a second one replaces the first.
     * @param ShopOrder $order Order of the buyer.
     * @param int $productId Goods.
     * @param array{rating: int, author?: ?string, content?: ?string} $data Validated.
     * @return bool False = the goods are not in the order, or it cannot be reviewed.
     */
    public static function write(ShopOrder $order, int $productId, array $data): bool
    {
        if (!in_array($productId, self::openGoods($order), true)) {
            return false;
        }
        ShopReview::updateOrCreate(['order_id' => $order->id, 'product_id' => $productId], [
            'rating' => $data['rating'], 'author' => ($data['author'] ?? null) ?: null, 'content' => ($data['content'] ?? null) ?: null, 'is_approved' => true,
        ]);

        return true;
    }

    /**
     * @description The buyer takes the review back. Works also when the part is switched off.
     * @param ShopOrder $order Order of the buyer.
     * @param int $productId Goods.
     * @return void
     */
    public static function takeBack(ShopOrder $order, int $productId): void
    {
        ShopReview::where('order_id', $order->id)->where('product_id', $productId)->delete();
    }

    /**
     * @description Average and number of the reviews of goods.
     * @param array<int, int> $productIds Goods.
     * @return array<int, array{average: float, count: int}> Only goods with some; [] when the e-shop does not use reviews.
     */
    public static function summary(array $productIds): array
    {
        if (!$productIds || !ShopFeatures::on(ShopFeatures::REVIEWS)) {
            return [];
        }

        return ShopReview::ofBuyers()->whereIn('product_id', $productIds)->groupBy('product_id')->selectRaw('product_id, AVG(rating) AS average, COUNT(*) AS pieces')->get()
            ->mapWithKeys(fn (ShopReview $row) => [$row->product_id => ['average' => round((float) $row->average, 1), 'count' => (int) $row->pieces]])->all();
    }
}
