<?php

/**
 * @file UnitPrice.php
 * @path app/Apps/Shop/Support/UnitPrice.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Units the price of packed goods is told for (Section 13 of the Czech Act No. 526/1990 Coll. on prices; the packed non-food goods it applies
 *   to are listed in Decree No. 291/2024 Coll.). The storefront counts the price itself (public/components/unit-price.ts).
 */

namespace App\Apps\Shop\Support;

final class UnitPrice
{
    /** @description Unit => how much of the entered contents it is: grams of a kilogram, millilitres of a litre, otherwise the unit itself. */
    public const UNITS = ['kg' => 1000, '100g' => 100, 'l' => 1000, '100ml' => 100, 'm' => 1, 'm2' => 1, 'm3' => 1, 'pc' => 1, 'dose' => 1];

    /**
     * @description Rules of the form of a product: the unit and the contents belong together.
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        $contents = ['nullable', 'numeric', 'gt:0', 'max:99999999'];

        return [
            'unit_code'                => ['nullable', 'string', 'in:' . implode(',', array_keys(self::UNITS))],
            'unit_quantity'            => $contents,
            'variants.*.unit_quantity' => $contents,
        ];
    }
}
