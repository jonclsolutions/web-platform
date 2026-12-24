<?php

/**
 * @file CouponScope.php
 * @path app/Apps/Shop/Support/CouponScope.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Goods a discount applies to: everything, chosen products, or products of chosen
 *   categories (with their subcategories). Taken from a coupon, or from an order that keeps the
 *   scope of the time of the sale.
 * @dependencies ShopCoupon (applies_to, target_ids), ShopOrder (discount_scope), shop_categories,
 *   shop_product_categories
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopCategory;
use App\Apps\Shop\Models\ShopCoupon;
use App\Apps\Shop\Models\ShopProduct;

final class CouponScope
{
    /**
     * @param string $appliesTo 'all', 'products' or 'categories'.
     * @param array<int, int> $ids IDs of the products / categories.
     */
    private function __construct(private readonly string $appliesTo, private readonly array $ids)
    {
    }

    /**
     * @description Scope of a coupon.
     * @param ShopCoupon $coupon The coupon.
     * @return self
     */
    public static function ofCoupon(ShopCoupon $coupon): self
    {
        return new self((string) ($coupon->applies_to ?: 'all'), array_map('intval', $coupon->target_ids ?? []));
    }

    /**
     * @description Scope stored with an order.
     * @param array{applies_to?: string, ids?: array<int, int>}|null $stored ShopOrder::discount_scope (null = all goods).
     * @return self
     */
    public static function fromStored(?array $stored): self
    {
        return new self((string) ($stored['applies_to'] ?? 'all'), array_map('intval', $stored['ids'] ?? []));
    }

    /**
     * @description The value stored with an order.
     * @return array{applies_to: string, ids: array<int, int>}|null Null = all goods.
     */
    public function toStored(): ?array
    {
        return $this->appliesTo === 'all' ? null : ['applies_to' => $this->appliesTo, 'ids' => $this->ids];
    }

    /**
     * @description Which of the products the discount applies to.
     * @param array<int, int> $productIds Products of the order.
     * @return array<int, int> A subset of them.
     */
    public function among(array $productIds): array
    {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        if ($this->appliesTo === 'all') {
            return $productIds;
        }
        if ($this->appliesTo === 'products') {
            return array_values(array_intersect($productIds, $this->ids));
        }
        $categories = $this->withSubcategories();

        return ShopProduct::withTrashed()->whereKey($productIds)
            ->where(fn ($query) => $query->whereIn('category_id', $categories)
                ->orWhereHas('categories', fn ($q) => $q->whereIn('shop_categories.id', $categories)))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @description The chosen categories with all levels of their subcategories.
     * @return array<int, int>
     */
    private function withSubcategories(): array
    {
        $children = ShopCategory::query()->whereNotNull('parent_id')->get(['id', 'parent_id'])->groupBy('parent_id');
        $all = [];
        $queue = $this->ids;
        while ($queue) {
            $id = (int) array_shift($queue);
            if (!in_array($id, $all, true)) {
                $all[] = $id;
                array_push($queue, ...($children->get($id)?->pluck('id')->all() ?? []));
            }
        }

        return $all;
    }
}
