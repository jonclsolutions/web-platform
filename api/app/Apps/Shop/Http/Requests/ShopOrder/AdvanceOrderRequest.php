<?php

/**
 * @file AdvanceOrderRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopOrder/AdvanceOrderRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A step of an order (OrderProgress): which one, its details and whether the buyer gets an e-mail.
 */

namespace App\Apps\Shop\Http\Requests\ShopOrder;

use App\Apps\Shop\Services\OrderProgress;
use App\Apps\Shop\Support\WarehouseChoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdvanceOrderRequest extends FormRequest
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
            'step'            => ['required', Rule::in(OrderProgress::ALL)],
            'tracking_number' => ['nullable', 'string', 'max:100'],
            // Goods of the parcel when it is not everything (ship).
            'items'            => ['sometimes', 'array', 'max:500'],
            'items.*.id'       => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            // Only the goods set aside in this warehouse (ship).
            'warehouse_id'     => ['sometimes', ...WarehouseChoice::rules($this)],
            // Told to the buyer.
            'reason'          => ['nullable', 'string', 'max:500'],
            // Money returned by hand when it is not everything (refund).
            'amount'          => ['nullable', 'numeric', 'min:0.01', 'max:99999999', 'decimal:0,2'],
            // The buyer paid when taking the goods over.
            'paid'            => ['sometimes', 'boolean'],
            // The goods are sent although the buyer has withdrawn from the contract.
            'withdrawn_confirmed' => ['sometimes', 'boolean'],
            'notify'          => ['sometimes', 'boolean'],
        ];
    }
}
