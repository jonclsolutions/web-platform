<?php

/**
 * @file ShopReview.php
 * @path app/Apps/Shop/Models/ShopReview.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A review of goods by somebody who bought them. It belongs to the order and goes with the personal data of the order.
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $product_id Reviewed goods.
 * @property int $order_id Order that proves the purchase.
 * @property int $rating 1 - 5.
 * @property string|null $author Name the buyer wants to be shown, null = without a name.
 * @property string|null $content Text.
 */
class ShopReview extends Model
{
    /** @var string */
    protected $table = 'shop_reviews';

    /** @var array<int, string> */
    protected $fillable = ['product_id', 'order_id', 'rating', 'author', 'content', 'is_approved'];

    /** @var array<string, string> */
    protected $casts = ['product_id' => 'integer', 'order_id' => 'integer', 'rating' => 'integer', 'is_approved' => 'boolean'];

    /** @description The goods, also deleted ones. */
    public function product(): BelongsTo
    {
        return $this->belongsTo(ShopProduct::class, 'product_id')->withTrashed();
    }

    /** @description The order. */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id')->withTrashed();
    }

    /**
     * @description Only reviews with a proved purchase - all the others are never shown.
     * @param Builder $query Query.
     * @return Builder
     */
    public function scopeOfBuyers(Builder $query): Builder
    {
        return $query->whereNotNull('order_id');
    }
}
