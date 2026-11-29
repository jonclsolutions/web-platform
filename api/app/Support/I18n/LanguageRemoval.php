<?php

/**
 * @file LanguageRemoval.php
 * @path app/Support/I18n/LanguageRemoval.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Removes everything stored in a language that is no longer used, so nothing of a
 *   language that no longer exists stays behind:
 *   - fromModule(): an application stopped offering the language (its window "Jazyky") - its
 *     texts file, the content of the applications using that module (AppManifest::
 *     languageDeleted(), e.g. the FAQ of the web, the order e-mail of the e-shop) and the page
 *     titles of its area. The language stays in the central catalog.
 *   - everywhere(): the language was deleted from the central catalog (Core → Jazyky) - the above
 *     for every module that offered it, then the content of the core in it: the company profile
 *     texts, the page titles of every area, the drafts of the legal documents and the content of
 *     the applications following the central languages (AppManifest::CORE_LANGUAGES, e.g. the
 *     order e-mail of the project portal). The published versions of the legal documents stay -
 *     they are the record of what visitors accepted.
 * @note Called after the catalog was written (the language is already gone from the list).
 * @dependencies AppRegistry, AppManifest, I18nText, PageTitle, SiteSetting, DocumentSection.
 */

namespace App\Support\I18n;

use App\Models\Legal\DocumentSection;
use App\Models\Legal\PageTitle;
use App\Models\Legal\SiteSetting;
use App\Support\Apps\AppManifest;
use App\Support\Apps\AppRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

final class LanguageRemoval
{
    /** @var string Module id the texts folders are named after (no dots or slashes). */
    private const MODULE_PATTERN = '/^[a-z][a-z0-9_-]{0,31}$/';

    /** @var string Language code of a texts file. */
    private const CODE_PATTERN = '/^[a-z]{2}(?:[-_][a-z0-9]{2,3})?$/';

    /**
     * @description A module no longer offers a language: its texts and content in it are removed.
     * @param string $module Translation module (application id).
     * @param string $code Language code.
     * @return void
     */
    public static function fromModule(string $module, string $code): void
    {
        $code = strtolower($code);
        if (!preg_match(self::MODULE_PATTERN, $module) || !preg_match(self::CODE_PATTERN, $code)) {
            return;
        }
        $file = storage_path("app/public/translations/{$module}/{$code}.json");
        if (File::exists($file)) {
            File::delete($file);
        }

        DB::transaction(function () use ($module, $code) {
            foreach (AppRegistry::apps() as $app) {
                if ($app->languageModule() === $module) {
                    $app->languageDeleted($code);
                }
            }
            foreach (PageTitle::query()->where('area', $module)->get() as $row) {
                I18nText::forget($row, ['title_i18n'], $code);
            }
        });
    }

    /**
     * @description A language was deleted from the central catalog: removed from every module that
     *   offered it and from the content of the core.
     * @param string $code Language code.
     * @param array<int, string> $modules Modules that offered it.
     * @return void
     */
    public static function everywhere(string $code, array $modules): void
    {
        $code = strtolower($code);
        foreach ($modules as $module) {
            self::fromModule($module, $code);
        }

        DB::transaction(function () use ($code) {
            foreach (AppRegistry::apps() as $app) {
                if ($app->languageModule() === AppManifest::CORE_LANGUAGES) {
                    $app->languageDeleted($code);
                }
            }
            foreach (PageTitle::query()->get() as $row) {
                I18nText::forget($row, ['title_i18n'], $code);
            }
            if ($settings = SiteSetting::query()->first()) {
                I18nText::forget($settings, array_values(SiteSetting::I18N_FIELDS), $code);
            }
            DocumentSection::query()->where('lang', $code)->delete();
        });
    }
}
