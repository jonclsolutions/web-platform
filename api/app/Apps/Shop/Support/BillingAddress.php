<?php

/**
 * @file app/Apps/Shop/Support/BillingAddress.php
 * @path The address of the buyer on the document when it is not the delivery address: its fields and their rules for the checkout and the administration.
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description DeliveryCountries
 */

namespace App\Apps\Shop\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class BillingAddress
{
    /** @description Columns of shop_orders and fields of the requests. All empty = the same as the delivery address. */
    public const FIELDS = ['billing_address', 'billing_city', 'billing_postal_code', 'billing_country'];

    /**
     * @description Rules of the fields: the whole address, or nothing.
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        $limits = ['billing_address' => ['max:255'], 'billing_city' => ['max:100'], 'billing_postal_code' => ['max:10'], 'billing_country' => [Rule::in(DeliveryCountries::CODES)]];
        $rules = [];
        foreach ($limits as $field => $limit) {
            $rules[$field] = ['nullable', 'required_with:' . implode(',', array_diff(self::FIELDS, [$field])), 'string', ...$limit];
        }

        return $rules;
    }

    /**
     * @description Country of the company that buys: the one of its document. The shape of its IČO depends on it.
     * @param Request $request Request.
     * @param string $delivery Field with the delivery country.
     * @return string|null
     */
    public static function companyCountry(Request $request, string $delivery): ?string
    {
        $country = $request->input('billing_country') ?: $request->input($delivery);

        return is_string($country) ? $country : null;
    }
}
