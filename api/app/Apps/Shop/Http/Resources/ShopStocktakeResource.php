<?php

/**
 * @file ShopStocktakeResource.php
 * @path app/Apps/Shop/Http/Resources/ShopStocktakeResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description JSON of a stock-taking; with its items when they are loaded.
 * @dependencies ShopStocktake, ShopStocktakeItem, AppTime, WithAuthorship
 */

namespace App\Apps\Shop\Http\Resources;

use App\Apps\Shop\Models\ShopStocktakeItem;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Http\Resources\Concerns\WithAuthorship;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Apps\Shop\Models\ShopStocktake
 */
class ShopStocktakeResource extends JsonResource
{
    use WithAuthorship;

    /**
     * @param Request $request Request.
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'name'             => $this->name,
            'warehouse'        => ShopWarehouse::named($this->warehouse_id),
            'status'           => $this->status,
            'note'             => $this->note,
            'items_count'      => (int) $this->items_count,
            'counted_count'    => (int) $this->counted_count,
            'difference_count' => (int) $this->difference_count,
            'closed_at'        => AppTime::api($this->closed_at),
            'created_at'       => AppTime::api($this->created_at),
            'items'            => $this->whenLoaded('items', fn () => $this->items->map(self::item(...))),
        ] + $this->authorshipFields($request);
    }

    /**
     * @description JSON of an item. The expected pieces are sent only for a counted one - whoever counts should not
     *   know what the system says.
     * @param ShopStocktakeItem $item The item.
     * @return array<string, mixed>
     */
    public static function item(ShopStocktakeItem $item): array
    {
        return [
            'id'           => $item->id,
            'product_name' => $item->product_name,
            'variant_name' => $item->variant_name,
            'sku'          => $item->sku,
            'ean'          => $item->ean,
            'counted'      => $item->counted,
            'expected'     => $item->counted === null ? null : $item->expected,
            'difference'   => $item->difference(),
        ];
    }
}
