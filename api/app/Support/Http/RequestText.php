<?php
/**
 * @file RequestText.php
 * @path app/Support/Http/RequestText.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A text value of a request that never fails on a wrong type (audit of the public
 *   part 2026-11, VP-28). `(string) $request->input('x')` throws "Array to string conversion" (500)
 *   when a caller sends `x[]=...` - code that reads a value BEFORE the validation (rate limiters,
 *   middleware, public endpoints without a FormRequest) uses this instead.
 * @usage `RequestText::of($request, 'email')` → '' for an array / object, the text otherwise.
 * @dependencies Illuminate\Http\Request
 */

namespace App\Support\Http;

use Illuminate\Http\Request;

final class RequestText
{
    /**
     * @description Scalar value of an input as text; an array / object (or a missing value) gives
     *   the default.
     * @param Request $request Incoming request.
     * @param string $key Name of the input (query or body).
     * @param string $default Value when the input is missing or not a scalar.
     * @return string
     */
    public static function of(Request $request, string $key, string $default = ''): string
    {
        $value = $request->input($key);

        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * @description Whether an input carries anything - a non-empty text or a non-empty array (a
     *   honeypot filled by a bot in any shape).
     * @param Request $request Incoming request.
     * @param string $key Name of the input.
     * @return bool
     */
    public static function filled(Request $request, string $key): bool
    {
        $value = $request->input($key);

        return is_array($value) ? $value !== [] : trim(is_scalar($value) ? (string) $value : '') !== '';
    }
}
