<?php

/**
 * @file ReceiveOrderReturnRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopOrder/ReceiveOrderReturnRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Goods of an order that came back: for every line the pieces for the stock and the pieces written off.
 *   How many the customer still has is checked by OrderStock with the order locked.
 */

namespace App\Apps\Shop\Http\Requests\ShopOrder;

use App\Apps\Shop\Support\WarehouseAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReceiveOrderReturnRequest extends FormRequest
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
        return [
            'items'           => 'required|array|min:1|max:500',
            'items.*.id'      => 'required|integer|distinct',
            'items.*.restock' => 'required|integer|between:0,100000',
            'items.*.discard' => 'required|integer|between:0,100000',
            // Where the goods came; empty = where they were sent from.
            'warehouse_id'    => ['sometimes', 'nullable', 'integer', Rule::in(WarehouseAccess::places($this)->modelKeys())],
            'note'            => 'nullable|string|max:500',
            // Sets the state of the order to "returned" together with it.
            'set_returned'    => 'sometimes|boolean',
        ];
    }
}
