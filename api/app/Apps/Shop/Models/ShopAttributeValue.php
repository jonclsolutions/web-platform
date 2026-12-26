<?php

/**
 * @file ShopAttributeValue.php
 * @path app/Apps/Shop/Models/ShopAttributeValue.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A value of an attribute (black, M).
 * @dependencies ShopAttribute, ShopProductVariant::VALUE_FIELDS
 */

namespace App\Apps\Shop\Models;

use App\Apps\Shop\Models\Concerns\HasTranslations;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $attribute_id Attribute.
 * @property string $name Name in Czech.
 * @property int $sort_order Place among the values of the attribute.
 */
class ShopAttributeValue extends Model
{
    use HasAuthorship, HasHistory, HasTranslations;

    /** @description Texts in the other languages of the e-shop (field => characters). */
    public const TRANSLATED = ['name' => 100];
    public const MULTILINE = [];

    /** @var string */
    protected $table = 'shop_attribute_values';

    /** @var array<int, string> */
    protected $fillable = ['attribute_id', 'name', 'sort_order'];

    /** @var array<string, string> */
    protected $casts = ['attribute_id' => 'integer', 'sort_order' => 'integer'];

    /** @description Its attribute. */
    public function attribute(): BelongsTo
    {
        return $this->belongsTo(ShopAttribute::class, 'attribute_id');
    }

    /**
     * @description Changes are in the history of the attribute.
     * @return array{0: class-string, 1: int|null}
     */
    public function historyParent(): ?array
    {
        return [ShopAttribute::class, $this->attribute_id];
    }

    /**
     * @description Which of the values some variant has, a deleted one too (it can come back).
     * @param array<int, int> $ids Values.
     * @return array<int, int>
     */
    public static function usedAmong(array $ids): array
    {
        $used = [];
        foreach (ShopProductVariant::VALUE_FIELDS as $field) {
            $used = [...$used, ...ShopProductVariant::withTrashed()->whereIn($field, $ids)->distinct()->pluck($field)->all()];
        }

        return array_values(array_unique($used));
    }
}
