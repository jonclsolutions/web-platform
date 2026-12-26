<?php
/**
 * @file StoreShopCategoryRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopCategory/StoreShopCategoryRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation logic for creating new shop categories, including automated slug generation.
 */

namespace App\Apps\Shop\Http\Requests\ShopCategory;

use App\Apps\Shop\Models\ShopCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * @description Handles request validation for new shop categories.
 * @note Automatically generates a slug from the name if absent and ensures category structure integrity.
 */
class StoreShopCategoryRequest extends FormRequest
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
        // An empty address is made from the name, a typed one cleaned.
        if (is_string($this->input('name')) && ! $this->filled('slug')) {
            $this->merge(['slug' => ShopCategory::uniqueSlug($this->input('name'))]);
        } elseif (is_string($this->input('slug'))) {
            $this->merge(['slug' => Str::slug($this->input('slug'))]);
        }

        $this->merge([
            'is_active' => $this->boolean('is_active', false)
        ]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            // One name once on a level, one address once in the whole e-shop.
            'name' => ['required', 'string', 'max:150', Rule::unique('shop_categories')->where(fn ($q) => $q->where('parent_id', $this->input('parent_id') ?: null))],
            'slug' => ['required', 'string', 'max:150', Rule::unique('shop_categories')],
            'description' => 'nullable|string|max:2000',
            // Texts in the other languages of the e-shop.
            ...ShopCategory::translationRules(),
            'parent_id' => 'nullable|integer|exists:shop_categories,id',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
