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

use App\Apps\Shop\Http\Resources\Concerns\DetectsPublicShopRequest;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

/**
 * @description Transforms shipping provider data for use in checkout and shipping estimation.
 */
class ShopShippingMethodResource extends JsonResource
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
            'id'                      => $this->id,
            // The form sends it back, a change made meanwhile is not overwritten (RefusesStaleEdit).
            'edit_version' => $this->resource->editVersion(),
            'code'                    => $this->code,
            'name'                    => $this->textFor($request, 'name'),
            'description'             => $this->textFor($request, 'description'),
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
            'delivery_days_min'       => $this->delivery_days_min,
            'delivery_days_max'       => $this->delivery_days_max,
            'is_active'               => (bool)$this->is_active,
            'sort_order'              => $this->sort_order,
            'created_at'              => AppTime::api($this->created_at),
            'updated_at'              => AppTime::api($this->updated_at),
            'deleted_at'              => AppTime::api($this->deleted_at),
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
            'id'                    => $this->id,
            'name'                  => $this->textFor($request, 'name'),
            'description'           => $this->textFor($request, 'description'),
            'shipping_type'         => $this->shipping_type,
            'countries'             => array_values($this->countries ?? []),
            'requires_pickup_point' => (bool) $this->requires_pickup_point,
            'delivery_days_min'     => $this->delivery_days_min,
            'delivery_days_max'     => $this->delivery_days_max,
        ];
    }
}
