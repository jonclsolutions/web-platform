<?php
/**
 * @file AppManifest.php
 * @path app/Support/Apps/AppManifest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Description of one application of the platform for the core. The core never
 * names an application or its classes - it asks the registered manifests (config/apps.php via
 * AppRegistry) for what it needs: base data, retention, calendar entries, upload rules and
 * folders, the audit log, morph aliases, the types of the history of records, Artisan commands and scheduled jobs, what to do when a
 * language is deleted, which central languages it offers, the public pages for search engines and the root of the site - and the files
 * of the application found by convention in its folder (app/Apps/<App>/): `routes.php`,
 * `Database/Migrations`, `Resources/views` (view namespace = id), `Resources/knowledge-base`.
 * @usage One final class per application in the root of its folder (e.g.
 *   App\Apps\Web\WebApp in app/Apps/Web/WebApp.php) extending this class, listed in
 *   config/apps.php. Only id(), tabPermission() and logModel() are required; the rest defaults to
 *   "nothing".
 * @note An application may be switched on / off per installation (config/apps.php `enabled`,
 *   AppRegistry::enabled()) and may be for the sysadmin role only (sysadminOnly()); openTo() is the
 *   one rule of the core who may see an application.
 * @dependencies none
 */

namespace App\Support\Apps;

use Illuminate\Console\Scheduling\Schedule;

abstract class AppManifest
{
    /**
     * @var string languageModule() of an application without its own public texts whose content
     *   follows the central languages of the core (the whole catalog, LanguageCatalog) - e.g. the
     *   order e-mail of the project portal.
     */
    public const CORE_LANGUAGES = 'core';

    /**
     * @description Identifier of the application - also the first API path segment of its admin
     *   routes (`api/<id>/…`) and its translation module (`translations/<id>/…`).
     * @return string e.g. 'web'
     */
    abstract public function id(): string;

    /**
     * @description Permission that shows the application in the admin at all (its tab) - without
     *   it no page and no calendar entry of the application is offered.
     * @return string e.g. 'view-web'
     */
    abstract public function tabPermission(): string;

    /**
     * @description Audit log model of the application (LogsActivity target of its changes,
     *   exports, downloads of its files and translation changes).
     * @return class-string<\Illuminate\Database\Eloquent\Model>
     */
    abstract public function logModel(): string;

    /**
     * @description The application is for the sysadmin role only: its tab, data, calendar entries,
     *   notifications, release notes and application card are never offered to another account -
     *   no permission opens it (not even one named like its tab permission). Its routes must use
     *   the middleware `sysadmin`, its admin pages the guard of the sysadmin.
     * @return bool Off by default.
     */
    public function sysadminOnly(): bool
    {
        return false;
    }

    /**
     * @description Whether an account may see the application (its tab) - the one rule of the core.
     * @param array<int, string>|null $permissions Effective permission keys; null = the sysadmin.
     * @return bool The sysadmin always; another account never for a sysadminOnly() application,
     *   else with the tab permission.
     */
    final public function openTo(?array $permissions): bool
    {
        if ($permissions === null) {
            return true;
        }

        return !$this->sysadminOnly() && in_array($this->tabPermission(), $permissions, true);
    }

    /**
     * @description Folder of the application (the folder of its manifest class).
     * @return string Absolute path.
     */
    final public function basePath(): string
    {
        return dirname((string) (new \ReflectionClass(static::class))->getFileName());
    }

    /**
     * @description Route file of the application (`routes.php` in its folder), loaded inside the
     *   `api` route group before the scanner fallback route.
     * @return string|null Null when the application has no routes.
     */
    public function routesFile(): ?string
    {
        return $this->existingPath('routes.php');
    }

    /**
     * @description Configuration of the application (`config.php` in its folder), merged as the
     *   config key of its id (`config('<id>.…')`, e.g. `config('shop.payment_simulation')`).
     *   The id must therefore not be the name of a file of `config/`.
     * @return string|null Null when the application has no configuration.
     */
    public function configFile(): ?string
    {
        return $this->existingPath('config.php');
    }

    /**
     * @description Migrations of the application (`Database/Migrations`).
     * @return string|null
     */
    public function migrationsPath(): ?string
    {
        return $this->existingPath('Database/Migrations');
    }

    /**
     * @description Blade views of the application (`Resources/views`), used as `<id>::name`.
     * @return string|null
     */
    public function viewsPath(): ?string
    {
        return $this->existingPath('Resources/views');
    }

    /**
     * @description Pages of the internal manual about the application (`Resources/knowledge-base`
     *   with structure.json and {lang}.json, merged by App\Support\KnowledgeBase\KnowledgeBase).
     * @return string|null
     */
    public function knowledgeBasePath(): ?string
    {
        return $this->existingPath('Resources/knowledge-base');
    }

    /**
     * @description Route middleware aliases of the application (alias => class).
     * @return array<string, class-string>
     */
    public function middlewareAliases(): array
    {
        return [];
    }

    /**
     * @description Artisan commands of the application.
     * @return array<int, class-string<\Illuminate\Console\Command>>
     */
    public function commands(): array
    {
        return [];
    }

    /**
     * @description Scheduled jobs of the application (routes/console.php asks every registered
     *   application) - e.g. `$schedule->command(MyCommand::class)->hourly()`.
     * @param Schedule $schedule The scheduler.
     * @return void
     */
    public function schedule(Schedule $schedule): void
    {
    }

    /**
     * @description Base data seeders (permissions, page titles, settings rows, default media),
     *   run by BaseDataSeeder after the core data.
     * @return array<int, class-string<\Database\Seeders\ModuleBaseDataSeeder>>
     */
    public function baseDataSeeders(): array
    {
        return [];
    }

    /**
     * @description Retention sources of the application (GDPR storage limitation).
     * @return array<int, class-string<\App\Services\Retention\RetentionSource>>
     */
    public function retentionSources(): array
    {
        return [];
    }

    /**
     * @description Sources of the admin calendar (dated events and open work).
     * @return array<int, class-string<\App\Services\Agenda\AgendaSource>>
     */
    public function agendaSources(): array
    {
        return [];
    }

    /**
     * @description Source of the dashboard of the application (metrics over time and the matters
     *   that need attention) - at most one is used (the first valid one); none = the dashboard of
     *   the application gets no metrics from the shared dashboard endpoints.
     * @return array<int, class-string<\App\Services\Dashboard\DashboardSource>>
     */
    public function dashboardSources(): array
    {
        return [];
    }

    /**
     * @description View permission of the dashboard page of the application (e.g.
     *   `shop-view-dashboard`): the shared dashboard endpoints answer nothing to an account
     *   without it (the sysadmin role has all) - the same rule as the admin page. Null = the
     *   application has no dashboard page (its source, if any, is answered by the page permissions alone).
     * @return string|null
     */
    public function dashboardPermission(): ?string
    {
        return null;
    }

    /**
     * @description Sources of the admin notifications (numbers of unread records in the side menu).
     * @return array<int, class-string<\App\Services\Notifications\NotificationSource>>
     */
    public function notificationSources(): array
    {
        return [];
    }

    /**
     * @description Signal types of the instant updates the application sends
     *   (App\Support\Realtime\Realtime::signal(); `<prefix>.<thing>.<change>`, ids only - never
     *   data). Unregistered types are refused, so a removed application leaves no signals behind.
     *   Every type starts with realtimePrefix() + "." (RealtimeTypesTest).
     * @return array<int, string>
     */
    public function realtimeSignals(): array
    {
        return [];
    }

    /**
     * @description First segment of the signal types of the application (audit R-18): its own,
     *   never `core` / `auth` nor the prefix of another application - so two applications never
     *   send the same type and a frontend listening to `<prefix>.*` hears only this one. Default:
     *   the id with `_` instead of `-` (a type segment has no hyphen).
     * @return string
     */
    public function realtimePrefix(): string
    {
        return str_replace('-', '_', $this->id());
    }

    /**
     * @description Models whose new or changed records may change a number of the admin menu of
     *   the application (its notification kinds): every save / delete tells the admins of the
     *   application's tab to load the numbers again (core.notifications.changed) - instead of
     *   waiting for the next minute. Only ids-free signals, the numbers come from the API.
     * @return array<int, class-string<\Illuminate\Database\Eloquent\Model>>
     */
    public function notificationModels(): array
    {
        return [];
    }

    /**
     * @description Models of the maintenance switch of the application (availability()): a saved
     *   record tells the admins of its tab that the state of the application changed
     *   (core.apps.changed) - two admins never work with a different idea of whether it is online.
     * @return array<int, class-string<\Illuminate\Database\Eloquent\Model>>
     */
    public function availabilityModels(): array
    {
        return [];
    }

    /**
     * @description Upload profiles of the application (AttachmentPolicy): name => extensions,
     *   max_files, max_file_kb, max_total_bytes. Names must be unique over all applications.
     * @return array<string, array{extensions: list<string>, max_files: int, max_file_kb: int, max_total_bytes: int|null}>
     */
    public function uploadProfiles(): array
    {
        return [];
    }

    /**
     * @description Folders of the private disk the application uploads attachments to - checked
     *   daily for files without a record (storage:prune-orphans).
     * @return array<int, string>
     */
    public function uploadFolders(): array
    {
        return [];
    }

    /**
     * @description Morph aliases of the application's models that own attachments (stored in
     *   `attachable_type` instead of the class name, so the class may move).
     * @return array<string, class-string<\Illuminate\Database\Eloquent\Model>>
     */
    public function morphMap(): array
    {
        return [];
    }

    /**
     * @description History types of the application's models (issue #82, RecordHistory): records
     *   with their own history (the "History" button of their detail, read under the rule of the
     *   detail) and parts of records (written into the history of their record). Keys are global -
     *   prefix them with the application (`shop_order`).
     * @return array<string, \App\Support\History\HistoryType>
     */
    public function historyModels(): array
    {
        return [];
    }

    /**
     * @description Permission needed to change the application's translations and languages
     *   (null = only the sysadmin).
     * @return string|null
     */
    public function translationPermission(): ?string
    {
        return null;
    }

    /**
     * @description Public availability of the application (its maintenance switch) - read fresh
     *   from the database by the status overview of the core. Null = the application has no
     *   public pages; public pages without a switch are always active.
     * @return AppAvailability|null
     */
    public function availability(): ?AppAvailability
    {
        return null;
    }

    /**
     * @description Whether the public home page of the application is the root of the site (`/`
     *   → `/<language>`): the server sends a visitor of the bare domain to the language of the
     *   browser among the languages of this application (PublicSeoController::root()).
     * @return bool Off by default; one application of a build has it (the website).
     */
    public function servesSiteRoot(): bool
    {
        return false;
    }

    /**
     * @description Public pages of the application for search engines (sitemap.xml): paths without
     *   the language (`/`, `/services`, `/jobs/<slug>`); the core lists each in every active
     *   language of the application (translation module = id()) with hreflang alternates. Called
     *   only while the application is available (availability()).
     * @return array<int, string> Paths, e.g. ['/', '/faq']; none by default (private pages,
     *   portals with tokens and forms do not belong here).
     */
    public function sitemapPaths(): array
    {
        return [];
    }

    /**
     * @description Pages of the application where a client of the company gets help - the footer of the
     *   public web lists them in its column of the support while the application runs.
     * @return array<int, array{path: string, label_i18n: array<string, string>}> Path without the
     *   language (`/helpdesk`), language code => text; none by default.
     */
    public function supportLinks(): array
    {
        return [];
    }

    /**
     * @description Paths of the application search engines must not crawl (robots.txt `Disallow`),
     *   e.g. private links with a secret in the address; an asterisk segment stands for the
     *   language prefix (see BookingApp). Listed whatever the availability of the application.
     * @return array<int, string> Paths; none by default.
     */
    public function robotsDisallowed(): array
    {
        return [];
    }

    /**
     * @description Whether the public part of the application may show its release notes
     *   (GET public/releases/{id} - the `public` changes of this application in the changelog).
     *   Off by default: visitors of a web, a shop or a portal are not interested in them; an
     *   application for technical users can switch it on. The admin always shows them.
     * @return bool
     */
    public function publicChangelog(): bool
    {
        return false;
    }

    /**
     * @description Removes the texts of a language the admin deleted from the application's
     *   content (e.g. translated FAQ items).
     * @param string $code Language code.
     * @return void
     */
    public function languageDeleted(string $code): void
    {
    }

    /**
     * @description Records of the content of the application (stored per language) missing a text
     *   in a language of its languageModule() - a language may be switched on only without any
     *   (LanguageCompleteness). Keys are the parts of the content (`faq`, `jobs`…).
     * @param string $code Language code.
     * @return array<string, int> Part => records missing a text ([] = nothing missing / no content).
     */
    public function contentMissing(string $code): array
    {
        return [];
    }

    /**
     * @description Admin pages of the application the installation does not use (a setting of the application, e.g. a small e-shop without suppliers):
     *   the menu, the search and the manual leave them out, their endpoints answer 404 (middleware `app.page`). Their data stay.
     * @return array<int, string> Paths below `/admin/<id>/` ([] = every page is on).
     */
    public function switchedOffPages(): array
    {
        return [];
    }

    /**
     * @description Permissions of the application that reach personal data or security (shown
     *   marked on the role page - CorePermission::isSensitive()). Every `*-delete` and
     *   `*-set-maintenance-mode` is marked anyway.
     * @return array<int, string> Permission keys.
     */
    public function sensitivePermissions(): array
    {
        return [];
    }

    /**
     * @description Keys of the texts of the application's own translation module (dot paths,
     *   e.g. `footer.copyright_text`) switched off on its public pages - not counted as missing in
     *   any language (MissingTranslations; the text editor gets them with the completeness).
     * @return array<int, string> Switched-off keys ([] = all texts are shown).
     */
    public function hiddenTextKeys(): array
    {
        return [];
    }

    /**
     * @description Translation module whose languages the content of the application uses -
     *   its own id by default; an application without its own public texts returns
     *   CORE_LANGUAGES (the central catalog of the core - never the module of another
     *   application). A language removed from that module (or deleted from the catalog) calls
     *   languageDeleted() of the application.
     * @return string Module id (`languages/{module}`) or CORE_LANGUAGES.
     */
    public function languageModule(): string
    {
        return $this->id();
    }

    /**
     * @description Whether the application has its own public texts and offers its own selection
     *   of the central languages (window "Jazyky" of its texts, LanguageCatalog) - by default the
     *   applications whose translations can be edited (translationPermission()).
     * @return bool
     */
    public function choosesLanguages(): bool
    {
        return $this->translationPermission() !== null;
    }

    /**
     * @description Media of the public pages of the application the admin may change (Texts →
     *   Media, the visual editor): key => declaration (App\Support\Media\MediaSlot::of() -
     *   type image / video, page, width, height, widths, max_kb, default asset). Only the file
     *   changes - the page keeps its layout; without an upload the page shows its default.
     * @return array<string, array<string, mixed>>
     */
    public function mediaSlots(): array
    {
        return [];
    }

    /**
     * @description Permissions of the media of the application: `view` (the Media tab) and
     *   `update` (upload, back to the default); null = the application has no media management.
     * @return array{view: string, update: string}|null
     */
    public function mediaPermissions(): ?array
    {
        return null;
    }

    /**
     * @description Parts of the public pages of the application that may be embedded into a page
     *   of another application (an iframe of the same site - App\Support\Embeds\EmbedRegistry):
     *   only what can be shown now (e.g. the public events of the reservations). Each item:
     *   `key` (stable - `<application>.<thing>[.<id>]`), `label_i18n` (language code => name for
     *   the admin and the title of the frame) and `path` (the page without the language,
     *   `/booking/embed/konzultace` - the page shows itself without its own header / footer and
     *   reports its height - shared/utils/embed-height.ts).
     * @return array<int, array{key: string, label_i18n: array<string, string>, path: string}>
     */
    public function embeds(): array
    {
        return [];
    }

    /**
     * @description Pages of the application where the embedded parts of other applications may be
     *   placed (at the end of the page): page key => label_i18n. [] = it hosts nothing.
     * @return array<string, array<string, string>>
     */
    public function embedPages(): array
    {
        return [];
    }

    /**
     * @description Permissions of placing embedded parts on the pages of the application: `view`
     *   and `update` (null = it hosts nothing; the sysadmin always may).
     * @return array{view: string, update: string}|null
     */
    public function embedPermissions(): ?array
    {
        return null;
    }

    /**
     * @description Absolute path of a file / folder of the application when it exists.
     * @param string $relative Path below the application folder.
     * @return string|null
     */
    private function existingPath(string $relative): ?string
    {
        $path = $this->basePath() . '/' . $relative;

        return file_exists($path) ? $path : null;
    }
}
