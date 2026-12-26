<?php
/**
 * @file ShopCategory.php
 * @path app/Apps/Shop/Models/ShopCategory.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model representing product categories in the shop system.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - its own history (RecordHistory).
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use App\Apps\Shop\Models\Concerns\HasOldSlugs;
use App\Apps\Shop\Models\Concerns\HasTranslations;
use App\Apps\Shop\Models\Concerns\HasUniqueSlug;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasEditVersion;
use App\Models\Concerns\HasHistory;

/**
 * @description Manages hierarchical product categories and their relationship to products.
 *
 * @property int $id The unique identifier.
 * @property string $name The display name of the category.
 * @property string $slug The URL-friendly identifier.
 * @property bool $is_active Toggle for category visibility.
 */
class ShopCategory extends Model
{
    use HasAuthorship, HasHistory, HasEditVersion, HasUniqueSlug, HasOldSlugs, HasTranslations;

    /** @var array{0: string, 1: string} Addresses from before (HasOldSlugs). */
    public const OLD_SLUGS = ['shop_category_old_slugs', 'category_id'];

    /** @var string[] Not a part of the edited values: its place is moved with the other categories. */
    public const EDIT_VERSION_IGNORES = ['sort_order'];

    /** @description Texts in the other languages of the e-shop (field => characters) and the ones with line breaks (HasTranslations). */
    public const TRANSLATED = ['name' => 150, 'description' => 2000];
    public const MULTILINE = ['description'];

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    protected $fillable = [
        'name',
        'slug',
        'description',
        'parent_id',
        'image_path',
        'is_active',
        'sort_order',
    ];

    /**
     * @var array<string, string> The attributes that should be cast to native types.
     */
    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
        'parent_id' => 'integer',
    ];

    /**
     * @description Address of the image.
     * @return string|null
     */
    public function imageUrl(): ?string
    {
        return $this->image_path ? asset('storage/' . $this->image_path) : null;
    }

    /**
     * @description Categories the e-shop shows: switched on, with every category above them switched on.
     * @return array<int, int> Ids.
     */
    public static function shownIds(): array
    {
        $all = self::query()->get(['id', 'parent_id', 'is_active'])->keyBy('id');

        return $all->filter(function (ShopCategory $category) use ($all): bool {
            // At most as many steps as there are categories - a circle in the data must not hang.
            for ($steps = $all->count(); $category && $steps >= 0; $steps--) {
                if (! $category->is_active) {
                    return false;
                }
                $category = $category->parent_id ? $all->get($category->parent_id) : null;
            }

            return true;
        })->keys()->all();
    }

    /**
     * @description A category with everything under it.
     * @param int $id The category.
     * @return array<int, int> Ids, the category first.
     */
    public static function withDescendants(int $id): array
    {
        $children = self::query()->whereNotNull('parent_id')->get(['id', 'parent_id'])->groupBy('parent_id');
        $ids = [$id];
        for ($i = 0; $i < count($ids); $i++) {
            foreach ($children->get($ids[$i], []) as $child) {
                if (! in_array($child->id, $ids, true)) {
                    $ids[] = $child->id;
                }
            }
        }

        return $ids;
    }

    /**
     * @description A category by its address, else by its id (links from before the addresses), else by an address it had before.
     * @param string $slugOrId Address or id.
     * @return self|null
     */
    public static function bySlugOrId(string $slugOrId): ?self
    {
        return self::query()->where('slug', $slugOrId)->first() ?? (ctype_digit($slugOrId) ? self::query()->find((int) $slugOrId) : null) ?? self::query()->find(self::idByOldSlug($slugOrId));
    }

    /**
     * @description Goods that leave the e-shop when the category is switched off: on sale now and in no other shown category.
     * @return int
     */
    public function goodsOnlyHere(): int
    {
        $rest = array_diff(self::shownIds(), self::withDescendants($this->id));
        $onSale = ShopProduct::onSale()->count();

        return $onSale - ShopProduct::onSale()->whereHas('categories', fn ($q) => $q->whereIn('shop_categories.id', $rest))->count();
    }

    /**
     * @description Puts the category behind another one of the same level and numbers the level again.
     * @param int|null $afterId The category before it, null = the first place.
     * @return void
     */
    public function placeAfter(?int $afterId): void
    {
        $ids = self::query()->where('parent_id', $this->parent_id)->whereKeyNot($this->id)->orderBy('sort_order')->orderBy('name')->pluck('id')->all();
        array_splice($ids, $afterId === null ? 0 : (int) array_search($afterId, $ids, true) + 1, 0, [$this->id]);
        foreach ($ids as $index => $id) {
            // The other categories only move over, that is no change of theirs for the history.
            $id === $this->id
                ? $this->update(['sort_order' => $index + 1])
                : self::query()->whereKey($id)->where('sort_order', '!=', $index + 1)->toBase()->update(['sort_order' => $index + 1]);
        }
    }

    /**
     * Get the parent category.
     *
     * @return BelongsTo
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(ShopCategory::class, 'parent_id');
    }

    /**
     * Get the subcategories.
     *
     * @return HasMany
     */
    public function children(): HasMany
    {
        return $this->hasMany(ShopCategory::class, 'parent_id')->orderBy('sort_order', 'asc')->orderBy('name');
    }

    /**
     * Get the products associated with this category.
     *
     * @return BelongsToMany
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(
            ShopProduct::class,
            'shop_product_categories',
            'category_id',
            'product_id'
        )->withPivot(['is_primary', 'sort_order'])->withTimestamps();
    }
}
