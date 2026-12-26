<?php

/**
 * @file ShopStocktakeItem.php
 * @path app/Apps/Shop/Models/ShopStocktakeItem.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One item of a stock-taking: a product without variants or a variant, what the system expected and what was found.
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $stocktake_id
 * @property int $product_id
 * @property int|null $variant_id Null = the product itself.
 * @property int|null $expected Pieces in the warehouse by the system at the time of the counting.
 * @property int|null $counted Found pieces, null = not counted.
 * @property \Illuminate\Support\Carbon|null $counted_at
 */
class ShopStocktakeItem extends Model
{
    /** @var string */
    protected $table = 'shop_stocktake_items';

    /** @var bool The time of the counting is enough. */
    public $timestamps = false;

    /** @var array<int, string> */
    protected $fillable = ['stocktake_id', 'product_id', 'variant_id', 'product_name', 'variant_name', 'sku', 'ean', 'expected', 'counted', 'counted_at'];

    /** @var array<string, string> */
    protected $casts = ['product_id' => 'integer', 'variant_id' => 'integer', 'expected' => 'integer', 'counted' => 'integer', 'counted_at' => 'datetime'];

    /**
     * @description Found - expected pieces.
     * @return int|null Null = not counted yet.
     */
    public function difference(): ?int
    {
        return $this->counted === null ? null : $this->counted - (int) $this->expected;
    }
}
