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

use App\Apps\Shop\Models\ShopAttributeValue;
use App\Apps\Shop\Support\ShopLanguage;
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
        if ($this->isPublicShopRequest($request)) {
            return $this->publicFields($request);
        }

        return [
            'id'                => $this->id,
            'product_id'        => $this->product_id,
            'variant_name'      => $this->textFor($request, 'variant_name'),
            // [{value_id, attribute_id, attribute, value}] - only when loaded (ShopProductVariant::OPTIONS).
            'options'           => $this->when($this->relationLoaded('attributeValue1'), fn () => $this->optionsFor($request)),
            'sku_variant'       => $this->sku_variant,
            'ean'               => $this->ean,
            // Codes taken away by a restoration, other goods have them now.
            'ean_removed' => $this->when($this->resource->getAttribute('ean_removed') !== null, fn () => $this->resource->getAttribute('ean_removed')),
            'prices'            => $this->relationLoaded('prices') ? $this->pricesFor($request, $this->prices) : null,
            'images'            => $this->whenLoaded('images', ShopProductImageResource::collection($this->images)),
            'stock_quantity'    => $this->stockFor($request, $this->stock_quantity),  // capped publicly (finding #26)
            'stock_warning_level' => $this->stock_warning_level,
            'supplier_code' => $this->supplier_code,
            'weight' => $this->weight,
            'unit_quantity' => $this->unit_quantity,
            'created_at'        => AppTime::api($this->created_at),
            'updated_at'        => AppTime::api($this->updated_at),
            'deleted_at'        => AppTime::api($this->deleted_at),
        ] + $this->translationsFor($request);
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
            'variant_name'      => $this->textFor($request, 'variant_name'),
            // [{value_id, attribute_id, attribute, value}] - only when loaded (ShopProductVariant::OPTIONS).
            'options'           => $this->when($this->relationLoaded('attributeValue1'), fn () => $this->optionsFor($request)),
            'sku_variant'       => $this->sku_variant,
            'ean'               => $this->ean,
            'prices'            => $this->relationLoaded('prices') ? $this->pricesFor($request, $this->prices) : null,
            'unit_quantity'     => $this->unit_quantity,  // null = as the product
            'images'            => ShopProductImageResource::collection($this->whenLoaded('images')),
            'stock_quantity'    => $this->stockFor($request, $this->stock_quantity),  // capped (finding #26)
        ];
    }

    /**
     * @description Values of the attributes; publicly in the language of the customer.
     * @param Request $request Current request.
     * @return array<int, array{value_id: int, attribute_id: int, attribute: ?string, value: ?string}>
     */
    private function optionsFor(Request $request): array
    {
        $lang = $this->isPublicShopRequest($request) ? ShopLanguage::of($request) : null;

        return $this->resource->options()->map(fn (ShopAttributeValue $value) => [
            'value_id'     => $value->id,
            'attribute_id' => $value->attribute_id,
            'attribute'    => $value->attribute?->textIn('name', $lang),
            'value'        => $value->textIn('name', $lang),
        ])->all();
    }
}
