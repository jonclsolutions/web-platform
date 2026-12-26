<?php
/**
 * @file ShopManufacturerResource.php
 * @path app/Apps/Shop/Http/Resources/ShopManufacturerResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manufacturer for the admin; the e-shop gets only what the law wants on the page of a product.
 */

namespace App\Apps\Shop\Http\Resources;

use App\Apps\Shop\Http\Resources\Concerns\DetectsPublicShopRequest;
use App\Http\Resources\Concerns\WithAuthorship;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @description One manufacturer.
 */
class ShopManufacturerResource extends JsonResource
{
    use DetectsPublicShopRequest, WithAuthorship;

    /**
     * @description Fields of the manufacturer.
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $shown = [
            'name'              => $this->name,
            'address'           => $this->address,
            'contact'           => $this->contact,
            'eu_person_name'    => $this->eu_person_name,
            'eu_person_address' => $this->eu_person_address,
            'eu_person_contact' => $this->eu_person_contact,
        ];
        if ($this->isPublicShopRequest($request)) {
            return $shown;
        }

        return ['id' => $this->id] + $shown + [
            // The form sends it back, a change made meanwhile is not overwritten (RefusesStaleEdit).
            'edit_version' => $this->resource->editVersion(),
            'outside_eu'     => (bool) $this->outside_eu,
            // The shop itself, its data come from the company profile.
            'is_own'         => (bool) $this->is_own,
            'notes'          => $this->notes,
            'products_count' => $this->whenCounted('products'),
            'created_at'     => AppTime::api($this->created_at),
            'updated_at'     => AppTime::api($this->updated_at),
            'deleted_at'     => AppTime::api($this->deleted_at),
        ] + $this->authorshipFields($request);
    }
}
