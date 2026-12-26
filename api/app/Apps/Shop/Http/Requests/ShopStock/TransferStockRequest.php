<?php

/**
 * @file TransferStockRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopStock/TransferStockRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Goods moved from one warehouse to another.
 * @dependencies WarehouseChoice
 */

namespace App\Apps\Shop\Http\Requests\ShopStock;

use App\Apps\Shop\Support\WarehouseAccess;
use App\Apps\Shop\Support\WarehouseChoice;
use Illuminate\Foundation\Http\FormRequest;

class TransferStockRequest extends FormRequest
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
            // Only from an own place, unless the account may move goods between all of them.
            'from'               => ['required', ...(WarehouseAccess::movesAnywhere($this) ? WarehouseChoice::anyRules() : WarehouseChoice::rules($this))],
            // The goods may go to a place somebody else takes care of.
            'to'                 => ['required', 'different:from', ...WarehouseChoice::anyRules()],
            'document'           => 'nullable|string|max:100',
            'note'               => 'nullable|string|max:500',
            'items'              => 'required|array|min:1|max:200',
            'items.*.product_id' => 'required|integer',
            'items.*.variant_id' => 'nullable|integer',
            'items.*.pieces'     => 'required|integer|between:1,100000',
        ];
    }
}
