<?php
/**
 * @file Phone.php
 * @path app/Apps/Shop/Support/Phone.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Phone numbers of the e-shop in one shape (+420777111222): the checkout, orders and customers take the same ones, so a carrier
 *   can send a message to them.
 */

namespace App\Apps\Shop\Support;

use Illuminate\Http\Request;

final class Phone
{
    /** @description Dialling codes of the delivery countries. */
    private const CODES = [
        'AT' => 43, 'BE' => 32, 'BG' => 359, 'CY' => 357, 'CZ' => 420, 'DE' => 49, 'DK' => 45, 'EE' => 372, 'ES' => 34, 'FI' => 358,
        'FR' => 33, 'GR' => 30, 'HR' => 385, 'HU' => 36, 'IE' => 353, 'IT' => 39, 'LT' => 370, 'LU' => 352, 'LV' => 371, 'MT' => 356,
        'NL' => 31, 'PL' => 48, 'PT' => 351, 'RO' => 40, 'SE' => 46, 'SI' => 386, 'SK' => 421,
    ];

    /** @description Shape after normalize(); Czech and Slovak numbers have exactly nine digits. */
    private const SHAPE = '/^\+(42[01][0-9]{9}|(?!42[01])[1-9][0-9]{7,14})$/';

    /** @description English messages of the rule (translated in the frontend). */
    public const MESSAGES = ['phone.regex' => 'Enter a valid phone number, abroad with the country code (e.g. +421 901 234 567).'];

    /**
     * @description The number with the country code and without separators.
     * @param string $phone Typed number ("777 111 222", "00420 777111222", "0901/234 567").
     * @param string|null $country Country the number is from when it has no code (code or a legacy text), null = Czechia.
     * @return string|null Null = not a phone number.
     */
    public static function format(string $phone, ?string $country = null): ?string
    {
        $number = preg_replace('/^00/', '+', (string) preg_replace('/[\s().\/-]+/u', '', $phone));
        if (! str_starts_with((string) $number, '+')) {
            $country = DeliveryCountries::code($country) ?? CountryVat::HOME;
            $code = (string) (self::CODES[$country] ?? self::CODES[CountryVat::HOME]);
            // The leading zero is dialled only inside the country (not in Italy); "420777111222" already has the code.
            $national = $country === 'IT' ? $number : preg_replace('/^0/', '', (string) $number);
            $number = str_starts_with($code, '42') && strlen((string) $national) === 12 && str_starts_with((string) $national, $code) ? "+{$national}" : "+{$code}{$national}";
        }

        return preg_match(self::SHAPE, $number) ? $number : null;
    }

    /**
     * @description Writes the number of the request in one shape; what is not a number stays for the rule.
     * @param Request $request Request with `phone`.
     * @param string|null $country Country the number is from.
     * @return void
     */
    public static function normalize(Request $request, ?string $country = null): void
    {
        if (is_scalar($request->input('phone')) && ($phone = self::format((string) $request->input('phone'), $country)) !== null) {
            $request->merge(['phone' => $phone]);
        }
    }

    /**
     * @description Rules of the field.
     * @param string|null $stored Stored number of the edited record - an older one of another shape may stay.
     * @param Request|null $request The request (with $stored).
     * @return array<int, string>
     */
    public static function rules(?string $stored = null, ?Request $request = null): array
    {
        return $stored !== null && $request?->input('phone') === $stored ? ['string', 'max:20'] : ['string', 'max:20', 'regex:' . self::SHAPE];
    }
}
