<?php
/**
 * @file UpdateShopShippingMethodRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopShippingMethod/UpdateShopShippingMethodRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation logic for updating existing shop shipping methods.
 */

namespace App\Apps\Shop\Http\Requests\ShopShippingMethod;

use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Models\ShopShippingMethod;
use Illuminate\Foundation\Http\FormRequest;
use App\Apps\Shop\Support\DeliveryCountries;
use Illuminate\Validation\Rule;

/**
 * @description Handles request validation for updating shipping method configurations, ensuring unique codes.
 */
class UpdateShopShippingMethodRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool { return true; }

    /**
     * @description A store is where it is: picking up there has no countries of the delivery (empty = offered to everyone).
     */
    protected function prepareForValidation(): void
    {
        if ($this->input('shipping_type') === ShopShippingMethod::STORE_PICKUP) {
            $this->merge(['countries' => null]);
        }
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
            'code'                    => 'required|string|max:50|unique:shop_shipping_methods,code,' . $id,
            'name'                    => 'required|string|max:100',
            'description'             => 'nullable|string',
            // Texts in the other languages of the e-shop.
            ...ShopShippingMethod::translationRules(),
            'shipping_type'           => ['required', Rule::in(ShopShippingMethod::TYPES)],
            'countries'               => $this->input('shipping_type') === ShopShippingMethod::STORE_PICKUP ? 'nullable' : 'sometimes|required|array|min:1',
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
}
