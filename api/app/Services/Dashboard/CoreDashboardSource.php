<?php
/**
 * @file CoreDashboardSource.php
 * @path app/Services/Dashboard/CoreDashboardSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Dashboard of the core (admin: core/dashboard).
 *   Metrics over time (the nodes and the chart) in four sections:
 *   - access: logins (login_success), active_users (different accounts that signed in - the
 *     record of the row, AuthController logs the account as `affected_entity_id`),
 *     failed_logins (AuditLog::LOGIN_FAILED_EVENTS);
 *   - data: changes (AuditLog::CHANGE_EVENTS), log_entries (every row), exports (rows of the
 *     module Export - exports and reports of data, GDPR);
 *   - security: security_events (not informative, by their first occurrence, kept for the
 *     retention of the security monitoring), denied (refused actions `…_denied`), errors
 *     (AuditLog::ERROR_EVENTS);
 *   - people: accounts (new accounts, with the number of all), cookie_consents (consents of the
 *     visitors, with the share of those allowing analytics - anonymous records).
 *   The log metrics are narrowed like the log list (CoreLogController::restrictForViewer - the
 *   rows of the system status only for the sysadmin). The filter `log_module` (the area of the
 *   log) is offered only by the metrics whose rows come from several areas - changes,
 *   log_entries, denied, errors - with the areas of their own rows; the sign-ins are always
 *   the area Auth and the exports always Export, so they have none. It narrows only the chart
 *   (`filtered`), the nodes keep the whole counts.
 *   Attention: security events waiting for a triage, activation links of accounts expiring
 *   within ACTIVATION_WARNING_DAYS, failing / warning checks of the last run of the system status
 *   and checks that do not run at all (no run within `system_status.stale_after_minutes` - the
 *   scheduler stopped; both sysadmin only), applications in maintenance and applications with an error in the last hour
 *   (both only of the applications the user may open - like the page Applications).
 * @note Roles, legal documents and external links are not metrics: they hardly change (a flat
 *   line) and their pages are in the side menu.
 * @dependencies DashboardContext, CoreLog, User, CoreSecurityEvent, CoreSecuritySetting, CookieConsent,
 *   LogDataExport, Like,
 *   AccountActivationToken, CoreSystemCheck, AppRegistry, CorePages, CoreLogController,
 *   CoreAppStatusController.
 */

namespace App\Services\Dashboard;

use App\Http\Controllers\Api\Core\CoreAppStatusController;
use App\Http\Controllers\Api\Core\CoreLogController;
use App\Http\Middleware\LogDataExport;
use App\Models\AccountActivationToken;
use App\Models\Core\AuditLog;
use App\Models\Core\CoreLog;
use App\Models\Core\CoreSecurityEvent;
use App\Models\Core\CoreSecuritySetting;
use App\Models\Core\CoreSystemCheck;
use App\Models\Legal\CookieConsent;
use App\Models\User;
use App\Support\Apps\AppManifest;
use App\Support\Apps\AppRegistry;
use App\Support\CorePages;
use App\Support\Database\Like;
use App\Support\SystemStatus\CheckResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CoreDashboardSource implements DashboardSource
{
    /** @description Activation links expiring within this many days need attention. */
    public const ACTIVATION_WARNING_DAYS = 3;

    /** @description Filter of the log metrics by the area (module) of the log row. */
    public const LOG_MODULE_FILTER = 'log_module';

    /** @description Retention (days) from which a metric is no longer marked as cut by it. */
    private const FULL_YEAR_DAYS = 365;

    /** @description See DashboardSource::trends(). */
    public function trends(DashboardContext $dashboard): array
    {
        $metrics = [];
        $logs = $dashboard->can('core-logs-view');
        $byArea = ['key' => self::LOG_MODULE_FILTER, 'column' => 'module'];
        if ($logs) {
            $metrics[] = $dashboard->trend('logins', $this->log($dashboard, fn (Builder $q) => $q->where('event_type', 'login_success')), group: 'access');
            // the row of a sign-in names the account as its record (user_id is empty - nobody is
            // signed in yet when it is written), so different accounts = different record ids
            $metrics[] = $dashboard->trend('active_users', $this->log($dashboard, fn (Builder $q) => $q->where('event_type', 'login_success')->where('affected_entity_type', 'User')), group: 'access', distinct: 'affected_entity_id');
            $metrics[] = $dashboard->trend('failed_logins', $this->log($dashboard, fn (Builder $q) => $q->whereIn('event_type', AuditLog::LOGIN_FAILED_EVENTS)), tone: 'up_bad', group: 'access');
            $metrics[] = $dashboard->trend('changes', $this->log($dashboard, fn (Builder $q) => $q->whereIn('event_type', AuditLog::CHANGE_EVENTS)), group: 'data', filterBy: $byArea);
            $metrics[] = $dashboard->trend('log_entries', $this->log($dashboard), group: 'data', filterBy: $byArea);
            $metrics[] = $dashboard->trend('exports', $this->log($dashboard, fn (Builder $q) => $q->where('module', LogDataExport::MODULE)), group: 'data');
        }
        if ($dashboard->can('core-security-view')) {
            $retention = (int) CoreSecuritySetting::current()->retention_days;
            $metrics[] = $dashboard->trend(
                'security_events',
                CoreSecurityEvent::query()->where('severity', '!=', CoreSecurityEvent::NO_TRIAGE_SEVERITY),
                'first_seen_at',
                'up_bad',
                keptDays: $retention > 0 && $retention < self::FULL_YEAR_DAYS ? $retention : null,
                group: 'security',
            );
        }
        if ($logs) {
            $metrics[] = $dashboard->trend('denied', $this->log($dashboard, fn (Builder $q) => $q->whereRaw(Like::sql('event_type'), [Like::suffix('_denied')])), tone: 'up_bad', group: 'security', filterBy: $byArea);
            $metrics[] = $dashboard->trend('errors', $this->log($dashboard, fn (Builder $q) => $q->whereIn('event_type', AuditLog::ERROR_EVENTS)), tone: 'up_bad', group: 'security', filterBy: $byArea);
        }
        if ($dashboard->can('core-administrators-view')) {
            $metrics[] = $dashboard->trend('accounts', User::query(), total: User::query()->count(), group: 'people');
        }
        if ($dashboard->can('core-legal-config-view')) {
            $metrics[] = $dashboard->trend('cookie_consents', CookieConsent::query(), group: 'people', ratio: $this->analyticsShare($dashboard));
        }

        return $metrics;
    }

    /** @description See DashboardSource::attention(). */
    public function attention(DashboardContext $dashboard): array
    {
        $items = [];
        if ($dashboard->can('core-security-view')) {
            $items[] = $dashboard->attention('security_events_new', CoreSecurityEvent::query()->awaitingTriage()->count(), '/admin/core/security-events?preset=new', 'danger');
        }
        if ($dashboard->can('core-administrators-view')) {
            $expiring = AccountActivationToken::query()
                ->whereBetween('expires_at', [now(), now()->addDays(self::ACTIVATION_WARNING_DAYS)])
                ->whereIn('user_id', User::query()->whereNull('activated_at')->select('id'))
                ->distinct()->count('user_id');
            $items[] = $dashboard->attention('activations_expiring', $expiring, '/admin/core/administrators');
        }
        if ($dashboard->isSysadmin()) {
            $items[] = $this->systemStatus($dashboard);
            $items[] = $this->systemStatusStale($dashboard);
        }
        [$maintenance, $errors] = $this->apps($dashboard);
        $items[] = $dashboard->attention('apps_errors', count($errors), $this->appsLink($errors), 'danger');
        $items[] = $dashboard->attention('apps_maintenance', count($maintenance), $this->appsLink($maintenance), 'info');

        return $items;
    }

    /**
     * @description Rows of the core log narrowed for the user (the rows of the system status only
     *   for the sysadmin).
     * @param DashboardContext $dashboard
     * @param \Closure(Builder): mixed|null $conditions Conditions of the metric (event types …).
     * @return Builder
     */
    private function log(DashboardContext $dashboard, ?\Closure $conditions = null): Builder
    {
        $query = CoreLog::query();
        if ($conditions) {
            $conditions($query);
        }
        CoreLogController::restrictForViewer($query, $dashboard->user());

        return $query;
    }

    /**
     * @description Share of the cookie consents of the current period that allow analytics (in
     *   percent; null without a consent).
     * @param DashboardContext $dashboard
     * @return int|null
     */
    private function analyticsShare(DashboardContext $dashboard): ?int
    {
        $all = $dashboard->range()->current(CookieConsent::query(), 'created_at')->count();
        if ($all === 0) {
            return null;
        }

        return (int) round($dashboard->range()->current(CookieConsent::query()->where('analytics', true), 'created_at')->count() / $all * 100);
    }

    /**
     * @description Checks of the last run of the system status that fail or warn - one item,
     *   danger when any fails.
     * @param DashboardContext $dashboard
     * @return array<string, mixed>|null
     */
    private function systemStatus(DashboardContext $dashboard): ?array
    {
        $latest = CoreSystemCheck::query()->orderByDesc('id')->first();
        $states = array_column(is_array($latest?->checks) ? $latest->checks : [], 'status');
        $failing = count(array_filter($states, fn ($state) => $state === CheckResult::FAIL));
        $warning = count(array_filter($states, fn ($state) => $state === CheckResult::WARN));

        return $dashboard->attention('system_status', $failing + $warning, '/admin/core/system-status', $failing > 0 ? 'danger' : 'warning');
    }

    /**
     * @description The checks of the system status do not run: no run yet, or the last one is
     *   older than `system_status.stale_after_minutes` (the scheduler stopped) - one item without
     *   a count, the problems of an old run say nothing about now.
     * @param DashboardContext $dashboard
     * @return array<string, mixed>|null
     */
    private function systemStatusStale(DashboardContext $dashboard): ?array
    {
        $last = CoreSystemCheck::query()->max('created_at');
        $stale = $last === null || Carbon::parse($last)->lt(now()->subMinutes((int) config('system_status.stale_after_minutes')));

        return $dashboard->attention('system_status_stale', $stale ? 1 : 0, '/admin/core/system-status', 'warning', countable: false);
    }

    /**
     * @description Where an item about applications leads: the page Applications, or the (first)
     *   application itself when the repository has no such page (config/core_pages.php) - its
     *   dashboard shows the same state and the maintenance switch.
     * @param array<int, string> $ids Ids of the applications of the item.
     * @return string
     */
    private function appsLink(array $ids): string
    {
        return CorePages::enabled(CorePages::APPS) || $ids === [] ? '/admin/core/apps' : "/admin/{$ids[0]}";
    }

    /**
     * @description Applications the user may open: which are in maintenance and which wrote
     *   an error into their log in the last hour (CoreAppStatusController::RECENT_ERROR_MINUTES).
     *   An application whose state cannot be read is skipped (the reason only to the server log).
     * @param DashboardContext $dashboard
     * @return array{0: array<int, string>, 1: array<int, string>} Ids of the applications.
     */
    private function apps(DashboardContext $dashboard): array
    {
        $maintenance = [];
        $errors = [];
        $since = now()->subMinutes(CoreAppStatusController::RECENT_ERROR_MINUTES);
        foreach (array_filter(AppRegistry::apps(), fn (AppManifest $app) => $app->openTo($dashboard->permissions())) as $app) {
            try {
                if ($app->availability()?->active === false) {
                    $maintenance[] = $app->id();
                }
                $log = $app->logModel();
                if ($log::query()->whereIn('event_type', AuditLog::ERROR_EVENTS)->where('created_at', '>=', $since)->exists()) {
                    $errors[] = $app->id();
                }
            } catch (Throwable $e) {
                Log::warning('Dashboard: application state not readable', ['app' => $app->id(), 'error' => $e->getMessage()]);
            }
        }

        return [$maintenance, $errors];
    }
}
