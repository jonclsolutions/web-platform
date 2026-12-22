<?php
/**
 * @file SurveysLanguage.php
 * @path app/Apps/Surveys/Support/SurveysLanguage.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Languages of JS Dotazníky - its own translation module `surveys` (the languages it
 *   offers from the central catalog): the language of a public request (an active one, otherwise
 *   Czech), the codes for cleaning the texts stored per language and the text of a language with
 *   the Czech fallback.
 * @note Czech (`cz`) is the primary language: a survey is written in it and a text missing in
 *   another language shows the Czech one.
 * @dependencies TranslationController (languages of a module), MissingTranslations::PRIMARY.
 */

namespace App\Apps\Surveys\Support;

use App\Http\Controllers\Api\TranslationController;
use App\Support\I18n\MissingTranslations;

final class SurveysLanguage
{
    /** @description Translation module of the surveys (= the id of the application). */
    public const MODULE = 'surveys';

    /** @description The primary language (required texts, fallback of every other). */
    public const PRIMARY = MissingTranslations::PRIMARY;

    /**
     * @description Every language of the surveys (switched on or being prepared), Czech first.
     * @return array<int, string>
     */
    public static function codes(): array
    {
        return self::withPrimary(TranslationController::languageCodes(self::MODULE));
    }

    /**
     * @description The languages the respondents see (switched on), Czech always.
     * @return array<int, string>
     */
    public static function active(): array
    {
        return self::withPrimary(TranslationController::activeLanguageCodes(self::MODULE));
    }

    /**
     * @description The language of a public request: the asked one when switched on, else Czech.
     * @param mixed $requested Code of the request (`lang`).
     * @return string
     */
    public static function of(mixed $requested): string
    {
        $code = is_string($requested) ? strtolower(trim($requested)) : '';

        return in_array($code, self::active(), true) ? $code : self::PRIMARY;
    }

    /**
     * @description A language of the surveys asked by the administration (also one being prepared).
     * @param mixed $requested Code.
     * @return string|null Null for a language the surveys do not have.
     */
    public static function known(mixed $requested): ?string
    {
        $code = is_string($requested) ? strtolower(trim($requested)) : '';

        return in_array($code, self::codes(), true) ? $code : null;
    }

    /**
     * @description The text of a language, Czech when it is empty there.
     * @param array<string, mixed> $texts Language code => text.
     * @param string $lang Language code.
     * @return string '' when neither has a text.
     */
    public static function pick(array $texts, string $lang): string
    {
        foreach ([$lang, self::PRIMARY] as $code) {
            $value = $texts[$code] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return '';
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
