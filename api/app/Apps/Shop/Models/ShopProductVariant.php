<?php
/**
 * @file ShopProductVariant.php
 * @path app/Apps/Shop/Models/ShopProductVariant.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model representing a specific product variant (e.g., color, size).
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - a part, its changes go into the history of
 *   its record (historyParent()).
 */

namespace App\Apps\Shop\Models;

use App\Apps\Shop\Support\Ean;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use App\Apps\Shop\Models\Concerns\HasTranslations;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;

/**
 * @description Manages stock, pricing, and imagery for individual product variations, including automated parent stock synchronization.
 * * @property int $id Unique identifier.
 * @property int $product_id Parent product association.
 * @property string $sku_variant Unique SKU for this specific variant.
 * @property int $stock_quantity Inventory level for this variant (changed only by Stock).
 * @property int|null $stock_warning_level Pieces at which to warn, null = when sold out.
 */
class ShopProductVariant extends Model
{
    use SoftDeletes, HasAuthorship, HasHistory, HasTranslations;

    /** @description Texts in the other languages of the e-shop (field => characters) and the ones with line breaks (HasTranslations). */
    public const TRANSLATED = ['variant_name' => 100];
    public const MULTILINE = [];

    /** @description Values of the attributes, at most one of each attribute (ShopAttributeValue). */
    public const VALUE_FIELDS = ['attribute_value_1_id', 'attribute_value_2_id', 'attribute_value_3_id'];
    /** @description Relations to load for options(). */
    public const OPTIONS = ['attributeValue1.attribute', 'attributeValue2.attribute', 'attributeValue3.attribute'];

    /**
     * @var string The table associated with the model.
     */
    protected $table = 'shop_product_variants';

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    protected $fillable = [
        'product_id',
        'variant_name',
        ...self::VALUE_FIELDS,
        'sku_variant',
        'ean',
        'stock_quantity',
        'supplier_code',
        'stock_warning_level',
        'weight',
        'unit_quantity',
    ];

    /**
     * @var array<string, string> The attributes that should be cast to native types.
     */
    protected $casts = [
        'stock_quantity' => 'integer',
        'stock_warning_level' => 'integer',
        'weight' => 'float',
        'unit_quantity' => 'float',
    ];

    /**
     * Register model events for automated stock sync. A deleted variant keeps its images and prices, it can be restored.
     */
    protected static function booted()
    {
        static::saved(function ($variant) {
            $variant->syncParentStock();
        });

        static::deleted(function ($variant) {
            $variant->syncParentStock();
        });

    }

    /** @description First value. */
    public function attributeValue1(): BelongsTo
    {
        return $this->belongsTo(ShopAttributeValue::class, 'attribute_value_1_id');
    }

    /** @description Second value. */
    public function attributeValue2(): BelongsTo
    {
        return $this->belongsTo(ShopAttributeValue::class, 'attribute_value_2_id');
    }

    /** @description Third value. */
    public function attributeValue3(): BelongsTo
    {
        return $this->belongsTo(ShopAttributeValue::class, 'attribute_value_3_id');
    }

    /**
     * @description Values of the variant in their order (with their attributes).
     * @return Collection<int, ShopAttributeValue>
     */
    public function options(): Collection
    {
        return collect([$this->attributeValue1, $this->attributeValue2, $this->attributeValue3])->filter()->values();
    }

    /**
     * @description Variants with one of the values of every attribute (black or white, and M).
     * @param Builder $query Query.
     * @param Collection<int, ShopAttributeValue> $values Values.
     * @return Builder
     */
    public function scopeWithValues(Builder $query, Collection $values): Builder
    {
        foreach ($values->groupBy('attribute_id') as $ofOne) {
            $query->where(function (Builder $any) use ($ofOne): void {
                foreach (self::VALUE_FIELDS as $field) {
                    $any->orWhereIn($field, $ofOne->modelKeys());
                }
            });
        }

        return $query;
    }

    /**
     * Get pricing specific to this variant.
     */
    public function prices(): HasOne
    {
        return $this->hasOne(ShopProductPrice::class, 'variant_id');
    }

    /**
     * Performs a manual sync of total stock quantity for a parent product based on all active variants.
     * * @param int $productId
     * @return void
     */
    public static function forceSyncParentStock(int $productId): void
    {
        $totalStock = self::where('product_id', $productId)
            ->whereNull('deleted_at')
            ->sum('stock_quantity');

        DB::table('shop_products')
            ->where('id', $productId)
            ->update(['stock_quantity' => $totalStock]);
    }

    /**
     * Syncs stock for the associated parent product.
     */
    public function syncParentStock(): void
    {
        if ($this->product_id) {
            self::forceSyncParentStock($this->product_id);
        }
    }

    /**
     * Get parent product.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(ShopProduct::class, 'product_id');
    }

    /**
     * Get images specific to this variant.
     */
    public function images(): HasMany
    {
        return $this->hasMany(ShopProductImage::class, 'variant_id');
    }

    /**
     * @description The record whose history shows the changes of this part (HasHistory, issue #82).
     * @return array{0: class-string, 1: int|null}
     */
    public function historyParent(): ?array
    {
        return [ShopProduct::class, $this->product_id];
    }

    /** @description The code is stored without spaces and dashes. */
    public function setEanAttribute(mixed $code): void
    {
        $this->attributes['ean'] = Ean::normalize($code);
    }
}
