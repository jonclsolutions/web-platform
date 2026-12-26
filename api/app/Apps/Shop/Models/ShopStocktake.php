<?php

/**
 * @file ShopStocktake.php
 * @path app/Apps/Shop/Models/ShopStocktake.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A stock-taking: goods to be counted, open until the differences are written to the stock.
 * @dependencies ShopStocktakeItem, HasAuthorship
 */

namespace App\Apps\Shop\Models;

use App\Models\Concerns\HasAuthorship;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name Name of the stock-taking (the document of its movements).
 * @property int|null $warehouse_id Counted warehouse, NULL = the main one.
 * @property string $status One of STATUSES.
 * @property string|null $note
 * @property \Illuminate\Support\Carbon|null $closed_at When it was closed or canceled.
 */
class ShopStocktake extends Model
{
    use HasAuthorship;

    /** @description Being counted. */
    public const OPEN = 'open';
    /** @description Differences written to the stock. */
    public const CLOSED = 'closed';
    /** @description Given up, the stock did not change. */
    public const CANCELED = 'canceled';
    /** @description All states. */
    public const STATUSES = [self::OPEN, self::CLOSED, self::CANCELED];

    /** @var string */
    protected $table = 'shop_stocktakes';

    /** @var array<int, string> */
    protected $fillable = ['warehouse_id', 'name', 'status', 'note', 'closed_at'];

    /** @var array<string, string> */
    protected $attributes = ['status' => self::OPEN];

    /** @var array<string, string> */
    protected $casts = ['closed_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime'];

    /** @description Goods to count. */
    public function items(): HasMany
    {
        return $this->hasMany(ShopStocktakeItem::class, 'stocktake_id');
    }

    /**
     * @description Numbers of the items: all, counted, with a difference.
     * @param Builder $query Query.
     * @return Builder
     */
    public function scopeWithProgress(Builder $query): Builder
    {
        return $query->withCount([
            'items',
            'items as counted_count'    => fn ($q) => $q->whereNotNull('counted'),
            'items as difference_count' => fn ($q) => $q->whereNotNull('counted')->whereColumn('counted', '!=', 'expected'),
        ]);
    }
}
