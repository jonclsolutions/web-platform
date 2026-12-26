<?php

/**
 * @file ShopStockMovementResource.php
 * @path app/Apps/Shop/Http/Resources/ShopStockMovementResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description JSON of a stock movement for the administration.
 * @dependencies ShopStockMovement, AppTime, WithAuthorship (who entered it)
 */

namespace App\Apps\Shop\Http\Resources;

use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Support\PurchasePrices;
use App\Http\Resources\Concerns\WithAuthorship;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Apps\Shop\Models\ShopStockMovement
 */
class ShopStockMovementResource extends JsonResource
{
    use WithAuthorship;

    /**
     * @param Request $request Request.
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'product_id'   => $this->product_id,
            'variant_id'   => $this->variant_id,
            'product_name' => $this->product_name,
            'variant_name' => $this->variant_name,
            'sku'          => $this->sku,
            'warehouse'    => ShopWarehouse::named($this->warehouse_id),
            'pieces'       => $this->pieces,
            'stock_after'  => $this->stock_after,
            'reason'       => $this->reason,
            'order_id'     => $this->order_id,
            'order_number' => $this->getAttribute('order_number'),
            'unit_cost'    => $this->when(PurchasePrices::visibleTo($request), $this->unit_cost),
            'document'     => $this->document,
            'note'         => $this->note,
            'created_at'   => AppTime::api($this->created_at),
        ] + $this->authorshipFields($request);
    }
}
