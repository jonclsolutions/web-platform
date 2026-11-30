<?php
/**
 * @file PhoneNumber.php
 * @path app/Rules/PhoneNumber.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One phone number rule for the public forms and the records they create (audit of
 * the public part 2026-11, VP-07). The forms of the website check the same with
 * `phoneNumberValidator` (erp: shared/utils/phone-number.ts), so a number the form accepts is never
 * refused by the server:
 * - only digits, spaces, a leading `+` and the separators `( ) - .`;
 * - 6 to 17 digits (15 of the E.164 standard + the `00` prefix of a country code);
 * - at most MAX_LENGTH characters.
 * Examples: `+420 777 123 456`, `00420 777 123 456`, `777123456`, `(02) 1234-5678`.
 * @usage `'contact_phone' => ['nullable', 'string', new PhoneNumber()]`
 * @dependencies Illuminate\Contracts\Validation\ValidationRule
 */

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class PhoneNumber implements ValidationRule
{
    /** @description Longest accepted value (characters). */
    public const MAX_LENGTH = 25;

    /** @description Allowed characters - digits, spaces, separators, a leading `+`. */
    public const PATTERN = '/^\+?[0-9 ().\-]+$/';

    /** @description Fewest digits of a number. */
    public const MIN_DIGITS = 6;

    /** @description Most digits of a number. */
    public const MAX_DIGITS = 17;

    /**
     * @description Fails for a value that is not a phone number.
     * @param string $attribute Name of the field.
     * @param mixed $value Value of the field (null / '' are left to `nullable` / `required`).
     * @param Closure $fail Failure callback.
     * @return void
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }
        if (!is_scalar($value)) {
            // An array / object (a script) - refused, never a "string conversion" error (VP-28).
            $fail('Please provide a valid phone number.');
            return;
        }
        $text = trim((string) $value);
        $digits = strlen((string) preg_replace('/\D/', '', $text));

        if (mb_strlen($text) > self::MAX_LENGTH || !preg_match(self::PATTERN, $text)
            || $digits < self::MIN_DIGITS || $digits > self::MAX_DIGITS) {
            $fail('Please provide a valid phone number.');
        }
    }
}
