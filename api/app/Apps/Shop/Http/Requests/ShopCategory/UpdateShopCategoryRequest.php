<?php
/**
 * @file UpdateShopCategoryRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopCategory/UpdateShopCategoryRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation logic for updating existing shop categories.
 */

namespace App\Apps\Shop\Http\Requests\ShopCategory;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;
use App\Apps\Shop\Models\ShopCategory;

/**
 * @description Handles request validation for category updates.
 * @note A name is unique on its level, an address in the whole e-shop.
 */
class UpdateShopCategoryRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool { return true; }

    /**
     * Prepare the data for validation.
     *
     * @return void
     */
    protected function prepareForValidation()
    {
        // The address changes only when it is sent (links lead to it): an empty one is made from the name, a typed one cleaned.
        $category = ShopCategory::find($this->route('id'));
        if ($category && $this->has('slug') && ! $this->filled('slug')) {
            $name = $this->input('name', $category->name);
            $this->merge(['slug' => is_string($name) ? ShopCategory::uniqueSlug($name, $category->id) : null]);
        } elseif ($category && is_string($this->input('slug')) && $this->input('slug') !== $category->slug) {
            $this->merge(['slug' => Str::slug($this->input('slug'))]);
        }
    }

    /**
     * @description Level the category will be on.
     * @return int|null Its parent, null = the first level.
     */
    private function level(): ?int
    {
        $parent = $this->has('parent_id') ? $this->input('parent_id') : ShopCategory::whereKey($this->route('id'))->value('parent_id');

        return is_numeric($parent) ? (int) $parent : null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        $id = $this->route('id');

        return [
            // One name once on a level, one address once in the whole e-shop.
            'name' => ['sometimes', 'required', 'string', 'max:150', Rule::unique('shop_categories')->where(fn ($q) => $q->where('parent_id', $this->level()))->ignore($id)],
            'slug' => ['sometimes', 'required', 'string', 'max:150', Rule::unique('shop_categories')->ignore($id)],
            'description' => 'nullable|string|max:2000',
            // Texts in the other languages of the e-shop.
            ...ShopCategory::translationRules(),
            'parent_id' => ['nullable', 'integer', 'exists:shop_categories,id', Rule::notIn([(int) $id]),
                function (string $attribute, mixed $value, \Closure $fail) use ($id) {
                    if ($value !== null && self::isDescendantOf((int) $value, (int) $id)) {
                        $fail('A category cannot be moved under its own subcategory.');
                    }
                }],
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            // Place on the level: behind this category, null = the first one.
            'after_id' => ['sometimes', 'nullable', 'integer', Rule::notIn([(int) $id]), Rule::exists('shop_categories', 'id')->where(fn ($q) => $q->where('parent_id', $this->level()))],
        ];
    }

    /**
     * @description Whether a category lies below the given one (walks up the parent chain).
     * @param int $categoryId Category to check (the requested new parent).
     * @param int $ancestorId The edited category.
     * @return bool True when `$ancestorId` is an ancestor of `$categoryId`.
     * @note At most 100 levels are walked, so an already broken (cyclic) chain cannot loop forever.
     */
    private static function isDescendantOf(int $categoryId, int $ancestorId): bool
    {
        $current = ShopCategory::whereKey($categoryId)->value('parent_id');
        for ($depth = 0; $current !== null && $depth < 100; $depth++) {
            if ((int) $current === $ancestorId) {
                return true;
            }
            $current = ShopCategory::whereKey($current)->value('parent_id');
        }
        return false;
    }
}
