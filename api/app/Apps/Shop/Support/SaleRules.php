<?php

/**
 * @file app/Apps/Shop/Support/SaleRules.php
 * @path Validation of the sale prices of a product or a variant: each is lower than the regular price in the same currency.
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Currencies
 */

namespace App\Apps\Shop\Support;

use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;

final class SaleRules
{
    /**
     * @description Rules of the sale fields next to the prices.
     * @param string $prices Field with the prices (`prices`, `variants.*.prices`).
     * @return array<string, mixed>
     */
    public static function of(string $prices): array
    {
        return [
            "{$prices}.sale_price_eur" => ['nullable', 'numeric', 'gt:0', self::below('price_eur_with_vat')],
            "{$prices}.sale_currency_prices" => ['nullable', Currencies::keysRule()],
            "{$prices}.sale_currency_prices.*" => ['nullable', 'numeric', 'gt:0', self::below('currency_prices')],
        ];
    }

    /**
     * @description Rule: lower than the regular price; a sale price needs one.
     * @param string $regular Name of the field with the regular price (or the prices by currency).
     * @return \Closure
     */
    private static function below(string $regular): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail, Validator $validator) use ($regular): void {
            $path = $regular === 'currency_prices' ? str_replace('sale_currency_prices', $regular, $attribute) : preg_replace('/sale_price_eur$/', $regular, $attribute);
            if (! is_numeric($value) || (float) $value >= (float) Arr::get($validator->getData(), $path)) {
                $fail('The sale price must be lower than the regular price.');
            }
        };
    }
}
