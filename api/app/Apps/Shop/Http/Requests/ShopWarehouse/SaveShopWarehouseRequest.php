<?php

/**
 * @file SaveShopWarehouseRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopWarehouse/SaveShopWarehouseRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation of a warehouse or a store (new and edited).
 */

namespace App\Apps\Shop\Http\Requests\ShopWarehouse;

use App\Apps\Shop\Models\ShopWarehouse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * @description Customers have to know where to go: a place they pick orders up at needs its address.
 */
class SaveShopWarehouseRequest extends FormRequest
{
    /** @description The permission is checked by the route. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @description Rules of the fields.
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name'          => ['required', 'string', 'min:2', 'max:100', Rule::unique('shop_warehouses', 'name')->ignore($this->route('id'))->whereNull('deleted_at')],
            'type'          => ['required', Rule::in(ShopWarehouse::TYPES)],
            'pickup'        => 'required|boolean',
            'address'       => ['nullable', 'string', 'max:255', Rule::requiredIf($this->boolean('pickup'))],
            'opening_hours' => 'nullable|string|max:500',
            'phone'         => 'nullable|string|max:30',
            'sort_order'    => 'nullable|integer|between:-1000,1000',
            'notes'         => 'nullable|string|max:1000',
            // Accounts that take care only of this place (and the other ones they are in).
            'user_ids'      => 'sometimes|nullable|array|max:500',
            'user_ids.*'    => ['integer', 'distinct', Rule::exists('users', 'id')],
        ];
    }

    /**
     * @description Validated values with the order as a number.
     * @return array<string, mixed>
     */
    public function values(): array
    {
        return ['sort_order' => (int) $this->input('sort_order')] + Arr::except($this->validated(), 'user_ids');
    }
}
