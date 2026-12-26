<?php

/**
 * @file PackOrdersRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopOrder/PackOrdersRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Orders whose goods are packed.
 * @dependencies AdvanceOrdersRequest
 */

namespace App\Apps\Shop\Http\Requests\ShopOrder;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @description Body of POST shop/orders/packing.
 */
class PackOrdersRequest extends FormRequest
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
            'ids'   => ['required', 'array', 'min:1', 'max:' . AdvanceOrdersRequest::MAX],
            'ids.*' => ['integer', 'distinct'],
        ];
    }
}
