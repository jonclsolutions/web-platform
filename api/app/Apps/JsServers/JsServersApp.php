<?php
/**
 * @file JsServersApp.php
 * @path app/Apps/JsServers/JsServersApp.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manifest of the application "JS Servery" - the overview of the servers of the
 *   clients: every registered installation sends the summary of its system status (Core → Stav
 *   systému) signed with its own key; the central installation shows them in one place and e-mails
 *   when a server is silent or fails. Registered in config/apps.php.
 * @note Switched on only on the central installation (`JS_SERVERS_ENABLED=true`, config/apps.php
 *   `enabled`) - elsewhere it does not exist (no routes, tab, scheduled jobs).
 * @note For the sysadmin role only (sysadminOnly()): it has no permissions at all - its routes use
 *   the middleware `sysadmin`, its manual pages the permission `sysadmin`; the tab permission below
 *   is never seeded nor granted (AppManifest::openTo() ignores it for this application).
 * @note The central installation never connects to the servers of the clients and never runs
 *   anything on them - the clients send, it only receives (docs/deploy/js_servers.md).
 * @dependencies AppManifest; JsServersLog, PruneReportsCommand, SendAlertsCommand, ServerAlerts,
 *   JsServersNotificationSource; config.php (`config('js-servers.…')`).
 */

namespace App\Apps\JsServers;

use App\Apps\JsServers\Console\PruneReportsCommand;
use App\Apps\JsServers\Console\SendAlertsCommand;
use App\Apps\JsServers\Models\JsServersLog;
use App\Apps\JsServers\Models\JsServersServer;
use App\Apps\JsServers\Services\JsServersNotificationSource;
use App\Apps\JsServers\Services\JsServersRetentionSource;
use App\Apps\JsServers\Support\ServerAlerts;
use App\Support\Apps\AppManifest;
use Illuminate\Console\Scheduling\Schedule;
use App\Support\History\HistoryType;

final class JsServersApp extends AppManifest
{
    /** @description See AppManifest::id(). */
    public function id(): string
    {
        return 'js-servers';
    }

    /** @description See AppManifest::tabPermission() - never granted (see the class note). */
    public function tabPermission(): string
    {
        return 'view-js-servers';
    }

    /**
     * @description See AppManifest::historyModels() - the registered servers (issue #82).
     * @return array<string, HistoryType>
     */
    public function historyModels(): array
    {
        return [
            // only the sysadmin (the whole application is his)
            'js_servers_server' => HistoryType::record(JsServersServer::class, null),
        ];
    }

    /** @description See AppManifest::retentionSources() - its audit log (GDPR storage limitation). */
    public function retentionSources(): array
    {
        return [JsServersRetentionSource::class];
    }

    /** @description See AppManifest::logModel(). */
    public function logModel(): string
    {
        return JsServersLog::class;
    }

    /** @description See AppManifest::sysadminOnly(). */
    public function sysadminOnly(): bool
    {
        return true;
    }

    /** @description See AppManifest::commands(). */
    public function commands(): array
    {
        return [PruneReportsCommand::class, SendAlertsCommand::class];
    }

    /** @description See AppManifest::notificationSources() - the servers with a problem (sysadmin only). */
    public function notificationSources(): array
    {
        return [JsServersNotificationSource::class];
    }

    /**
     * @description See AppManifest::notificationModels() - new / changed records of the kinds of
     *   the menu (instant updates).
     */
    public function notificationModels(): array
    {
        return [JsServersServer::class];
    }

    /**
     * @description See AppManifest::schedule() - the reports older than 7 days go every hour (GDPR
     *   storage limitation, although they hold technical data only); the e-mails about the problems
     *   of the servers every 5 minutes (ServerAlerts - no withoutOverlapping(): its lock lives in
     *   the cache and the e-mails must go without it too, ServerAlerts::run() holds its own).
     * @param Schedule $schedule The scheduler.
     * @return void
     */
    public function schedule(Schedule $schedule): void
    {
        $schedule->command(PruneReportsCommand::class)->hourly()->name('js-servers-prune');
        $schedule->command(SendAlertsCommand::class)->cron('*/' . ServerAlerts::INTERVAL_MINUTES . ' * * * *')
            ->runInBackground()->name('js-servers-alerts');
    }
}
