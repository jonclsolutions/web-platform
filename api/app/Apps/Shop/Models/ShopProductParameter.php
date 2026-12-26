<?php

/**
 * @file ShopProductParameter.php
 * @path app/Apps/Shop/Models/ShopProductParameter.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A parameter of a product: its name and value ("Material" - "cotton").
 * @dependencies HasTranslations, HasHistory
 */

namespace App\Apps\Shop\Models;

use App\Apps\Shop\Models\Concerns\HasTranslations;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $product_id Product.
 * @property string $name Name in Czech.
 * @property string $value Value in Czech.
 * @property int $sort_order Place among the others.
 */
class ShopProductParameter extends Model
{
    use HasAuthorship, HasHistory, HasTranslations;

    /** @description Texts in the other languages of the e-shop (field => characters). */
    public const TRANSLATED = ['name' => 100, 'value' => 500];
    public const MULTILINE = [];

    /** @var string */
    protected $table = 'shop_product_parameters';

    /** @var array<int, string> */
    protected $fillable = ['product_id', 'name', 'value', 'sort_order'];

    /** @var array<string, string> */
    protected $casts = ['product_id' => 'integer', 'sort_order' => 'integer'];

    /**
     * @description Changes are in the history of the product.
     * @return array{0: class-string, 1: int|null}
     */
    public function historyParent(): ?array
    {
        return [ShopProduct::class, $this->product_id];
    }
}
