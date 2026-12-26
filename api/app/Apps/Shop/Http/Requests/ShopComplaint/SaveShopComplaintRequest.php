<?php

/**
 * @file SaveShopComplaintRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopComplaint/SaveShopComplaintRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation of a complaint (new or changed).
 * @dependencies ShopComplaint, AppTime
 */

namespace App\Apps\Shop\Http\Requests\ShopComplaint;

use App\Apps\Shop\Models\ShopComplaint;
use App\Support\Time\AppTime;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @description Goods of an order (order_id with its item), or typed goods without an order. The goods and the order are set only once.
 */
class SaveShopComplaintRequest extends FormRequest
{
    /** @description The permission is checked by the route. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $goods = $this->route('id') ? [] : [
            'order_id'      => 'nullable|integer|exists:shop_orders,id',
            'order_item_id' => 'nullable|integer|required_with:order_id',
            'product_name'  => 'nullable|string|max:255|required_without:order_id',
        ];

        return $goods + [
            'quantity'    => 'required|integer|between:1,100000',
            'name'        => 'required|string|max:200',
            'email'       => 'nullable|email|max:150',
            'phone'       => 'nullable|string|max:30',
            'description' => 'required|string|max:2000',
            'demand'      => ['required', Rule::in(ShopComplaint::DEMANDS)],
            'received_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:' . AppTime::display(now(), 'Y-m-d')],
            // Empty = the legal period; a later day only when the customer agreed.
            'due_on'      => 'nullable|date_format:Y-m-d|after_or_equal:received_on',
            'note'        => 'nullable|string|max:2000',
            'notify'      => 'sometimes|boolean',
        ];
    }
}
