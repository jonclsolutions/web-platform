<?php

/**
 * @file LanguageCatalog.php
 * @path app/Support/I18n/LanguageCatalog.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The central list of the languages of the installation (Core → Jazyky) and the
 *   languages each public application offers from it:
 *   - the catalog: code, name, icon, built-in (Czech) - managed only in the core
 *     (CoreLanguageController); the content of the core (legal documents, company profile texts,
 *     the order e-mail of the project portal) exists in these languages;
 *   - per translation module (an application with its own public texts, AppManifest::
 *     choosesLanguages()): the languages it offers (always from the catalog) and whether visitors
 *     see them (`active`) - managed in the window "Jazyky" of the application's texts.
 *   A removed application takes nothing with it: the catalog stays, and a module that is no longer
 *   registered is not counted anywhere (its entries stay in the file for a reinstall).
 * @note Stored in storage/app/public/translations/languages.json (runtime data, next to the texts):
 *   `{ "languages": [{code, name, isBuiltIn, icon_path}], "modules": { "web": [{code, active}] } }`.
 *   The former flat list (one entry per module and language, until 2026-11) is read too - converted
 *   in memory: the first entry of a code gives its name, the first icon its icon (migration
 *   2026_11_30_000005 rewrites the file).
 * @note Every change runs under one lock and replaces the file at once (temporary file + rename),
 *   so two admins never lose each other's change and a reader never gets half a file.
 * @note The core page Jazyky switched off (config/core_pages.php `languages`): only the built-in
 *   Czech exists for everybody who reads the catalog; the stored file keeps its other languages.
 * @dependencies AppRegistry (registered translation modules), MissingTranslations::PRIMARY, CorePages.
 */

namespace App\Support\I18n;

use App\Support\Apps\AppManifest;
use App\Support\Apps\AppRegistry;
use App\Support\CorePages;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

final class LanguageCatalog
{
    /** @var string Pattern of a language code of the catalog: two lowercase letters (also the URL prefix /en/…). */
    public const CODE_PATTERN = '/^[a-z]{2}$/';

    /** @var string Lock of a change of the file. */
    private const LOCK = 'language-catalog-write';

    /** @var int How long the lock is held at most / waited for (seconds). */
    private const LOCK_SECONDS = 10;

    /** @var array<int, array<string, mixed>> Catalog of an installation that has no file yet. */
    private const DEFAULT_CATALOG = [
        ['code' => 'cz', 'name' => 'Čeština', 'isBuiltIn' => true, 'icon_path' => null],
        ['code' => 'en', 'name' => 'English', 'isBuiltIn' => false, 'icon_path' => null],
    ];

    /** @var array<int, string> Languages a module offers while it has none stored (both switched on). */
    private const DEFAULT_MODULE_CODES = ['cz', 'en'];

    /**
     * @description Path of the file.
     * @return string
     */
    public static function path(): string
    {
        return storage_path('app/public/translations/languages.json');
    }

    /**
     * @description The languages the installation has: the stored state, or only Czech when the core
     *   page Jazyky is switched off (see the class note).
     * @return array{languages: array<int, array<string, mixed>>, modules: array<string, array<int, array{code: string, active: bool}>>}
     */
    public static function state(): array
    {
        $state = self::stored();
        if (CorePages::enabled(CorePages::LANGUAGES)) {
            return $state;
        }
        $onlyPrimary = fn (array $entries) => array_values(array_filter($entries, fn (array $entry) => $entry['code'] === MissingTranslations::PRIMARY));

        return ['languages' => $onlyPrimary($state['languages']), 'modules' => array_map($onlyPrimary, $state['modules'])];
    }

    /**
     * @description The stored state (the former flat list converted), or the default one.
     * @return array{languages: array<int, array<string, mixed>>, modules: array<string, array<int, array{code: string, active: bool}>>}
     */
    private static function stored(): array
    {
        $path = self::path();
        $raw = File::exists($path) ? json_decode((string) File::get($path), true) : null;

        return self::normalize(is_array($raw) ? $raw : null);
    }

    /**
     * @description A stored value in the current shape: the flat list of before 2026-11 converted,
     *   codes lower case, Czech always in the catalog (built in), module entries only of catalog
     *   codes (Czech always offered and switched on).
     * @param array<mixed>|null $raw Decoded file (null = none).
     * @return array{languages: array<int, array<string, mixed>>, modules: array<string, array<int, array{code: string, active: bool}>>}
     */
    public static function normalize(?array $raw): array
    {
        if ($raw === null || $raw === []) {
            return ['languages' => self::DEFAULT_CATALOG, 'modules' => []];
        }
        if (array_is_list($raw)) {
            $raw = self::fromFlatList($raw);
        }

        $catalog = [];
        foreach (is_array($raw['languages'] ?? null) ? $raw['languages'] : [] as $lang) {
            $code = is_array($lang) ? strtolower((string) ($lang['code'] ?? '')) : '';
            if ($code === '' || isset($catalog[$code])) {
                continue;
            }
            $catalog[$code] = [
                'code'      => $code,
                'name'      => (string) ($lang['name'] ?? strtoupper($code)),
                'isBuiltIn' => $code === MissingTranslations::PRIMARY,
                'icon_path' => is_string($lang['icon_path'] ?? null) && $lang['icon_path'] !== '' ? $lang['icon_path'] : null,
            ];
        }
        if (!isset($catalog[MissingTranslations::PRIMARY])) {
            $catalog = [MissingTranslations::PRIMARY => self::DEFAULT_CATALOG[0]] + $catalog;
        }

        $modules = [];
        foreach (is_array($raw['modules'] ?? null) ? $raw['modules'] : [] as $module => $entries) {
            if (!is_string($module) || !is_array($entries)) {
                continue;
            }
            $modules[$module] = self::cleanModule($entries, $catalog);
        }

        return ['languages' => array_values($catalog), 'modules' => $modules];
    }

    /**
     * @description The flat list of before 2026-11 (one entry per module and language) as the
     *   current shape: the first entry of a code gives the name, the first icon the icon; an entry
     *   without a module belonged to the web.
     * @param array<int, mixed> $list Entries.
     * @return array{languages: array<int, array<string, mixed>>, modules: array<string, array<int, array<string, mixed>>>}
     */
    private static function fromFlatList(array $list): array
    {
        $catalog = [];
        $modules = [];
        foreach ($list as $entry) {
            if (!is_array($entry) || !is_string($entry['code'] ?? null)) {
                continue;
            }
            $code = strtolower($entry['code']);
            $catalog[$code] ??= ['code' => $code, 'name' => (string) ($entry['name'] ?? strtoupper($code)), 'icon_path' => null];
            if ($catalog[$code]['icon_path'] === null && !empty($entry['icon_path'])) {
                $catalog[$code]['icon_path'] = (string) $entry['icon_path'];
            }
            $module = is_string($entry['module'] ?? null) && $entry['module'] !== '' ? $entry['module'] : 'web';
            $modules[$module][] = ['code' => $code, 'active' => !empty($entry['active'])];
        }

        return ['languages' => array_values($catalog), 'modules' => $modules];
    }

    /**
     * @description Entries of a module: catalog codes only, each once, Czech first and switched on.
     * @param array<int, mixed> $entries Stored entries.
     * @param array<string, array<string, mixed>> $catalog Catalog by code.
     * @return array<int, array{code: string, active: bool}>
     */
    private static function cleanModule(array $entries, array $catalog): array
    {
        $clean = [MissingTranslations::PRIMARY => ['code' => MissingTranslations::PRIMARY, 'active' => true]];
        foreach ($entries as $entry) {
            $code = is_array($entry) ? strtolower((string) ($entry['code'] ?? '')) : '';
            if ($code === '' || $code === MissingTranslations::PRIMARY || !isset($catalog[$code]) || isset($clean[$code])) {
                continue;
            }
            $clean[$code] = ['code' => $code, 'active' => !empty($entry['active'])];
        }

        return array_values($clean);
    }

    /**
     * @description Languages of the catalog.
     * @return array<int, array{code: string, name: string, isBuiltIn: bool, icon_path: string|null}>
     */
    public static function all(): array
    {
        return self::state()['languages'];
    }

    /**
     * @description One language of the catalog.
     * @param string $code Code (any case).
     * @return array<string, mixed>|null
     */
    public static function find(string $code): ?array
    {
        $code = strtolower($code);
        foreach (self::all() as $lang) {
            if ($lang['code'] === $code) {
                return $lang;
            }
        }

        return null;
    }

    /**
     * @description Codes of the catalog (lower case).
     * @return array<int, string>
     */
    public static function codes(): array
    {
        return array_column(self::all(), 'code');
    }

    /**
     * @description Translation modules of the registered applications (the ones that choose their
     *   languages - web, e-shop …).
     * @return array<int, string>
     */
    public static function registeredModules(): array
    {
        return AppRegistry::languageModules();
    }

    /**
     * @description Languages a module offers, with the name / icon of the catalog. The core
     *   (AppManifest::CORE_LANGUAGES) offers the whole catalog, switched on where any application
     *   shows it. A module that has stored nothing yet offers Czech and English (both on).
     * @param string $module Module id.
     * @return array<int, array{code: string, name: string, active: bool, isBuiltIn: bool, icon_path: string|null, module: string}>
     */
    public static function moduleLanguages(string $module): array
    {
        return self::languagesOf(self::state(), $module);
    }

    /**
     * @description moduleLanguages() of a given state (one read of the file for many modules).
     * @param array $state Normalized state.
     * @param string $module Module id.
     * @return array<int, array<string, mixed>>
     */
    private static function languagesOf(array $state, string $module): array
    {
        $catalog = array_column($state['languages'], null, 'code');
        if ($module === AppManifest::CORE_LANGUAGES) {
            $active = self::activeCodesOfAll($state);
            $entries = array_map(fn (array $lang) => ['code' => $lang['code'], 'active' => in_array($lang['code'], $active, true)], $state['languages']);
        } else {
            $entries = $state['modules'][$module] ?? array_map(
                fn (string $code) => ['code' => $code, 'active' => true],
                array_values(array_filter(self::DEFAULT_MODULE_CODES, fn (string $code) => isset($catalog[$code])))
            );
        }

        return array_map(fn (array $entry) => [
            'code'      => $entry['code'],
            'name'      => $catalog[$entry['code']]['name'],
            'active'    => $entry['active'],
            'isBuiltIn' => $catalog[$entry['code']]['isBuiltIn'],
            'icon_path' => $catalog[$entry['code']]['icon_path'],
            'module'    => $module,
        ], array_values(array_filter($entries, fn (array $entry) => isset($catalog[$entry['code']]))));
    }

    /**
     * @description Codes visitors see somewhere: Czech and every language switched on in a
     *   registered module.
     * @param array|null $state State (null = read it).
     * @return array<int, string>
     */
    public static function activeCodesOfAll(?array $state = null): array
    {
        $state ??= self::state();
        $codes = [MissingTranslations::PRIMARY];
        foreach (self::registeredModules() as $module) {
            foreach (self::languagesOf($state, $module) as $lang) {
                if ($lang['active']) {
                    $codes[] = $lang['code'];
                }
            }
        }

        return array_values(array_intersect(array_column($state['languages'], 'code'), array_unique($codes)));
    }

    /**
     * @description For the core page: where every language of the catalog is offered.
     * @return array<string, array<int, array{module: string, active: bool}>> Code => modules offering it.
     */
    public static function usage(): array
    {
        $state = self::state();
        $usage = array_fill_keys(array_column($state['languages'], 'code'), []);
        foreach (self::registeredModules() as $module) {
            foreach (self::languagesOf($state, $module) as $lang) {
                $usage[$lang['code']][] = ['module' => $module, 'active' => $lang['active']];
            }
        }

        return $usage;
    }

    /**
     * @description Changes the stored state under the lock and writes it at once.
     * @param callable(array): array $change Gets the current state, returns the new one.
     * @return array The written state.
     * @throws \Illuminate\Contracts\Cache\LockTimeoutException When another change holds the lock too long.
     */
    public static function update(callable $change): array
    {
        return Cache::lock(self::LOCK, self::LOCK_SECONDS)->block(self::LOCK_SECONDS, function () use ($change) {
            $state = self::normalize($change(self::stored()));
            self::write($state);

            return $state;
        });
    }

    /**
     * @description Writes the state (temporary file + rename).
     * @param array $state Normalized state.
     * @return void
     */
    private static function write(array $state): void
    {
        $path = self::path();
        File::ensureDirectoryExists(dirname($path));
        $temp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        File::put($temp, json_encode([
            'languages' => array_values($state['languages']),
            'modules'   => (object) $state['modules'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        File::move($temp, $path);
    }
}
