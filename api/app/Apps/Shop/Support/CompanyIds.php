<?php

/**
 * @file CompanyIds.php
 * @path app/Apps/Shop/Support/CompanyIds.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Company identification number (IČO) and VAT ID (DIČ) of a buyer who orders on a
 * company (audit U-03): the shared validation rules of the checkout and of the admin forms of
 * orders and customers, and their normalisation (spaces removed, upper case) before validation.
 * @note The rules are general (EU): IČO 2-20 letters / digits (a Czech / Slovak IČO has 8
 * digits), DIČ = 2-letter country prefix + 2-12 letters / digits (CZ12345678, SK1234567890,
 * DE123456789). Both are personal data of a sole trader - masked in the audit log (AUDIT_MASKED).
 * @dependencies none
 */

namespace App\Apps\Shop\Support;

use Illuminate\Http\Request;

final class CompanyIds
{
    /** @description Validation of the IČO (after normalize()). */
    public const ICO_RULE = ['nullable', 'string', 'max:20', 'regex:/^[A-Z0-9]{2,20}$/'];

    /** @description Validation of the DIČ (after normalize()). */
    public const DIC_RULE = ['nullable', 'string', 'max:20', 'regex:/^[A-Z]{2}[A-Z0-9]{2,12}$/'];

    /** @description English messages of the rules (translated in the frontend). */
    public const MESSAGES = [
        'ico.regex' => 'Enter a valid company ID (a Czech or Slovak one has 8 digits).',
        'dic.regex' => 'Enter a valid VAT ID with the country prefix (e.g. CZ12345678).',
    ];

    /**
     * @description Rules of the IČO: a Czech and a Slovak one has eight digits, the last one checks the others, so a typo is found.
     * @param string|null $country Country of the company (code or a legacy text); another one = only the shape is checked.
     * @param string|null $stored Stored value of the edited record - it may stay as it is.
     * @return array<int, mixed>
     */
    public static function icoRules(?string $country, ?string $stored = null): array
    {
        return [...self::ICO_RULE, function (string $attribute, mixed $value, \Closure $fail) use ($country, $stored): void {
            if (in_array(DeliveryCountries::code($country), ['CZ', 'SK'], true) && $value !== $stored && ! self::isIco((string) $value)) {
                $fail(self::MESSAGES['ico.regex']);
            }
        }];
    }

    /**
     * @description Whether the text is a Czech or a Slovak IČO (eight digits, weights 8-2, the check digit from the remainder by 11).
     * @param string $ico Digits without spaces.
     * @return bool
     */
    public static function isIco(string $ico): bool
    {
        if (! preg_match('/^[0-9]{8}$/', $ico)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 7; $i++) {
            $sum += (int) $ico[$i] * (8 - $i);
        }

        return (11 - $sum % 11) % 10 === (int) $ico[7];
    }

    /**
     * @description Normalises `ico` and `dic` of the request in place: spaces removed, upper case;
     *   an empty value becomes null.
     * @param Request $request Request with the optional fields `ico` / `dic`.
     * @return void
     */
    public static function normalize(Request $request): void
    {
        $values = [];
        foreach (['ico', 'dic'] as $field) {
            // Only text is normalised - anything else is left to the rules ('string' → 422, audit
            // 2026-11-30 R-01: an array ended in a 500 here, also in the public checkout).
            if ($request->has($field) && is_scalar($request->input($field))) {
                $value = strtoupper((string) preg_replace('/\s+/', '', (string) $request->input($field)));
                $values[$field] = $value === '' ? null : $value;
            }
        }
        if ($values !== []) {
            $request->merge($values);
        }
    }
}
