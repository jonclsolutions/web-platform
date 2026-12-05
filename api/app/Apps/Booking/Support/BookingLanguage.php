<?php
/**
 * @file BookingLanguage.php
 * @path app/Apps/Booking/Support/BookingLanguage.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Languages of JS Rezervace - its own translation module `booking` (the languages it
 *   offers from the central catalog, window "Jazyky" of Texty rezervací): the language of a public
 *   request (only an active one, otherwise Czech), the codes for cleaning the texts stored per
 *   language and the locale of the dates of the e-mails.
 * @note Czech (`cz`) is the primary language: every text is required in it and every missing text
 *   of another language falls back to it (I18nEmailTemplate, BookingEvent::text()).
 * @dependencies TranslationController (languages of a module), MissingTranslations::PRIMARY.
 */

namespace App\Apps\Booking\Support;

use App\Http\Controllers\Api\TranslationController;
use App\Support\I18n\MissingTranslations;

final class BookingLanguage
{
    /** @description Translation module of the reservations (= the id of the application). */
    public const MODULE = 'booking';

    /** @description The primary language (required texts, fallback of every other). */
    public const PRIMARY = MissingTranslations::PRIMARY;

    /**
     * @description Every language the reservations offer (switched on or being prepared) - the
     *   texts of these are kept when saved.
     * @return array<int, string> Lower-case codes, Czech always first.
     */
    public static function codes(): array
    {
        return self::withPrimary(TranslationController::languageCodes(self::MODULE));
    }

    /**
     * @description The languages the visitors see (switched on), Czech always.
     * @return array<int, string>
     */
    public static function active(): array
    {
        return self::withPrimary(TranslationController::activeLanguageCodes(self::MODULE));
    }

    /**
     * @description The language of a public request: the asked one when the visitors may see it,
     *   otherwise Czech.
     * @param mixed $requested Code of the request (`lang`).
     * @return string
     */
    public static function of(mixed $requested): string
    {
        $code = is_string($requested) ? strtolower(trim($requested)) : '';

        return in_array($code, self::active(), true) ? $code : self::PRIMARY;
    }

    /**
     * @description The language of a reservation created by the administration: any language of
     *   the reservations (also one being prepared), otherwise Czech.
     * @param mixed $requested Code of the request.
     * @return string
     */
    public static function forAdmin(mixed $requested): string
    {
        $code = is_string($requested) ? strtolower(trim($requested)) : '';

        return in_array($code, self::codes(), true) ? $code : self::PRIMARY;
    }

    /**
     * @description Locale of the dates (Carbon) of a language: `cz` → `cs`, the others as they are.
     * @param string $lang Language code.
     * @return string
     */
    public static function locale(string $lang): string
    {
        return $lang === 'cz' ? 'cs' : $lang;
    }

    /**
     * @description The codes in lower case, without repetition, Czech first.
     * @param array<int, string> $codes
     * @return array<int, string>
     */
    private static function withPrimary(array $codes): array
    {
        return array_values(array_unique(array_merge([self::PRIMARY], array_map('strtolower', $codes))));
    }
}
