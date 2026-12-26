<?php
/**
 * @file ShopCategoryResource.php
 * @path app/Apps/Shop/Http/Resources/ShopCategoryResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Resource transformation for shop categories, including parent/child relationships.
 * @note The author of the record for the admin (issue #82): WithAuthorship.
 */

namespace App\Apps\Shop\Http\Resources;

use App\Apps\Shop\Http\Resources\Concerns\DetectsPublicShopRequest;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

/**
 * @description Transforms ShopCategory model data, supporting nested children via relationship loading.
 */
class ShopCategoryResource extends JsonResource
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
            'id' => $this->id,
            // The form sends it back, a change made meanwhile is not overwritten (RefusesStaleEdit).
            'edit_version' => $this->resource->editVersion(),
            'name' => $this->textFor($request, 'name'),
            'slug' => $this->slug,
            'description' => $this->textFor($request, 'description'),
            'parent_id' => $this->parent_id,
            'image_url' => $this->imageUrl(),
            'is_active' => (bool)$this->is_active,
            'sort_order' => $this->sort_order,
            'products_count' => $this->products_count ?? 0,
            // Goods in the trash, they would be left without a category (only the administration counts them).
            'trashed_products_count' => $this->whenCounted('trashed_products'),
            'created_at' => AppTime::api($this->created_at),
            'updated_at' => AppTime::api($this->updated_at),

            'parent_name' => $this->parent?->name,
            'children' => ShopCategoryResource::collection($this->whenLoaded('children')),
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
            'id'             => $this->id,
            'name'           => $this->textFor($request, 'name'),
            'slug'           => $this->slug,
            'description'    => $this->textFor($request, 'description'),
            'parent_id'      => $this->parent_id,
            'image_url'      => $this->imageUrl(),
            // A product may be in a category that is switched off: its name is no link then.
            'is_active'      => (bool) $this->is_active,
        ];
    }
}
