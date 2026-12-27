<?php
/**
 * @file StoreShopShippingMethodRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopShippingMethod/StoreShopShippingMethodRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation logic for creating new shop shipping methods.
 */

namespace App\Apps\Shop\Http\Requests\ShopShippingMethod;

use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Models\ShopShippingMethod;
use Illuminate\Foundation\Http\FormRequest;
use App\Apps\Shop\Support\DeliveryCountries;
use Illuminate\Validation\Rule;

/**
 * @description Handles request validation for storing new shipping methods, including default value initialization.
 */
class StoreShopShippingMethodRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool { return true; }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'code'                    => 'required|string|max:50|unique:shop_shipping_methods,code',
            'name'                    => 'required|string|max:100',
            'description'             => 'nullable|string',
            // Texts in the other languages of the e-shop.
            ...ShopShippingMethod::translationRules(),
            'shipping_type'           => ['required', Rule::in(ShopShippingMethod::TYPES)],
            'countries'               => $this->input('shipping_type') === ShopShippingMethod::STORE_PICKUP ? 'nullable' : 'required|array|min:1',
            'countries.*'             => ['string', Rule::in(DeliveryCountries::EU)],
            'base_price'              => 'required|numeric|min:0',
            'allows_cod'              => 'boolean',
            'cod_price'               => 'nullable|numeric|min:0',
            'free_shipping_threshold' => 'nullable|numeric|min:0',
            // Prices in the other currencies - a method without its price is not offered in the currency.
            'currency_prices'         => ['nullable', Currencies::keysRule()],
            'currency_prices.*'       => 'array:base_price,cod_price,free_shipping_threshold',
            'currency_prices.*.*'     => 'nullable|numeric|min:0|max:99999999',
            'max_weight'              => 'nullable|numeric|min:0',
            'requires_pickup_point'   => 'boolean',
            // Shown to the buyers as a link; {T} = the number of the parcel.
            'tracking_url'            => ['nullable', 'string', 'max:255', 'regex:#^https://#i'],
            'delivery_days_min'       => 'nullable|integer|between:0,365',
            'delivery_days_max'       => ['nullable', 'integer', 'between:0,365', ...(is_numeric($this->input('delivery_days_min')) ? ['gte:delivery_days_min'] : [])],
            'is_active'               => 'boolean',
            'sort_order'              => 'integer',
        ];
    }

    /**
     * Prepare data for validation, setting default values for pricing and status. The pickup in a store has no countries of the delivery (empty = offered to everyone).
     *
     * @return void
     */
    protected function prepareForValidation()
    {
        $this->merge([
            'cod_price'               => $this->input('cod_price') ?: 0,
            'free_shipping_threshold' => $this->input('free_shipping_threshold') ?: 0,
            'is_active'               => $this->has('is_active') ? $this->boolean('is_active') : true,
            ...($this->input('shipping_type') === ShopShippingMethod::STORE_PICKUP ? ['countries' => null] : []),
        ]);
    }
}
