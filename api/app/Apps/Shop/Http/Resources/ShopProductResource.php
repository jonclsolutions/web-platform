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

use App\Apps\Shop\Support\Stock;
use App\Support\Time\AppTime;
use App\Apps\Shop\Support\ShopLanguage;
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
        if ($this->isPublicShopRequest($request)) {
            return $this->publicFields($request);
        }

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
            'name'              => $this->textFor($request, 'name'),
            'slug'              => $this->slug,
            'description'       => $this->textFor($request, 'description'),
            'short_description' => $this->textFor($request, 'short_description'),
            'prices' => $this->pricesFor($request, $this->prices),
            // Safety data of the goods (Regulation (EU) 2023/988, Article 19)
            'manufacturer_id'     => $this->manufacturer_id,
            'manufacturer'        => new ShopManufacturerResource($this->whenLoaded('manufacturer')),
            'model_type'          => $this->model_type,
            'safety_info'         => $this->textFor($request, 'safety_info'),
            'gpsr_exempt'         => (bool) $this->gpsr_exempt,
            'sku'                 => $this->sku,
            'ean'                 => $this->ean,
            // Codes taken away by a restoration, other goods have them now.
            'ean_removed' => $this->when($this->resource->getAttribute('ean_removed') !== null, fn () => $this->resource->getAttribute('ean_removed')),
            'stock_quantity'      => $this->stock_quantity,
            'stock_warning_level' => $this->stock_warning_level,
            'supplier_code'          => $this->supplier_code,
            'supplier_min_quantity'  => $this->supplier_min_quantity,
            'supplier_delivery_days' => $this->supplier_delivery_days,
            'weight'              => $this->weight,
            'unit_code'           => $this->unit_code,
            'unit_quantity'       => $this->unit_quantity,
            'is_active'           => (bool) $this->is_active,
            'is_featured'         => (bool) $this->is_featured,
            'primary_image'       => new ShopProductImageResource($this->whenLoaded('primaryImage')),
            'images'              => ShopProductImageResource::collection($this->whenLoaded('images')),
            'variants'            => ShopProductVariantResource::collection($this->whenLoaded('variants')),
            // Fingerprint of the edited values (only the detail) - the form sends it back when it saves.
            'edit_version'        => $this->when($this->relationLoaded('images'), fn () => $this->resource->editVersion()),
            // Variants in the trash (only the detail of the admin).
            'deleted_variants'    => $this->whenLoaded('deletedVariants', fn () => $this->deletedVariants->map(fn ($variant) => [
                'id' => $variant->id, 'variant_name' => $variant->variant_name, 'sku_variant' => $variant->sku_variant, 'deleted_at' => AppTime::api($variant->deleted_at),
                // Pieces that came back after the variant was deleted.
                'stock_quantity' => (int) $variant->stock_quantity,
            ])->all()),
            // Pieces of open orders that will belong to one of the first variants (only the detail of a product without them).
            'waiting_pieces'      => $this->when($this->relationLoaded('deletedVariants') && $this->relationLoaded('variants') && $this->variants->isEmpty(), fn () => Stock::waitingWithoutVariant((int) $this->id)),
            'created_at'          => AppTime::api($this->created_at),
            'updated_at'          => AppTime::api($this->updated_at),
            'deleted_at'          => AppTime::api($this->deleted_at),
        ] + $this->translationsFor($request) + $this->authorshipFields($request);
    }

    /**
     * @description What the storefront needs, nothing else: no internal ids, dates and settings.
     * @param Request $request Current request.
     * @return array<string, mixed>
     */
    private function publicFields(Request $request): array
    {
        return [
            'id'                => $this->id,
            'slug'              => $this->slug,
            'sku'               => $this->sku,
            'ean'               => $this->ean,
            'name'              => $this->textFor($request, 'name'),
            'short_description' => $this->textFor($request, 'short_description'),
            'description'       => $this->textFor($request, 'description'),
            'category'          => new ShopCategoryResource($this->whenLoaded('category')),
            'categories'        => $this->whenLoaded('categories', fn () => $this->categories->map(fn ($category) => ['id' => $category->id, 'name' => $category->textIn('name', ShopLanguage::of($request)), 'slug' => $category->slug])->all()),
            'prices'            => $this->pricesFor($request, $this->prices),
            // Price in the catalogue (ListPrice, only the list) and whether some variants cost more ("from").
            'list_price'        => $this->when(array_key_exists('list_price', $this->resource->getAttributes()), fn () => (float) $this->list_price),
            'price_from'        => $this->when(array_key_exists('list_price', $this->resource->getAttributes()), fn () => (float) $this->list_price_max > (float) $this->list_price),
            // Unit the price is told for and the contents of the (shown) package.
            'unit_code'         => $this->unit_code,
            'unit_quantity'     => array_key_exists('list_contents', $this->resource->getAttributes()) ? $this->list_contents : $this->unit_quantity,
            'list_sale'         => $this->when(array_key_exists('list_sale', $this->resource->getAttributes()), fn () => $this->list_sale),
            // {average, count}, only goods with some reviews.
            'reviews'           => $this->when((bool) $this->resource->getAttribute('list_reviews'), fn () => $this->list_reviews),
            // Safety data of the goods (Regulation (EU) 2023/988, Article 19)
            'manufacturer'      => new ShopManufacturerResource($this->whenLoaded('manufacturer')),
            'model_type'        => $this->model_type,
            'safety_info'       => $this->textFor($request, 'safety_info'),
            'stock_quantity'    => $this->stockFor($request, $this->stock_quantity),  // capped (finding #26)
            'is_featured'       => (bool) $this->is_featured,
            'primary_image'     => new ShopProductImageResource($this->whenLoaded('primaryImage')),
            'images'            => ShopProductImageResource::collection($this->whenLoaded('images')),
            'variants'          => ShopProductVariantResource::collection($this->whenLoaded('variants')),
        ];
    }
}
