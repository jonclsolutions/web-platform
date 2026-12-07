<?php
/**
 * @file ShopProductVariantResource.php
 * @path app/Apps/Shop/Http/Resources/ShopProductVariantResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Resource transformation for product variants.
 */

namespace App\Apps\Shop\Http\Resources;

use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use App\Apps\Shop\Http\Resources\Concerns\DetectsPublicShopRequest;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @description Transforms variant data, providing specific attribute and pricing details.
 */
class ShopProductVariantResource extends JsonResource
{
    use DetectsPublicShopRequest;

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'product_id'        => $this->product_id,
            'variant_name'      => $this->variant_name,
            'attribute_1_name'  => $this->attribute_1_name,
            'attribute_1_value' => $this->attribute_1_value,
            'attribute_2_name'  => $this->attribute_2_name,
            'attribute_2_value' => $this->attribute_2_value,
            'sku_variant'       => $this->sku_variant,
            'prices'            => $this->relationLoaded('prices') && $this->prices ? array_merge([
                'vat_rate'              => (float) $this->prices->vat_rate,
                'price_eur_without_vat' => (float) $this->prices->price_eur_without_vat,
                'price_eur_with_vat'    => (float) $this->prices->price_eur_with_vat,
            ], $this->isPublicShopRequest($request) ? [] : [
                'cost_price_eur'        => (float) $this->prices->cost_price_eur,
            ]) : null,
            'images'            => $this->whenLoaded('images', ShopProductImageResource::collection($this->images)),
            'stock_quantity'    => $this->stockFor($request, $this->stock_quantity),  // capped publicly (finding #26)
            'created_at'        => AppTime::api($this->created_at),
            'updated_at'        => AppTime::api($this->updated_at),
            'deleted_at'        => AppTime::api($this->deleted_at),
        ];
    }
}
