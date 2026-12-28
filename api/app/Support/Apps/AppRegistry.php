<?php
/**
 * @file AppRegistry.php
 * @path app/Support/Apps/AppRegistry.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Read access of the core to the applications registered in config/apps.php
 * (manifests, AppManifest). A listed class that does not exist or is no manifest is skipped, so
 * deleting an application's folder never breaks the core; classes a manifest names are checked
 * the same way.
 * @note Switched-off applications (config/apps.php `enabled`, e.g. `JS_SERVERS_ENABLED=false`):
 *   apps() and everything built on it (routes, scheduled jobs, commands, middleware, views, tabs,
 *   knowledge base, notifications, calendar, uploads, translations, release notes, the
 *   application status) leave them out - for the installation they do not exist. installed()
 *   keeps them for what must not depend on the switch: their migrations (the tables exist
 *   everywhere, empty, so switching on needs no migration), the morph aliases and the areas of the
 *   changelog (one changelog for every installation).
 * @usage AppRegistry::apps(), AppRegistry::app('web'), AppRegistry::retentionSources(), …
 * @note The manifests are built once per configuration (memoized by the class list), so the
 *   registry is cheap even on hot paths (ModelChanges runs on every model event); a test that
 *   changes `apps.apps` gets the new list at once.
 * @dependencies AppManifest, config/apps.php
 */

namespace App\Support\Apps;

use App\Services\Agenda\AgendaSource;
use App\Services\Dashboard\DashboardSource;
use App\Services\Notifications\NotificationSource;
use App\Services\Retention\RetentionSource;
use Database\Seeders\ModuleBaseDataSeeder;

final class AppRegistry
{
    /** @var array<string, array<string, AppManifest>> Manifests per configured class list. */
    private static array $memo = [];

    /**
     * @description Registered applications switched on in this installation, in configured order.
     * @return array<string, AppManifest> id => manifest
     */
    public static function apps(): array
    {
        return array_filter(self::installed(), fn (AppManifest $app) => self::enabled($app->id()));
    }

    /**
     * @description Every registered application, also a switched-off one (see the class note).
     * @return array<string, AppManifest> id => manifest
     */
    public static function installed(): array
    {
        $classes = array_values(array_filter((array) config('apps.apps', []), 'is_string'));
        $key = implode('|', $classes);

        return self::$memo[$key] ??= self::build($classes);
    }

    /**
     * @description Whether an application is switched on in this installation (config/apps.php
     *   `enabled`; an application not listed there is always on).
     * @param string $id Application id.
     * @return bool
     */
    public static function enabled(string $id): bool
    {
        $switches = (array) config('apps.enabled', []);

        return !array_key_exists($id, $switches) || filter_var($switches[$id], FILTER_VALIDATE_BOOL);
    }

    /**
     * @description One application.
     * @param string $id Application id (e.g. 'web').
     * @return AppManifest|null Null when not registered (e.g. removed).
     */
    public static function app(string $id): ?AppManifest
    {
        return self::apps()[$id] ?? null;
    }

    /**
     * @description Admin pages switched off by the settings of the applications. A failure of one application hides nothing - the session of the
     *   admin is built from it.
     * @return array<string, array<int, string>> Application id => paths below `/admin/<id>/` (only applications with some).
     */
    public static function switchedOffPages(): array
    {
        $pages = [];
        foreach (self::apps() as $id => $app) {
            try {
                $pages[$id] = array_values($app->switchedOffPages());
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return array_filter($pages);
    }

    /**
     * @description Pages of the applications where a client gets help (footer of the public web).
     *   A failure of one application leaves only its links out.
     * @return array<int, array{path: string, label_i18n: array<string, string>}>
     */
    public static function supportLinks(): array
    {
        $links = [];
        foreach (self::apps() as $app) {
            try {
                array_push($links, ...$app->supportLinks());
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $links;
    }

    /**
     * @description Base data seeders of all applications.
     * @return array<int, class-string<ModuleBaseDataSeeder>>
     */
    public static function baseDataSeeders(): array
    {
        return self::classes(fn (AppManifest $app) => $app->baseDataSeeders(), ModuleBaseDataSeeder::class);
    }

    /**
     * @description Retention sources of all applications.
     * @return array<int, RetentionSource>
     */
    public static function retentionSources(): array
    {
        return array_map(fn (string $class) => app($class), self::classes(fn (AppManifest $app) => $app->retentionSources(), RetentionSource::class));
    }

    /**
     * @description Dashboard source of one application (its first valid one).
     * @param string $appId Id of the application.
     * @return DashboardSource|null Null for an unknown / switched off application or one without
     *   a source.
     */
    public static function dashboardSource(string $appId): ?DashboardSource
    {
        foreach (self::app($appId)?->dashboardSources() ?? [] as $class) {
            if (self::valid($class, DashboardSource::class)) {
                return app($class);
            }
        }

        return null;
    }

    /**
     * @description Calendar sources of all applications with the application they belong to.
     * @return array<int, array{0: AppManifest, 1: AgendaSource}>
     */
    public static function agendaSources(): array
    {
        $sources = [];
        foreach (self::apps() as $app) {
            foreach ($app->agendaSources() as $class) {
                if (self::valid($class, AgendaSource::class)) {
                    $sources[] = [$app, app($class)];
                }
            }
        }

        return $sources;
    }

    /**
     * @description Notification sources of all applications with the application they belong to.
     * @return array<int, array{0: AppManifest, 1: NotificationSource}>
     */
    public static function notificationSources(): array
    {
        $sources = [];
        foreach (self::apps() as $app) {
            foreach ($app->notificationSources() as $class) {
                if (self::valid($class, NotificationSource::class)) {
                    $sources[] = [$app, app($class)];
                }
            }
        }

        return $sources;
    }

    /**
     * @description Upload profiles of all applications (first one wins on a name clash).
     * @return array<string, array{extensions: list<string>, max_files: int, max_file_kb: int, max_total_bytes: int|null}>
     */
    public static function uploadProfiles(): array
    {
        $profiles = [];
        foreach (self::apps() as $app) {
            $profiles += $app->uploadProfiles();
        }

        return $profiles;
    }

    /**
     * @description Upload folders (private disk) of all applications.
     * @return array<int, string>
     */
    public static function uploadFolders(): array
    {
        $folders = [];
        foreach (self::apps() as $app) {
            array_push($folders, ...$app->uploadFolders());
        }

        return array_values(array_unique($folders));
    }

    /**
     * @description Morph aliases of all applications.
     * @return array<string, class-string>
     */
    public static function morphMap(): array
    {
        $map = [];
        foreach (self::installed() as $app) {
            $map += $app->morphMap();
        }

        return $map;
    }

    /**
     * @description Application whose model a morph alias / class belongs to.
     * @param string $type Stored `attachable_type` (alias, or a class name of older rows).
     * @return AppManifest|null
     */
    public static function ownerOfMorph(string $type): ?AppManifest
    {
        foreach (self::installed() as $app) {
            $map = $app->morphMap();
            if (isset($map[$type]) || in_array($type, $map, true)) {
                return $app;
            }
        }

        return null;
    }

    /**
     * @description Audit log model of an application.
     * @param string $id Application id.
     * @return class-string|null Null when the application is not registered.
     */
    public static function logModel(string $id): ?string
    {
        return self::app($id)?->logModel();
    }

    /**
     * @description Audit log models of all applications.
     * @return array<int, class-string>
     */
    public static function logModels(): array
    {
        return array_values(array_map(fn (AppManifest $app) => $app->logModel(), self::apps()));
    }

    /**
     * @description Permission that edits the translations of an application.
     * @param string $id Application id (= translation module).
     * @return string|null
     */
    public static function translationPermission(string $id): ?string
    {
        return self::app($id)?->translationPermission();
    }

    /**
     * @description Permissions of every application that may edit its translations.
     * @return array<int, string>
     */
    public static function translationPermissions(): array
    {
        return array_values(array_filter(array_map(fn (AppManifest $app) => $app->translationPermission(), self::apps())));
    }

    /**
     * @description Translation modules of the applications that offer their own selection of the
     *   central languages (AppManifest::choosesLanguages()).
     * @return array<int, string> Application ids.
     */
    public static function languageModules(): array
    {
        return array_values(array_map(fn (AppManifest $app) => $app->id(),
            array_filter(self::apps(), fn (AppManifest $app) => $app->choosesLanguages())));
    }

    /**
     * @description Instantiates the valid manifests.
     * @param array<int, string> $classes Configured classes.
     * @return array<string, AppManifest>
     */
    private static function build(array $classes): array
    {
        $apps = [];
        foreach ($classes as $class) {
            if (self::valid($class, AppManifest::class)) {
                $app = app($class);
                $apps[$app->id()] ??= $app;
            }
        }

        return $apps;
    }

    /**
     * @description Existing classes of the given kind collected from every manifest.
     * @param callable(AppManifest): array $pick Class list of one manifest.
     * @param class-string $kind Required parent class / interface.
     * @return array<int, class-string>
     */
    private static function classes(callable $pick, string $kind): array
    {
        $out = [];
        foreach (self::apps() as $app) {
            foreach ($pick($app) as $class) {
                if (self::valid($class, $kind)) {
                    $out[] = $class;
                }
            }
        }

        return $out;
    }

    /**
     * @description Whether the value names an existing class of the kind.
     * @param mixed $class Value of a list.
     * @param class-string $kind Required parent class / interface.
     * @return bool
     */
    private static function valid(mixed $class, string $kind): bool
    {
        return is_string($class) && class_exists($class) && is_subclass_of($class, $kind);
    }
}
