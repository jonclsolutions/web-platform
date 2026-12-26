<?php

/**
 * @file CountryVat.php
 * @path app/Apps/Shop/Support/CountryVat.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description VAT of the country the goods are delivered to (distance sales to consumers in the EU, scheme
 *   One Stop Shop): switched on in the sale settings, the rates by country and by the Czech rate of
 *   the goods. The price the customer pays stays the same, only the VAT inside it differs.
 * @note Off, a delivery in Czechia and a pickup in the own shop = the Czech rate of the goods. The standard
 *   rates are the ones valid in December 2026; the reduced ones differ by the kind of goods, so the
 *   administrator fills them in - an empty one means the standard rate (never too little VAT). Sales to
 *   companies with a VAT number of another country (reverse charge) are not handled.
 * @note A seller who is no VAT payer (`is_vat_payer`) charges none: every rate is 0 and the order remembers it (`without_vat`); the rates of the
 *   goods stay stored for the day of the registration.
 * @dependencies ShopSiteSetting (is_vat_payer, oss_enabled, vat_rates), DeliveryCountries
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use Illuminate\Http\Request;

/**
 * @description One instance = the VAT of one country, the settings are read once.
 */
final class CountryVat
{
    /** @description Country of the shop. */
    public const HOME = 'CZ';

    /** @description Standard rates of the other member states in %. */
    public const STANDARD = [
        'AT' => 20, 'BE' => 21, 'BG' => 20, 'CY' => 19, 'DE' => 19, 'DK' => 25, 'EE' => 24, 'ES' => 21, 'FI' => 25.5,
        'FR' => 20, 'GR' => 24, 'HR' => 25, 'HU' => 27, 'IE' => 23, 'IT' => 22, 'LT' => 21, 'LU' => 17, 'LV' => 21,
        'MT' => 18, 'NL' => 21, 'PL' => 23, 'PT' => 23, 'RO' => 21, 'SE' => 25, 'SI' => 22, 'SK' => 23,
    ];

    /** @description Czech rate of the goods => the column of the rates of a country. */
    private const COLUMNS = ['12' => 'reduced', '0' => 'zero'];

    /** @var array{standard: float, reduced: ?float, zero: ?float}|null Rates of the country, null = home. */
    private readonly ?array $rates;

    /**
     * @param string $country Country whose VAT applies.
     * @param bool $payer False = the seller is no VAT payer, nothing has any VAT.
     */
    private function __construct(public readonly string $country, public readonly bool $payer = true)
    {
        $this->rates = $country === self::HOME ? null : self::rates()[$country];
    }

    /**
     * @description Whether the seller is a VAT payer, resolved once per request (a page of the catalogue has many prices).
     * @param Request $request The request.
     * @return bool
     */
    public static function isPayer(Request $request): bool
    {
        if (!$request->attributes->has('shop_vat_payer')) {
            $request->attributes->set('shop_vat_payer', ShopSiteSetting::first()->is_vat_payer ?? true);
        }

        return $request->attributes->get('shop_vat_payer');
    }

    /**
     * @description VAT of a new sale.
     * @param string|null $country Country of the delivery (code or a legacy text).
     * @param ShopShippingMethod|null $shipping Chosen shipping method.
     * @param bool|null $payer Whether the sale is one of a VAT payer, null = by the setting (an existing order keeps its own).
     * @return self
     */
    public static function forDelivery(?string $country, ?ShopShippingMethod $shipping, ?bool $payer = null): self
    {
        $settings = ShopSiteSetting::first();
        $payer ??= $settings->is_vat_payer ?? true;
        $code = DeliveryCountries::code($country);
        $abroad = $payer && isset(self::STANDARD[$code ?? '']) && $shipping?->shipping_type !== 'store' && $settings?->oss_enabled;

        return new self($abroad ? $code : self::HOME, $payer);
    }

    /**
     * @description VAT an order was sold with - also when the settings changed since.
     * @param ShopOrder $order The order.
     * @return self
     */
    public static function ofOrder(ShopOrder $order): self
    {
        return new self(isset(self::STANDARD[$order->vat_country ?? '']) ? $order->vat_country : self::HOME, !$order->without_vat);
    }

    /**
     * @description Rate of goods in this country.
     * @param float $home Czech rate of the goods in %.
     * @return float
     */
    public function rate(float $home): float
    {
        if (!$this->payer) {
            return 0.0;
        }
        if ($this->rates === null) {
            return $home;
        }

        return (float) ($this->rates[self::COLUMNS[(string) $home] ?? 'standard'] ?? $this->rates['standard']);
    }

    /**
     * @description Rates of all other member states: the stored ones, else the standard rate.
     * @return array<string, array{standard: float, reduced: ?float, zero: ?float}>
     */
    public static function rates(): array
    {
        $stored = ShopSiteSetting::first()?->vat_rates ?? [];
        $rates = [];
        foreach (self::STANDARD as $country => $standard) {
            $own = $stored[$country] ?? [];
            $number = fn (string $column) => isset($own[$column]) && $own[$column] !== '' ? (float) $own[$column] : null;
            $rates[$country] = ['standard' => $number('standard') ?? (float) $standard, 'reduced' => $number('reduced'), 'zero' => $number('zero')];
        }

        return $rates;
    }

    /**
     * @description Validation rules of the rates in the settings.
     * @param string $field Name of the field.
     * @return array<string, mixed>
     */
    public static function rules(string $field): array
    {
        return [
            $field               => ['sometimes', 'array:' . implode(',', array_keys(self::STANDARD))],
            "{$field}.*"          => 'array:standard,reduced,zero',
            "{$field}.*.standard" => 'nullable|numeric|between:0,50',
            "{$field}.*.reduced"  => 'nullable|numeric|between:0,50',
            "{$field}.*.zero"     => 'nullable|numeric|between:0,50',
        ];
    }
}
