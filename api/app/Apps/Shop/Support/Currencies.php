<?php

/**
 * @file Currencies.php
 * @path app/Apps/Shop/Support/Currencies.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Currencies of the e-shop. EUR is the base one (its prices are always filled in); the
 *   administrator ticks which ones the customers may choose and which one they see first, and
 *   enters every price by hand - nothing is converted by an exchange rate. Goods, shipping or a
 *   payment without a price in a currency are not offered in it.
 * @note The prices in the other currencies are in the JSON columns `currency_prices`.
 * @dependencies ShopSiteSetting (currencies, default_currency)
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopSiteSetting;
use Illuminate\Http\Request;

final class Currencies
{
    /** @description Base currency - the columns `*_eur_*`, `base_price`, `price`, `discount_value`. */
    public const BASE = 'EUR';

    /** @description Currencies of the EU member states that can be switched on. */
    public const SUPPORTED = ['EUR', 'CZK', 'PLN', 'HUF', 'RON', 'SEK', 'DKK'];

    /**
     * @description Currencies the customers may choose, the default one first.
     * @return array<int, string>
     */
    public static function shown(): array
    {
        $settings = ShopSiteSetting::first();
        $shown = array_values(array_intersect(self::SUPPORTED, $settings?->currencies ?? [])) ?: [self::BASE];
        $default = in_array($settings?->default_currency, $shown, true) ? $settings->default_currency : $shown[0];

        return array_values(array_unique([$default, ...$shown]));
    }

    /**
     * @description Currency of a public request: the chosen one while it is shown, else the default.
     * @param mixed $requested Code sent by the storefront.
     * @return string
     */
    public static function resolve(mixed $requested): string
    {
        $shown = self::shown();
        $code = is_string($requested) ? strtoupper(trim($requested)) : '';

        return in_array($code, $shown, true) ? $code : $shown[0];
    }

    /**
     * @description Currency of a public request (`currency`), resolved once per request.
     * @param Request $request The request.
     * @return string
     */
    public static function of(Request $request): string
    {
        if (!$request->attributes->has('shop_currency')) {
            $request->attributes->set('shop_currency', self::resolve($request->input('currency')));
        }

        return $request->attributes->get('shop_currency');
    }

    /**
     * @description Validation rules of a `currency_prices` field: one amount per currency.
     * @param string $field Name of the field.
     * @return array<string, mixed>
     */
    public static function amountRules(string $field): array
    {
        return [$field => ['nullable', self::keysRule()], "{$field}.*" => 'nullable|numeric|gt:0|max:99999999'];
    }

    /**
     * @description Rule: an array whose keys are supported currencies other than the base one.
     * @return string
     */
    public static function keysRule(): string
    {
        return 'array:' . implode(',', array_diff(self::SUPPORTED, [self::BASE]));
    }

    /**
     * @description Prices to store: only the filled in ones, null when there is none.
     * @param array<string, mixed>|null $prices Amounts, or groups of amounts, by currency.
     * @return array<string, mixed>|null
     */
    public static function clean(?array $prices): ?array
    {
        $kept = [];
        foreach ($prices ?? [] as $currency => $value) {
            $value = is_array($value) ? array_filter($value, fn ($amount) => $amount !== null && $amount !== '') : $value;
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $kept[$currency] = is_array($value) ? array_map('floatval', $value) : (float) $value;
        }

        return $kept ?: null;
    }
}
