<?php
/**
 * @file ShopProductImageResource.php
 * @path app/Apps/Shop/Http/Resources/ShopProductImageResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Resource transformation for product imagery.
 */

namespace App\Apps\Shop\Http\Resources;

use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @description Transforms product image metadata, providing resolvable URLs for the frontend.
 */
class ShopProductImageResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'product_id' => $this->product_id,
            'variant_id' => $this->variant_id,
            'image_path' => $this->image_path,
            'url'        => $this->getUrl(),
            'alt_text'   => $this->alt_text,
            'is_primary' => (bool)$this->is_primary,
            'sort_order' => $this->sort_order,
            'created_at' => AppTime::api($this->created_at),
        ];
    }
}
