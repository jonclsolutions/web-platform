<?php

/**
 * @file app/Apps/Shop/Models/ShopPriceLog.php
 * @path One change of the price the goods were offered for. Entries are only added - they prove the lowest price shown next to a discount.
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description SalePrices
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $product_id Product.
 * @property int|null $variant_id Variant with its own prices, null = the product.
 * @property bool $offered The goods were switched on.
 * @property array<string, float> $prices Regular prices with VAT by currency.
 * @property array<string, float>|null $sale_prices Sale prices with VAT by currency.
 * @property \Illuminate\Support\Carbon|null $sale_from Start of the sale.
 * @property \Illuminate\Support\Carbon|null $sale_to First moment without the sale.
 * @property \Illuminate\Support\Carbon $valid_from Since when the entry applies (until the next one).
 */
class ShopPriceLog extends Model
{
    /** @var string */
    protected $table = 'shop_price_log';

    /** @var bool */
    public $timestamps = false;

    /** @var array<int, string> */
    protected $fillable = ['product_id', 'variant_id', 'offered', 'prices', 'sale_prices', 'sale_from', 'sale_to', 'valid_from'];

    /** @var array<string, string> */
    protected $casts = ['offered' => 'boolean', 'prices' => 'array', 'sale_prices' => 'array', 'sale_from' => 'datetime', 'sale_to' => 'datetime', 'valid_from' => 'datetime'];
}
