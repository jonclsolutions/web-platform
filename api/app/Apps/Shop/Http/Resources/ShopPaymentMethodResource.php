<?php
/**
 * @file ShopPaymentMethodResource.php
 * @path app/Apps/Shop/Http/Resources/ShopPaymentMethodResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Resource transformation for shop payment methods.
 * @note The author of the record for the admin (issue #82): WithAuthorship.
 */

namespace App\Apps\Shop\Http\Resources;

use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use App\Apps\Shop\Http\Resources\Concerns\DetectsPublicShopRequest;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

/**
 * @description Transforms payment method configuration and metadata for frontend checkout display.
 */
class ShopPaymentMethodResource extends JsonResource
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
        $data = [
            'id'                   => $this->id,
            'code'                 => $this->code,
            'name'                 => $this->name,
            'image_path'           => $this->image_path,
            'image_url'            => $this->image_path ? asset('storage/' . $this->image_path) : null,
            'description'          => $this->description,
            'price'                => $this->price,
            'currencies'           => $this->currencies ?? [],
            'currency_prices'      => (object) ($this->currency_prices ?? []),
            'provider'             => $this->provider,
            'is_external'          => (bool)$this->is_external,
            'bank_account_number'  => $this->bank_account_number,
            'bank_account_code'    => $this->bank_account_code,
            'bank_iban'            => $this->bank_iban,
            'bank_swift_bic'       => $this->bank_swift_bic,
            'variable_symbol_type' => $this->variable_symbol_type,
            'is_active'            => (bool)$this->is_active,
            'sort_order'           => (int)$this->sort_order,
            // The settings of the gateway hold secret keys: only whether they are filled in (shop audit S-02).
            'config_set'           => $this->hasGatewayKeys(),
            'created_at'           => AppTime::api($this->created_at),
            'updated_at'           => AppTime::api($this->updated_at),
            'deleted_at'           => AppTime::api($this->deleted_at),
        ];

        if ($this->isPublicShopRequest($request)) {
            unset($data['config_set']);
        }

        return $data + $this->authorshipFields($request);
    }
}
