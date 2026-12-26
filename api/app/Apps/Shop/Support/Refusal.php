<?php

/**
 * @file Refusal.php
 * @path app/Apps/Shop/Support/Refusal.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A rule of the e-shop that a request broke: the usual validation answer (422, field, English message) with a code of its own, so
 *   the administration tells the reason in its language (`data-handler.codes`).
 * @dependencies none
 */

namespace App\Apps\Shop\Support;

use Illuminate\Validation\ValidationException;

final class Refusal
{
    /**
     * @description The exception to throw.
     * @param string $code Code of the reason, e.g. SHOP_LINE_SENT - its text belongs to the translations of the administration.
     * @param string $field Field the reason belongs to.
     * @param string $message Reason in English, for the log and other clients.
     * @param array<string, mixed> $details More of the answer, e.g. the goods the reason is about.
     * @return ValidationException
     */
    public static function because(string $code, string $field, string $message, array $details = []): ValidationException
    {
        $refusal = ValidationException::withMessages([$field => [$message]]);
        $refusal->response = response()->json(['message' => $message, 'error_code' => $code, 'errors' => $refusal->errors()] + $details, $refusal->status);

        return $refusal;
    }
}
