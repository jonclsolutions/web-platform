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

use App\Apps\Shop\Models\ShopPaymentMethod;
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
        if ($this->isPublicShopRequest($request)) {
            return $this->publicFields($request);
        }

        $data = [
            'id'                   => $this->id,
            // The form sends it back, a change made meanwhile is not overwritten (RefusesStaleEdit).
            'edit_version' => $this->resource->editVersion(),
            'code'                 => $this->code,
            'name'                 => $this->textFor($request, 'name'),
            'image_path'           => $this->image_path,
            'image_url'            => $this->image_path ? asset('storage/' . $this->image_path) : null,
            'description'          => $this->textFor($request, 'description'),
            'price'                => $this->price,
            'currencies'           => $this->currencies ?? [],
            'currency_prices'      => (object) ($this->currency_prices ?? []),
            'provider'             => $this->provider,
            'is_external'          => (bool)$this->is_external,
            'rounds_cash'          => (bool)$this->rounds_cash,
            'bank_account_number'  => $this->bank_account_number,
            'bank_account_code'    => $this->bank_account_code,
            'bank_iban'            => $this->bank_iban,
            'bank_swift_bic'       => $this->bank_swift_bic,
            'variable_symbol_type' => $this->variable_symbol_type,
            'is_active'            => (bool)$this->is_active,
            'sort_order'           => (int)$this->sort_order,
            // The settings of the gateway hold secret keys: only whether they are filled in (shop audit S-02).
            'config_set'           => $this->hasGatewayKeys(),
            'gateway'              => $this->code === ShopPaymentMethod::STRIPE ? [
                'mode'               => $this->gatewayMode(),
                'secret_key_set'     => !empty($this->config['secret_key']),
                'webhook_secret_set' => !empty($this->config['webhook_secret']),
                'webhook_url'        => url('/api/shop/webhooks/stripe'),
                'webhook_ok_at'      => AppTime::api($this->webhook_ok_at),
                'webhook_failed_at'  => AppTime::api($this->webhook_failed_at),
            ] : null,
            'created_at'           => AppTime::api($this->created_at),
            'updated_at'           => AppTime::api($this->updated_at),
            'deleted_at'           => AppTime::api($this->deleted_at),
        ];

        return $data + $this->translationsFor($request) + $this->authorshipFields($request);
    }

    /**
     * @description What the storefront needs, nothing else: no internal ids, dates and settings.
     * @param Request $request Current request.
     * @return array<string, mixed>
     */
    private function publicFields(Request $request): array
    {
        return [
            'id'          => $this->id,
            'code'        => $this->code,
            'name'        => $this->textFor($request, 'name'),
            'description' => $this->textFor($request, 'description'),
            'image_url'   => $this->image_path ? asset('storage/' . $this->image_path) : null,
        ];
    }
}
