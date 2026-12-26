<?php

/**
 * @file SaveShopPurchaseOrderRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopPurchaseOrder/SaveShopPurchaseOrderRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation of an order at a supplier (new or changed).
 */

namespace App\Apps\Shop\Http\Requests\ShopPurchaseOrder;

use App\Apps\Shop\Models\ShopPurchaseOrder;
use App\Apps\Shop\Support\WarehouseChoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @description The goods are required only while the order is a draft.
 */
class SaveShopPurchaseOrderRequest extends FormRequest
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
        $id = $this->route('id');
        $common = ['warehouse_id' => [...($id ? ['sometimes'] : []), ...WarehouseChoice::rules($this)], 'expected_on' => 'nullable|date_format:Y-m-d', 'note' => 'nullable|string|max:500'];
        if ($id && ShopPurchaseOrder::whereKey($id)->value('status') !== ShopPurchaseOrder::DRAFT) {
            return $common;
        }

        return $common + [
            'supplier_id'        => ['required', 'integer', Rule::exists('shop_suppliers', 'id')->whereNull('deleted_at')],
            'ordered'            => 'sometimes|boolean',
            'items'              => 'required|array|min:1|max:200',
            'items.*.product_id' => 'required|integer',
            'items.*.variant_id' => 'nullable|integer',
            'items.*.quantity'   => 'required|integer|between:1,100000',
            'items.*.unit_cost'  => 'nullable|numeric|min:0|max:9999999',
        ];
    }
}
