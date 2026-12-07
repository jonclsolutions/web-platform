<?php
/**
 * @file ShopProductResource.php
 * @path app/Apps/Shop/Http/Resources/ShopProductResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Resource transformation for products including categories, suppliers, and variants.
 * @note The author of the record for the admin (issue #82): WithAuthorship.
 */

namespace App\Apps\Shop\Http\Resources;

use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use App\Apps\Shop\Http\Resources\Concerns\DetectsPublicShopRequest;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

/**
 * @description Transforms the ShopProduct model into a comprehensive JSON response for the store frontend.
 */
class ShopProductResource extends JsonResource
{
    use DetectsPublicShopRequest, WithAuthorship;

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'category_id' => $this->category_id,
            'category'    => new ShopCategoryResource($this->whenLoaded('category')),
            'categories'  => $this->relationLoaded('categories') && $this->categories
                ? $this->categories->map(fn($cat) => [
                    'id'         => $cat->id,
                    'name'       => $cat->name,
                    'slug'       => $cat->slug,
                    'is_primary' => (bool) ($cat->pivot?->is_primary ?? false),
                    'sort_order' => (int)  ($cat->pivot?->sort_order ?? 0),
                ])->values()->all()
                : [],
            'supplier_id' => $this->supplier_id,
            'supplier'    => new ShopSupplierResource($this->whenLoaded('supplier')),
            'name'              => $this->name,
            'slug'              => $this->slug,
            'description'       => $this->description,
            'short_description' => $this->short_description,
            'name_en'              => $this->name_en,
            'description_en'       => $this->description_en,
            'short_description_en' => $this->short_description_en,
            'prices' => $this->prices ? array_merge([
                'vat_rate'              => $this->prices->vat_rate,
                'price_eur_with_vat'    => $this->prices->price_eur_with_vat,
                'price_eur_without_vat' => $this->prices->price_eur_without_vat,
            ], $this->isPublicShopRequest($request) ? [] : [
                'cost_price_eur'        => $this->prices->cost_price_eur,
            ]) : null,
            'sku'                 => $this->sku,
            'stock_quantity'      => $this->stockFor($request, $this->stock_quantity),  // capped publicly (finding #26)
            'stock_warning_level' => $this->when(!$this->isPublicShopRequest($request), $this->stock_warning_level),
            'is_active'           => (bool) $this->is_active,
            'is_featured'         => (bool) $this->is_featured,
            'primary_image'       => new ShopProductImageResource($this->whenLoaded('primaryImage')),
            'images'              => ShopProductImageResource::collection($this->whenLoaded('images')),
            'variants'            => ShopProductVariantResource::collection($this->whenLoaded('variants')),
            'created_at'          => AppTime::api($this->created_at),
            'updated_at'          => AppTime::api($this->updated_at),
            'deleted_at'          => AppTime::api($this->deleted_at),
        ] + $this->authorshipFields($request);
    }
}
