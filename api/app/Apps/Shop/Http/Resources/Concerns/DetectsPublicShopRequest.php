<?php
/**
 * @file DetectsPublicShopRequest.php
 * @path app/Apps/Shop/Http/Resources/Concerns/DetectsPublicShopRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Lets shop resources tell the public storefront / checkout responses apart
 *   from the authenticated admin responses, so internal fields are only sent to the admin.
 */

namespace App\Apps\Shop\Http\Resources\Concerns;

use App\Apps\Shop\Models\ShopProductPrice;
use App\Apps\Shop\Support\Currencies;
use Illuminate\Http\Request;

/**
 * @description Public = unauthenticated storefront (`api/shop/public/*`) and checkout
 *   (`api/shop/checkout/*`) routes.
 */
trait DetectsPublicShopRequest
{
    /** @var int Highest stock value shown publicly (quantity limit of the cart). */
    public const PUBLIC_STOCK_CAP = 99;

    /**
     * @description Stock as shown in the given response: exact for the admin, capped publicly.
     * @param Request $request Current request.
     * @param int|null $stock Real stock.
     * @return int|null
     */
    protected function stockFor(Request $request, ?int $stock): ?int
    {
        if ($stock === null || !$this->isPublicShopRequest($request)) {
            return $stock;
        }
        return min($stock, self::PUBLIC_STOCK_CAP);
    }

    /**
     * @description Prices of a product or a variant: publicly only in the currency of the visitor (null = not
     *   sold in it), for the administration all of them.
     * @param Request $request Current request.
     * @param ShopProductPrice|null $prices Price row.
     * @return array<string, mixed>|null
     */
    protected function pricesFor(Request $request, ?ShopProductPrice $prices): ?array
    {
        if (!$prices) {
            return null;
        }
        if (!$this->isPublicShopRequest($request)) {
            return [
                'vat_rate'              => $prices->vat_rate,
                'price_eur_with_vat'    => $prices->price_eur_with_vat,
                'price_eur_without_vat' => $prices->price_eur_without_vat,
                'cost_price_eur'        => $prices->cost_price_eur,
                'currency_prices'       => (object) ($prices->currency_prices ?? []),
            ];
        }
        $currency = Currencies::of($request);

        return $prices->withVatIn($currency) === null ? null : [
            'currency'          => $currency,
            'vat_rate'          => $prices->vat_rate,
            'price_with_vat'    => $prices->withVatIn($currency),
            'price_without_vat' => $prices->withoutVatIn($currency),
        ];
    }

    /**
     * @description Whether the response goes to the public storefront / checkout.
     * @param Request $request Current request.
     * @return bool
     */
    protected function isPublicShopRequest(Request $request): bool
    {
        return $request->is('api/shop/public/*', 'api/shop/checkout/*');
    }
}
