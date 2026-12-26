<?php
/**
 * @file StoreShopProductRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopProduct/StoreShopProductRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation logic for creating new shop products, including support for variants, localized descriptions, and multi-category assignments.
 */

namespace App\Apps\Shop\Http\Requests\ShopProduct;

use App\Apps\Shop\Support\UnitPrice;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Support\Ean;
use App\Apps\Shop\Support\VariantValues;
use App\Apps\Shop\Support\SaleRules;
use App\Apps\Shop\Support\Currencies;
use App\Support\Time\AppTime;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;

/**
 * @description Handles request validation for product creation.
 * @note Performs automated slug generation and enforces business rules like preventing active status for uncategorized products.
 */
class StoreShopProductRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'category_id'    => 'nullable|integer|exists:shop_categories,id',
            'category_ids'   => 'nullable|array',
            'category_ids.*' => 'integer|exists:shop_categories,id',
            'supplier_id'    => 'nullable|integer|exists:shop_suppliers,id',

            // Safety data shown with the goods (Regulation (EU) 2023/988).
            'manufacturer_id' => ['nullable', 'integer', Rule::exists('shop_manufacturers', 'id')->withoutTrashed()],
            'model_type'      => 'nullable|string|max:150',
            'safety_info'     => 'nullable|string|max:5000',
            'gpsr_exempt'     => 'boolean',

            'name'              => 'required|string|max:200',
            'slug'              => 'nullable|string|max:200|unique:shop_products,slug',
            'description'       => 'nullable|string',
            'short_description' => 'nullable|string|max:500',

            // Texts in the other languages of the e-shop.
            ...ShopProduct::translationRules(),

            'prices'                       => 'required|array',
            'prices.vat_rate'              => 'required|numeric|between:0,100',
            'prices.price_eur_without_vat' => 'nullable|numeric', // calculated from the price with VAT
            'prices.price_eur_with_vat'    => 'required|numeric|gt:0',
            'prices.cost_price_eur'        => 'nullable|numeric|min:0',
            ...Currencies::amountRules('prices.currency_prices'),
            // Sale prices, lower than the regular ones, and the days they apply (both included).
            ...SaleRules::of('prices'),
            'prices.sale_from' => 'nullable|date_format:Y-m-d',
            'prices.sale_to'   => ['nullable', 'date_format:Y-m-d', 'after_or_equal:' . (AppTime::isDay($this->input('prices.sale_from')) ? $this->input('prices.sale_from') : '1970-01-01')],

            'sku'                => 'nullable|string|max:50|unique:shop_products,sku',
            'stock_quantity'     => 'nullable|integer|min:0',
            'stock_warning_level'=> 'nullable|integer|min:0',
            // What the supplier says about the goods.
            'supplier_code' => 'nullable|string|max:100',
            'supplier_min_quantity' => 'nullable|integer|between:1,100000',
            'supplier_delivery_days' => 'nullable|integer|between:0,365',
            'weight'             => 'nullable|numeric|between:0,99999', // kg, for the limits of the carriers
            ...UnitPrice::rules(),

            'is_active' => [
                'boolean',
                function ($attribute, $value, $fail) {
                    $hasCategory = $this->filled('category_id') || ($this->filled('category_ids') && count((array)$this->input('category_ids')) > 0);
                    if ($value && !$hasCategory) {
                        $fail('Product cannot be set as active without an assigned category.');
                    }
                }
            ],
            'is_featured'=> 'boolean',

            'images'               => 'nullable|array|max:10',
            'images.*.file'        => 'required_with:images|image|mimes:jpeg,png,jpg,webp|max:5120',
            'images.*.alt_text'    => 'nullable|string|max:200',
            'images.*.is_primary'  => 'boolean',
            'images.*.sort_order'  => 'nullable|integer|min:0',

            'variants'                             => 'nullable|array|max:50',
            'variants.*.variant_name'              => 'required_with:variants|string|max:100',
            ...Ean::rules($this, null),
            ...VariantValues::rules('variants.*.attribute_value_ids'),
            'variants.*.sku_variant'               => 'nullable|string|max:50|unique:shop_product_variants,sku_variant',
            'variants.*.stock_quantity'            => 'nullable|integer|min:0',
            // Pieces at which to warn about the variant, empty = when it is sold out.
            ...ShopProductVariant::translationRules('variants.*.translations'),
            'variants.*.supplier_code' => 'nullable|string|max:100',
            'variants.*.stock_warning_level' => 'nullable|integer|min:0|max:1000000',
            'variants.*.weight' => 'nullable|numeric|between:0,99999',

            'variants.*.prices'                          => 'required_with:variants|array',
            'variants.*.prices.vat_rate'                 => 'required_with:variants.*.prices|numeric|between:0,100',
            'variants.*.prices.price_eur_without_vat'    => 'nullable|numeric', // calculated from the price with VAT
            'variants.*.prices.price_eur_with_vat'       => 'required_with:variants.*.prices|numeric|gt:0',
            'variants.*.prices.cost_price_eur'           => 'nullable|numeric|min:0',
            ...Currencies::amountRules('variants.*.prices.currency_prices'),
            ...SaleRules::of('variants.*.prices'),

            // Images of a variant: the same rules as the images of the product.
            'variants.*.images'                          => 'nullable|array|max:10',
            'variants.*.images.*.file'                   => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
        ];
    }

    /**
     * Get custom messages for validation errors.
     *
     * @return array
     */
    public function messages(): array
    {
        return [
            'name.required'                            => 'Product name is required.',
            'variants.*.images.*.file.image'           => 'File must be an image.',
            'variants.*.images.*.file.max'             => 'Image is too large (max 5MB).',
            'prices.price_eur_with_vat.gt'             => 'Price in EUR including VAT must be greater than 0.',
        ];
    }

    /**
     * Prepare data for validation, including generating slugs and setting defaults.
     *
     * @return void
     */
    protected function prepareForValidation(): void
    {
        // is_string: a name of another type is refused by the rules, not a 500 (audit 2026-11-30 R-01).
        if (is_string($this->input('name')) && $this->filled('name') && ! $this->filled('slug')) {
            $this->merge(['slug' => ShopProduct::uniqueSlug($this->input('name'))]);
        } elseif (is_string($this->input('slug'))) {
            // A typed address is cleaned, a taken one is refused by the rules.
            $this->merge(['slug' => Str::slug($this->input('slug'))]);
        }

        $this->merge([
            'is_active'           => $this->boolean('is_active'),
            'is_featured'         => $this->boolean('is_featured'),
            'stock_quantity'      => $this->input('stock_quantity', 0),
            'stock_warning_level' => $this->input('stock_warning_level', 10),
        ]);

        if (! $this->filled('category_id') && $this->filled('category_ids')) {
            $ids = (array) $this->input('category_ids');
            $this->merge(['category_id' => (int) reset($ids)]);
        }
    }
}
