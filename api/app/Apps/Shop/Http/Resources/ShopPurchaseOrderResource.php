<?php

/**
 * @file ShopPurchaseOrderResource.php
 * @path app/Apps/Shop/Http/Resources/ShopPurchaseOrderResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description JSON of an order at a supplier; with its items when they are loaded.
 * @dependencies ShopPurchaseOrder, ShopPurchaseOrderItem, AppTime, WithAuthorship
 */

namespace App\Apps\Shop\Http\Resources;

use App\Apps\Shop\Models\ShopPurchaseOrderItem;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Http\Resources\Concerns\WithAuthorship;
use App\Models\Legal\SiteSetting;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Apps\Shop\Models\ShopPurchaseOrder
 */
class ShopPurchaseOrderResource extends JsonResource
{
    use WithAuthorship;

    /**
     * @param Request $request Request.
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'number'          => $this->number,
            'supplier_id'     => $this->supplier_id,
            'supplier_name'   => $this->supplier_name,
            'supplier'        => $this->whenLoaded('supplier', fn () => $this->supplier?->only(['email', 'phone', 'contact_person'])),
            'warehouse'       => ShopWarehouse::named($this->warehouse_id) + ['address' => $this->when($this->relationLoaded('items'), fn () => $this->warehouse?->address)],
            'status'          => $this->status,
            'note'            => $this->note,
            'pieces'          => (int) $this->pieces,
            'received_pieces' => (int) $this->received_pieces,
            'total_cost'      => round((float) $this->total_cost, 2),
            'expected_on'     => $this->expected_on?->format('Y-m-d'),
            'ordered_at'      => AppTime::api($this->ordered_at),
            'closed_at'       => AppTime::api($this->closed_at),
            'created_at'      => AppTime::api($this->created_at),
            // For the printed order.
            'buyer'           => $this->whenLoaded('items', fn () => SiteSetting::first()?->only(['company_name', 'address', 'ico', 'dic', 'contact_email', 'contact_phone'])),
            'items'           => $this->whenLoaded('items', fn () => $this->items->map(fn (ShopPurchaseOrderItem $item) => $item->only(
                ['id', 'product_id', 'variant_id', 'product_name', 'variant_name', 'sku', 'supplier_code', 'quantity', 'received', 'unit_cost']
            ) + ['missing' => $item->missing()])),
        ] + $this->authorshipFields($request);
    }
}
