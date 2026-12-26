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
use App\Apps\Shop\Support\CountryVat;
use App\Apps\Shop\Support\PurchasePrices;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Support\ShopLanguage;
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
     *   sold in it), for the administration all of them (the purchase price with its permission).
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
                ...(PurchasePrices::visibleTo($request) ? ['cost_price_eur' => $prices->cost_price_eur] : []),
                'currency_prices'       => (object) ($prices->currency_prices ?? []),
                'sale_price_eur'        => $prices->sale_price_eur,
                'sale_currency_prices'  => (object) ($prices->sale_currency_prices ?? []),
                'sale_from'             => $prices->saleDays()[0],
                'sale_to'               => $prices->saleDays()[1],
                // Lowest price of the 30 days before the discount by currency, and what the customer sees now.
                'sale_reference'        => (object) ($prices->sale_reference ?? []),
                'sale'                  => $prices->discountIn(Currencies::BASE),
                'on_sale'               => $prices->saleIn(Currencies::BASE) !== null,
            ];
        }
        $currency = Currencies::of($request);
        $payer = CountryVat::isPayer($request);

        return $prices->withVatIn($currency) === null ? null : [
            'currency'          => $currency,
            // A seller who is no VAT payer shows no VAT.
            'vat_rate'          => $payer ? $prices->vat_rate : 0,
            'price_with_vat'    => $prices->withVatIn($currency),
            'price_without_vat' => $payer ? $prices->withoutVatIn($currency) : null,
            // Discount: {reference = lowest price of the 30 days before it, percent, until}, null = none.
            'sale'              => $prices->discountIn($currency),
        ];
    }

    /**
     * @description A text of the record: publicly in the language of the customer, for the administration the Czech one.
     * @param Request $request Current request.
     * @param string $field One of the TRANSLATED fields of the model.
     * @return string|null
     */
    protected function textFor(Request $request, string $field): ?string
    {
        return $this->isPublicShopRequest($request) ? $this->resource->textIn($field, ShopLanguage::of($request)) : $this->resource->{$field};
    }

    /**
     * @description Texts in the other languages - only for the administration.
     * @param Request $request Current request.
     * @return array<string, mixed>
     */
    protected function translationsFor(Request $request): array
    {
        return $this->isPublicShopRequest($request) ? [] : ['translations' => (object) ($this->resource->translations ?? [])];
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
