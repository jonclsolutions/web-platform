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
 * @dependencies ShopSiteSetting (oss_enabled, vat_rates), DeliveryCountries
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopSiteSetting;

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
     */
    private function __construct(public readonly string $country)
    {
        $this->rates = $country === self::HOME ? null : self::rates()[$country];
    }

    /**
     * @description VAT of a new sale.
     * @param string|null $country Country of the delivery (code or a legacy text).
     * @param ShopShippingMethod|null $shipping Chosen shipping method.
     * @return self
     */
    public static function forDelivery(?string $country, ?ShopShippingMethod $shipping): self
    {
        $code = DeliveryCountries::code($country);
        $abroad = isset(self::STANDARD[$code ?? '']) && $shipping?->shipping_type !== 'store' && ShopSiteSetting::first()?->oss_enabled;

        return new self($abroad ? $code : self::HOME);
    }

    /**
     * @description VAT of the country an order was sold with - also when the settings changed since.
     * @param string|null $country `vat_country` of the order.
     * @return self
     */
    public static function ofOrder(?string $country): self
    {
        return new self(isset(self::STANDARD[$country ?? '']) ? $country : self::HOME);
    }

    /**
     * @description Rate of goods in this country.
     * @param float $home Czech rate of the goods in %.
     * @return float
     */
    public function rate(float $home): float
    {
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
