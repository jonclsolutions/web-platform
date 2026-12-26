<?php
/**
 * @file ShopProduct.php
 * @path app/Apps/Shop/Models/ShopProduct.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model representing a product within the shop catalog.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - its own history (RecordHistory).
 */

namespace App\Apps\Shop\Models;

use App\Apps\Shop\Support\Ean;
use App\Apps\Shop\Services\SalePrices;
use App\Support\I18n\PlainText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Apps\Shop\Models\Concerns\HasOldSlugs;
use App\Apps\Shop\Models\Concerns\HasTranslations;
use App\Apps\Shop\Models\Concerns\HasUniqueSlug;
use App\Apps\Shop\Support\Currencies;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;
use App\Support\History\RecordHistory;
use App\Support\Audit\Authorship;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Arr;

/**
 * @description Manages product information, inventory status, and associations with categories, variants, and suppliers.
 * * @property int $id Unique identifier.
 * @property int|null $category_id Foreign key to the primary category.
 * @property string $name Product display name.
 * @property bool $is_active Visibility status.
 * @property int $stock_quantity Current inventory level.
 */
class ShopProduct extends Model
{
    use SoftDeletes, HasAuthorship, HasHistory, HasUniqueSlug, HasOldSlugs, HasTranslations;

    /** @var array{0: string, 1: string} Addresses from before (HasOldSlugs). */
    public const OLD_SLUGS = ['shop_product_old_slugs', 'product_id'];

    /** @description Texts in the other languages of the e-shop (field => characters) and the ones with line breaks (HasTranslations). */
    public const TRANSLATED = ['name' => 200, 'short_description' => 500, 'description' => 20000, 'safety_info' => 2000];
    public const MULTILINE = ['description', 'safety_info'];

    /**
     * @var string The table associated with the model.
     */
    protected $table = 'shop_products';

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    protected $fillable = [
        'category_id',
        'supplier_id',
        'supplier_code',
        'supplier_min_quantity',
        'supplier_delivery_days',
        'manufacturer_id',
        'name',
        'slug',
        'description',
        'short_description',
        'sku',
        'ean',
        'model_type',
        'safety_info',
        'gpsr_exempt',
        'stock_quantity',
        'stock_warning_level',
        'weight',
        'unit_code', 'unit_quantity',
        'is_active',
        'is_featured',
    ];

    /**
     * @var array<string, string> The attributes that should be cast to native types.
     */
    protected $casts = [
        'is_active'           => 'boolean',
        'is_featured'         => 'boolean',
        'gpsr_exempt'         => 'boolean',
        'stock_quantity'      => 'integer',
        'stock_warning_level' => 'integer',
        'supplier_min_quantity' => 'integer',
        'supplier_delivery_days' => 'integer',
        'weight' => 'float',
        'unit_quantity' => 'float',
        'created_at'          => 'datetime',
        'updated_at'          => 'datetime',
        'deleted_at'          => 'datetime',
    ];

    /**
     * Boot the model and register model events.
     * Ensure products are inactive if no primary category is assigned.
     */
    /** @description Text fields stored as plain text (PlainText). */
    public const PLAIN_TEXT = ['description', 'short_description', 'safety_info'];

    protected static function booted(): void
    {
        static::saving(function (ShopProduct $product) {
            if (empty($product->category_id)) {
                $product->is_active = false;
            }
            // the descriptions are plain text on the e-shop (written as text) - no HTML stored
            foreach (self::PLAIN_TEXT as $field) {
                if (is_string($product->{$field})) {
                    $product->{$field} = PlainText::fromHtml($product->{$field});
                }
            }
        });
        // The record of the prices knows when the goods were offered (SalePrices).
        static::updated(fn (ShopProduct $product) => $product->wasChanged('is_active') ? SalePrices::followProduct($product) : null);
        static::deleted(fn (ShopProduct $product) => $product->isForceDeleting() ? null : SalePrices::followProduct($product));
        static::restored(fn (ShopProduct $product) => SalePrices::followProduct($product));
    }

    /**
     * @description What a person edits in the form, as a fingerprint: another one = somebody changed the product meanwhile. The stock and the
     *   authorship are left out - a sale is no edit.
     * @return string
     */
    public function editVersion(): string
    {
        $clean = fn (Model $row) => Arr::except($row->getAttributes(), ['stock_quantity', 'created_at', 'updated_at', ...Authorship::COLUMNS]);
        $rows = fn (string $class) => $class::where('product_id', $this->id)->orderBy('id')->get()->map($clean)->all();
        $categories = DB::table('shop_product_categories')->where('product_id', $this->id)->orderBy('category_id')->get(['category_id', 'is_primary'])->all();

        return md5((string) json_encode([$clean($this->newQuery()->withTrashed()->findOrFail($this->id)), $rows(ShopProductVariant::class), $rows(ShopProductPrice::class), $rows(ShopProductImage::class), $categories]));
    }

    /**
     * Get the primary category.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ShopCategory::class, 'category_id');
    }

    /**
     * Get all categories assigned to the product.
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            ShopCategory::class,
            'shop_product_categories',
            'product_id',
            'category_id'
        )
        ->withPivot(['is_primary', 'sort_order'])
        ->withTimestamps()
        ->orderByPivot('sort_order', 'asc');
    }

    /**
     * Get the primary category relationship.
     */
    public function primaryCategory(): BelongsToMany
    {
        return $this->belongsToMany(
            ShopCategory::class,
            'shop_product_categories',
            'product_id',
            'category_id'
        )
        ->withPivot(['is_primary', 'sort_order'])
        ->wherePivot('is_primary', 1);
    }

    /**
     * Get the base product price.
     */
    public function prices(): HasOne
    {
        return $this->hasOne(ShopProductPrice::class, 'product_id')->whereNull('variant_id');
    }

    /**
     * @description Discount of the price shown in the catalogue (ListPrice): of the cheapest variant in stock, of all of them when none is.
     * @param string $currency Currency.
     * @return array{reference: float, percent: int, until: ?string}|null
     */
    public function shownDiscount(string $currency): ?array
    {
        return $this->shownPrice($currency)['prices']?->discountIn($currency);
    }

    /**
     * @description Contents of the package whose price is shown in the catalogue.
     * @param string $currency Currency.
     * @return float|null Null = not told.
     */
    public function shownContents(string $currency): ?float
    {
        return $this->unit_code ? $this->shownPrice($currency)['variant']?->unit_quantity ?? $this->unit_quantity : null;
    }

    /**
     * @description What the price of the catalogue belongs to.
     * @param string $currency Currency.
     * @return array{prices: ?ShopProductPrice, variant: ?ShopProductVariant}
     */
    private function shownPrice(string $currency): array
    {
        $variants = $this->variants;
        $offered = $variants->where('stock_quantity', '>', 0);
        $rows = ($offered->isEmpty() ? $variants : $offered)->map(fn (ShopProductVariant $variant) => ['prices' => $variant->prices?->withVatIn($currency) === null ? $this->prices : $variant->prices, 'variant' => $variant]);

        return $rows->filter(fn (array $row) => $row['prices'] !== null)->sortBy(fn (array $row) => $row['prices']->withVatIn($currency) ?? INF)->first() ?? ['prices' => $this->prices, 'variant' => null];
    }

    /**
     * Get the product supplier.
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(ShopSupplier::class, 'supplier_id');
    }

    /** @description Manufacturer shown with the safety data. */
    public function manufacturer(): BelongsTo
    {
        return $this->belongsTo(ShopManufacturer::class, 'manufacturer_id');
    }

    /** @description Goods for sale without a manufacturer, though the EU rules on product safety want it on the page. */
    public function scopeWithoutSafetyData($query)
    {
        return $query->where('is_active', true)->where('gpsr_exempt', false)->whereDoesntHave('manufacturer');
    }

    /**
     * Get all product images.
     */
    public function images(): HasMany
    {
        return $this->hasMany(ShopProductImage::class, 'product_id');
    }

    /**
     * Get the primary product image.
     */
    public function primaryImage(): HasOne
    {
        return $this->hasOne(ShopProductImage::class, 'product_id')
            ->where('is_primary', true)
            ->orderBy('sort_order');
    }

    /**
     * Get the product variants.
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ShopProductVariant::class, 'product_id');
    }

    /** @description Deleted variants - they can be restored (ShopProductController::restoreVariant()). */
    public function deletedVariants(): HasMany
    {
        return $this->hasMany(ShopProductVariant::class, 'product_id')->onlyTrashed()->orderByDesc('deleted_at');
    }

    /**
     * Get historical order items.
     */
    public function orderItems(): HasMany
    {
        return $this->hasMany(ShopOrderItem::class, 'product_id');
    }

    /**
     * Scope query to active products.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * @description Goods the e-shop offers: active, with a price, in at least one category it shows (ShopCategory::shownIds()).
     */
    public function scopeOnSale($query)
    {
        return $query->where('shop_products.is_active', true)
            ->whereHas('prices', fn ($prices) => $prices->where('price_eur_with_vat', '>', 0))
            ->whereHas('categories', fn ($categories) => $categories->whereIn('shop_categories.id', ShopCategory::shownIds()));
    }

    /**
     * Scope query to featured products.
     */
    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true);
    }

    /**
     * @description Products with low stock: at or below their level (a product with variants: the sum), or with
     *   a variant at or below its own level (none = sold out).
     */
    public function scopeLowStock($query)
    {
        return $query->where(fn ($q) => $q->whereColumn('shop_products.stock_quantity', '<=', 'shop_products.stock_warning_level')
            ->orWhereHas('variants', fn ($v) => $v->whereRaw('shop_product_variants.stock_quantity <= COALESCE(shop_product_variants.stock_warning_level, 0)')));
    }

    /**
     * @description Products with a variant that has another price in euro than the product, but none in a shown currency the product is
     *   sold in: there the variant costs as much as the product, which is hardly meant (audit 4, Z-25).
     * @param string[] $currencies Shown currencies.
     */
    public function scopeVariantPriceMissing($query, array $currencies)
    {
        return $query->whereExists(fn ($prices) => $prices->selectRaw('1')->from('shop_product_prices as own_price')
            ->join('shop_product_prices as variant_price', 'variant_price.product_id', '=', 'own_price.product_id')
            ->join('shop_product_variants as priced', 'priced.id', '=', 'variant_price.variant_id')
            ->whereColumn('own_price.product_id', 'shop_products.id')->whereNull('own_price.variant_id')->whereNull('priced.deleted_at')
            ->whereColumn('variant_price.price_eur_with_vat', '!=', 'own_price.price_eur_with_vat')
            ->where(function ($missing) use ($currencies) {
                $missing->whereRaw('1 = 0'); // only the euro is shown = nothing can be missing
                foreach (array_diff($currencies, [Currencies::BASE]) as $currency) {
                    $missing->orWhere(fn ($q) => $q->whereNotNull("own_price.currency_prices->{$currency}")->whereNull("variant_price.currency_prices->{$currency}"));
                }
            }));
    }

    /**
     * @description Products with pieces at a deleted variant (they came back after it was deleted) - nobody can sell them.
     */
    public function scopeStrandedStock($query)
    {
        return $query->whereHas('variants', fn ($variants) => $variants->onlyTrashed()->where('stock_quantity', '>', 0));
    }

    /**
     * @description Products of a category and of everything under it.
     * @param int $categoryId Category.
     */
    public function scopeInCategory($query, int $categoryId)
    {
        $ids = ShopCategory::withDescendants($categoryId);

        return $query->whereHas('categories', fn ($q) => $q->whereIn('shop_categories.id', $ids));
    }

    /**
     * Returns the URL of the primary product image.
     */
    public function getPrimaryImageUrl(): ?string
    {
        return $this->primaryImage?->getUrl() ?? null;
    }

    /**
     * Returns all images ordered by sort_order.
     */
    public function getOrderedImages()
    {
        return $this->images()->orderBy('sort_order')->get();
    }

    /**
     * Synchronizes the product categories and updates the primary category mirror; a change of
     * the categories is written into the history of the product (issue #82).
     * * @param array $categoryIds
     * @param int|null $primaryId
     * @return void
     */
    public function syncCategories(array $categoryIds, ?int $primaryId): void
    {
        // the categories before, for the history of the product (issue #82)
        $before = $this->categories()->pluck('name')->all();
        if (empty($categoryIds)) {
            $this->categories()->detach();
            $this->updateQuietly([
                'category_id' => null,
                'is_active'   => false,
            ]);
            SalePrices::followProduct($this);
            RecordHistory::noteRelation($this, 'categories', $before, []);
            return;
        }

        $pivotData = [];
        foreach (array_values($categoryIds) as $idx => $catId) {
            $pivotData[$catId] = [
                'is_primary' => ($catId === $primaryId) ? 1 : 0,
                'sort_order' => $idx,
            ];
        }

        $this->categories()->sync($pivotData);

        $newPrimary = $primaryId ?? $categoryIds[0];
        if ($this->category_id !== $newPrimary) {
            $this->updateQuietly(['category_id' => $newPrimary]);
        }
        RecordHistory::noteRelation($this, 'categories', $before, $this->categories()->pluck('name')->all());
    }

    /** @description The code is stored without spaces and dashes. */
    public function setEanAttribute(mixed $code): void
    {
        $this->attributes['ean'] = Ean::normalize($code);
    }
}
