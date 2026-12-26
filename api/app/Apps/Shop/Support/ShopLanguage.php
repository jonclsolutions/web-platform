<?php

/**
 * @file ShopLanguage.php
 * @path app/Apps/Shop/Support/ShopLanguage.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Languages of the content of the e-shop. Czech is the primary one: its texts are in the columns of the records, the others in
 *   `translations` (HasTranslations).
 * @dependencies TranslationController (languages of the module), MissingTranslations::PRIMARY
 */

namespace App\Apps\Shop\Support;

use App\Http\Controllers\Api\TranslationController;
use App\Support\I18n\MissingTranslations;
use Illuminate\Http\Request;

final class ShopLanguage
{
    /** @description Translation module of the e-shop. */
    public const MODULE = 'shop';

    /** @description Language of the columns of the records. */
    public const PRIMARY = MissingTranslations::PRIMARY;

    /**
     * @description Languages the texts may be stored in besides Czech - switched on or being prepared.
     * @return array<int, string>
     */
    public static function others(): array
    {
        return array_values(array_diff(TranslationController::languageCodes(self::MODULE), [self::PRIMARY]));
    }

    /**
     * @description Languages the customers see besides Czech.
     * @return array<int, string>
     */
    public static function shownOthers(): array
    {
        return array_values(array_diff(TranslationController::activeLanguageCodes(self::MODULE), [self::PRIMARY]));
    }

    /**
     * @description Language of a public request (`lang`): the asked one when the customers may see it, else Czech. Resolved once per
     *   request.
     * @param Request $request The request.
     * @return string
     */
    public static function of(Request $request): string
    {
        if (!$request->attributes->has('shop_language')) {
            $code = $request->input('lang');
            $code = is_string($code) ? strtolower(trim($code)) : '';
            $request->attributes->set('shop_language', in_array($code, self::shownOthers(), true) ? $code : self::PRIMARY);
        }

        return $request->attributes->get('shop_language');
    }
}
