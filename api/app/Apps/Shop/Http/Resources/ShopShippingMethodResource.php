<?php
/**
 * @file ShopShippingMethodResource.php
 * @path app/Apps/Shop/Http/Resources/ShopShippingMethodResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Resource transformation for available shipping methods.
 * @note The author of the record for the admin (issue #82): WithAuthorship.
 */

namespace App\Apps\Shop\Http\Resources;

use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

/**
 * @description Transforms shipping provider data for use in checkout and shipping estimation.
 */
class ShopShippingMethodResource extends JsonResource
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
            'id'                      => $this->id,
            'code'                    => $this->code,
            'name'                    => $this->name,
            'description'             => $this->description,
            'shipping_type'           => $this->shipping_type,
            'countries'               => array_values($this->countries ?? []),
            'base_price'              => $this->base_price,
            'allows_cod'              => (bool)$this->allows_cod,
            'cod_price'               => $this->cod_price,
            'free_shipping_threshold' => $this->free_shipping_threshold,
            'currency_prices'         => (object) ($this->currency_prices ?? []),
            'max_weight'              => $this->max_weight,
            'requires_pickup_point'   => (bool)$this->requires_pickup_point,
            'tracking_url'            => $this->tracking_url,
            'logo_path'               => $this->logo_path,
            'delivery_days_min'       => $this->delivery_days_min,
            'delivery_days_max'       => $this->delivery_days_max,
            'is_active'               => (bool)$this->is_active,
            'sort_order'              => $this->sort_order,
            'created_at'              => AppTime::api($this->created_at),
            'updated_at'              => AppTime::api($this->updated_at),
            'deleted_at'              => AppTime::api($this->deleted_at),
        ] + $this->authorshipFields($request);
    }
}
