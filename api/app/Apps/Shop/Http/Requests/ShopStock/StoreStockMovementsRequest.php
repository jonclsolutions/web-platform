<?php

/**
 * @file StoreStockMovementsRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopStock/StoreStockMovementsRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Movement of goods entered by hand: a receipt of several items, a correction (+ / -) or pieces written
 *   off as damaged / missing. A correction needs a note - later nobody remembers why.
 * @dependencies ShopStockMovement
 */

namespace App\Apps\Shop\Http\Requests\ShopStock;

use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Support\WarehouseChoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStockMovementsRequest extends FormRequest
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
        // Only a correction may go both ways, the other reasons say the direction by themselves.
        $pieces = $this->input('reason') === ShopStockMovement::CORRECTION ? ['not_in:0', 'between:-100000,100000'] : ['between:1,100000'];

        return [
            'reason'             => ['required', Rule::in(ShopStockMovement::MANUAL)],
            // Empty = the main one.
            'warehouse_id'       => WarehouseChoice::rules($this),
            'document'           => 'nullable|string|max:100',
            'note'               => ['nullable', Rule::requiredIf($this->input('reason') !== ShopStockMovement::RECEIPT), 'string', 'max:500'],
            // Puts the purchase price of a receipt to the product as well.
            'update_cost'        => 'sometimes|boolean',
            'items'              => 'required|array|min:1|max:200',
            'items.*.product_id' => 'required|integer',
            'items.*.variant_id' => 'nullable|integer',
            'items.*.pieces'     => ['required', 'integer', ...$pieces],
            'items.*.unit_cost'  => 'nullable|numeric|min:0|max:9999999',
        ];
    }
}
