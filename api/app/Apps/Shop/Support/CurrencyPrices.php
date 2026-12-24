<?php

/**
 * @file CurrencyPrices.php
 * @path app/Apps/Shop/Support/CurrencyPrices.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Cast of the columns `currency_prices`: prices in the other currencies by their code. Only
 *   the filled in ones are stored (null when there is none), so "not filled in" has one form.
 * @dependencies Currencies::clean()
 */

namespace App\Apps\Shop\Support;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * @implements CastsAttributes<array<string, mixed>|null, array<string, mixed>|null>
 */
final class CurrencyPrices implements CastsAttributes
{
    /**
     * @description Stored prices as an array.
     * @param Model $model The record.
     * @param string $key Column.
     * @param mixed $value Stored JSON.
     * @param array<string, mixed> $attributes Raw attributes.
     * @return array<string, mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        $prices = is_string($value) ? json_decode($value, true) : $value;

        return is_array($prices) && $prices ? $prices : null;
    }

    /**
     * @description Prices to store, cleaned.
     * @param Model $model The record.
     * @param string $key Column.
     * @param mixed $value Prices by currency.
     * @param array<string, mixed> $attributes Raw attributes.
     * @return string|null
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        $prices = Currencies::clean(is_array($value) ? $value : null);

        return $prices === null ? null : json_encode($prices);
    }
}
