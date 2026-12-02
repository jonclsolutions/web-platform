<?php
/**
 * @file JsServersRetentionSource.php
 * @path app/Apps/JsServers/Services/JsServersRetentionSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Retention contribution of JS Servery (GDPR storage limitation): its audit log
 *   (js_servers_logs - names, e-mails and addresses of the sysadmins who acted) is deleted by the
 *   core `audit_logs` period like the logs of every other application. JS Servery has no other
 *   personal data with a period of its own: the reports of the servers keep no personal data and
 *   are deleted after 7 days by js-servers:prune; the recipients of the e-mails are an own choice
 *   of an account (deleted with it).
 * @dependencies JsServersLog
 */

namespace App\Apps\JsServers\Services;

use App\Apps\JsServers\Models\JsServersLog;
use App\Services\Retention\RetentionSource;
use Illuminate\Support\Carbon;

final class JsServersRetentionSource implements RetentionSource
{
    /** @description See RetentionSource::defaults() - no kind of data of its own. */
    public function defaults(): array
    {
        return [];
    }

    /** @description See RetentionSource::purge() - nothing of its own to delete. */
    public function purge(string $key, Carbon $cutoff): int
    {
        return 0;
    }

    /** @description See RetentionSource::auditLogModels(). */
    public function auditLogModels(): array
    {
        return [JsServersLog::class];
    }

    /** @description See RetentionSource::cleanUp() - none (reports: js-servers:prune). */
    public function cleanUp(): array
    {
        return [];
    }
}
