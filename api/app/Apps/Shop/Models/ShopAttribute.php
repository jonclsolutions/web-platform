<?php

/**
 * @file ShopAttribute.php
 * @path app/Apps/Shop/Models/ShopAttribute.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description An attribute the variants of the goods differ in (colour, size) with its values.
 * @dependencies ShopAttributeValue
 */

namespace App\Apps\Shop\Models;

use App\Apps\Shop\Models\Concerns\HasTranslations;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name Name in Czech.
 */
class ShopAttribute extends Model
{
    use HasAuthorship, HasHistory, HasTranslations;

    /** @description Texts in the other languages of the e-shop (field => characters). */
    public const TRANSLATED = ['name' => 50];
    public const MULTILINE = [];

    /** @var string */
    protected $table = 'shop_attributes';

    /** @var array<int, string> */
    protected $fillable = ['name'];

    /** @description Its values in their order. */
    public function values(): HasMany
    {
        return $this->hasMany(ShopAttributeValue::class, 'attribute_id')->orderBy('sort_order')->orderBy('id');
    }
}
