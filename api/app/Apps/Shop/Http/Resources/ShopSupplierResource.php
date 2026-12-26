<?php
/**
 * @file ShopSupplierResource.php
 * @path app/Apps/Shop/Http/Resources/ShopSupplierResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Resource transformation for product suppliers.
 * @note The author of the record for the admin (issue #82): WithAuthorship.
 */

namespace App\Apps\Shop\Http\Resources;

use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

/**
 * @description Transforms supplier metadata and links to provided products.
 */
class ShopSupplierResource extends JsonResource
{
    use WithAuthorship;

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            // The form sends it back, a change made meanwhile is not overwritten (RefusesStaleEdit).
            'edit_version' => $this->resource->editVersion(),
            'name'           => $this->name,
            'ico'            => $this->ico,
            'contact_person' => $this->contact_person,
            'email'          => $this->email,
            'phone'          => $this->phone,
            'address'        => $this->address,
            'city'           => $this->city,
            'postal_code'    => $this->postal_code,
            'country'        => $this->country,
            'payment_terms'  => $this->payment_terms,
            'is_active'      => (bool)$this->is_active,
            'notes'          => $this->notes,
            'created_at'     => AppTime::api($this->created_at),
            'updated_at'     => AppTime::api($this->updated_at),
            'deleted_at'     => AppTime::api($this->deleted_at),
            'products'       => ShopProductResource::collection($this->whenLoaded('products')),
        ] + $this->authorshipFields($request);
    }
}
