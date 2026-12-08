<?php
/**
 * @file AppLogMetrics.php
 * @path app/Services/Dashboard/AppLogMetrics.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The metrics of the log of an application that every application dashboard shows
 *   the same way (section `operation` - "Provoz"): changes of data (AuditLog::CHANGE_EVENTS),
 *   every row of the log and the errors (AuditLog::ERROR_EVENTS) - each with the filter of the
 *   area of the log (`log_module`); and the attention item of the errors of the last
 *   RECENT_ERROR_HOURS with the link to the errors of the log. Only with the view permission of
 *   the log of the application (DashboardContext::can).
 * @usage In a DashboardSource of an application:
 *   `...AppLogMetrics::trends($dashboard, ShopLog::class, 'shop-view-logs')`,
 *   `AppLogMetrics::recentErrors($dashboard, ShopLog::class, 'shop-view-logs', '/admin/shop/logs')`.
 *   The labels are shared by the dashboards (`dashboard.trend_<key>`, `dashboard.group_operation`,
 *   `dashboard.attention_errors_recent` of the admin) - an application needs no own texts for them.
 * @dependencies DashboardContext, AuditLog (event types of the rows).
 */

namespace App\Services\Dashboard;

use App\Models\Core\AuditLog;

final class AppLogMetrics
{
    /** @description Section of the nodes of the log metrics. */
    public const GROUP = 'operation';

    /** @description Errors of this many last hours need attention. */
    public const RECENT_ERROR_HOURS = 24;

    /** @description Metrics of the log, in the order of the nodes. */
    public const METRICS = ['changes', 'log_entries', 'errors'];

    /** @description Filter of the metrics by the area (module) of the row (like the core). */
    public const LOG_MODULE_FILTER = 'log_module';

    /**
     * @description The log metrics of an application the user may see.
     * @param DashboardContext $dashboard Permission check and metric builder.
     * @param class-string<AuditLog> $logModel Model of the log of the application.
     * @param string $permission View permission of the log page.
     * @param array<int, string> $only Which of METRICS (e.g. without `changes` for a log whose
     *   rows have their own event types - the reservations).
     * @return array<int, array<string, mixed>> Metrics (none without the permission).
     */
    public static function trends(DashboardContext $dashboard, string $logModel, string $permission, array $only = self::METRICS): array
    {
        if (!$dashboard->can($permission)) {
            return [];
        }
        $byArea = ['key' => self::LOG_MODULE_FILTER, 'column' => 'module'];
        $metrics = [];
        foreach (array_intersect(self::METRICS, $only) as $key) {
            $query = $logModel::query();
            match ($key) {
                'changes' => $query->whereIn('event_type', AuditLog::CHANGE_EVENTS),
                'errors'  => $query->whereIn('event_type', AuditLog::ERROR_EVENTS),
                default   => null,
            };
            $metrics[] = $dashboard->trend($key, $query, tone: $key === 'errors' ? 'up_bad' : 'neutral', group: self::GROUP, filterBy: $byArea);
        }

        return $metrics;
    }

    /**
     * @description Errors of the log of the last RECENT_ERROR_HOURS - an attention item with the
     *   link to the errors of the log page (null without one or without the permission).
     * @param DashboardContext $dashboard Permission check and item builder.
     * @param class-string<AuditLog> $logModel Model of the log of the application.
     * @param string $permission View permission of the log page.
     * @param string $logsPage Admin page of the log, e.g. `/admin/shop/logs`.
     * @return array<string, mixed>|null
     */
    public static function recentErrors(DashboardContext $dashboard, string $logModel, string $permission, string $logsPage): ?array
    {
        if (!$dashboard->can($permission)) {
            return null;
        }
        $count = $logModel::query()->whereIn('event_type', AuditLog::ERROR_EVENTS)
            ->where('created_at', '>=', now()->subHours(self::RECENT_ERROR_HOURS))->count();

        return $dashboard->attention('errors_recent', $count, "{$logsPage}?preset=errors", 'danger');
    }
}
