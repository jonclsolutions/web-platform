<?php
/**
 * @file JsServersNotificationSource.php
 * @path app/Apps/JsServers/Services/JsServersNotificationSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Notification of JS Servery: the servers with a problem - failing, silent, warning or
 *   never reported (the same as the filter "Jen problémy" of the page Servery) - an attention kind
 *   (orange dot at Servery, the tab and the module switcher), shown until the problems are gone.
 *   For the sysadmin only. Registered in JsServersApp::notificationSources().
 * @dependencies JsServersServer, NotificationContext
 */

namespace App\Apps\JsServers\Services;

use App\Apps\JsServers\Models\JsServersServer;
use App\Services\Notifications\NotificationContext;
use App\Services\Notifications\NotificationSource;

final class JsServersNotificationSource implements NotificationSource
{
    /** @description States of a server that count as a problem. */
    public const PROBLEM_STATES = ['fail', JsServersServer::STATE_SILENT, 'warn', JsServersServer::STATE_NEVER];

    /** @description See NotificationSource::kinds(). */
    public function kinds(NotificationContext $context): array
    {
        if (!$context->isSysadmin()) {
            return [];
        }

        return [$context->attention('js_servers_problems', '/admin/js-servers/servers', self::problems())];
    }

    /**
     * @description Servers with a problem now.
     * @return int
     */
    public static function problems(): int
    {
        return JsServersServer::query()
            ->get(['id', 'is_blocked', 'last_report_at', 'last_status'])
            ->filter(fn (JsServersServer $server) => in_array($server->state(), self::PROBLEM_STATES, true))
            ->count();
    }
}
