<?php
/**
 * @file CoreAppStatusController.php
 * @path app/Http/Controllers/Api/Core/CoreAppStatusController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Status overview of the applications (admin: core/apps) - read only. For every
 *   registered application the user may open (its tab permission; the sysadmin sees all):
 *   - availability: online / maintenance and the maintenance text (AppManifest::availability(),
 *     read fresh from the database, null = the application has no switch);
 *   - a light diagnosis from the application's own audit log: entries in the last 24 hours,
 *     errors in the last hour and in the last 24 hours, the last entry and the last error;
 *   - health: `error` (its data cannot be read), `offline` (maintenance), `warning` (an error
 *     in the last hour - an older one is only a number, so a fixed problem does not stay amber
 *     for a day), else `ok`.
 *   The state says what the application reports about itself (switch + log); it does not call
 *   the public pages (no request of the server to itself).
 * @note The log tables are indexed by the date and the event type (AuditLogSchema), the page
 *   polls this endpoint every 10 s.
 * @note Switching an application on / off stays with the application (web/settings,
 *   shop/settings, project-portal/maintenance - each with its own permission and password check).
 * @dependencies AppRegistry / AppManifest (availability, logModel, tabPermission), App\Models\User.
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Controller;
use App\Models\Core\AuditLog;
use App\Support\Apps\AppManifest;
use App\Support\Apps\AppRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class CoreAppStatusController extends Controller
{
    /** @description Window of the errors that make an application `warning` (minutes). */
    public const RECENT_ERROR_MINUTES = 60;

    /**
     * @description Status of the applications the user may open.
     * @param Request $request Signed-in user.
     * @return JsonResponse { data: [{ id, health, active, maintenance_message,
     *   diagnostics: { activity_24h, errors_1h, errors_24h, last_activity_at, last_error_at } | null,
     *   checked_at }] }
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $permissions = $user->roles()->where('role_name', 'sysadmin')->exists() ? null : ($user->permissions ?? []);

        $apps = array_filter(AppRegistry::apps(), fn (AppManifest $app) => $permissions === null || in_array($app->tabPermission(), $permissions, true));

        return $this->respond(array_values(array_map(fn (AppManifest $app) => $this->status($app), $apps)));
    }

    /**
     * @description Availability and diagnosis of one application; a failing read gives `error`
     *   (the reason only goes to the server log). Errors are all AuditLog::ERROR_EVENTS of its
     *   log - also its crashes (the application log writes them there since 2026-11-30).
     * @param AppManifest $app
     * @return array<string, mixed>
     */
    private function status(AppManifest $app): array
    {
        try {
            $availability = $app->availability();
            $log = $app->logModel();
            $since = now()->subDay();
            $activity = $log::query()->where('created_at', '>=', $since)->count();
            $errors = $log::query()->whereIn('event_type', AuditLog::ERROR_EVENTS)->where('created_at', '>=', $since)->count();
            $recentErrors = $errors === 0 ? 0 : $log::query()->whereIn('event_type', AuditLog::ERROR_EVENTS)
                ->where('created_at', '>=', now()->subMinutes(self::RECENT_ERROR_MINUTES))->count();
            $lastActivity = $log::query()->max('created_at');
            $lastError = $log::query()->whereIn('event_type', AuditLog::ERROR_EVENTS)->max('created_at');
        } catch (Throwable $e) {
            Log::warning('Application status check failed', ['app' => $app->id(), 'error' => $e->getMessage()]);

            return ['id' => $app->id(), 'health' => 'error', 'active' => null, 'maintenance_message' => null, 'diagnostics' => null, 'checked_at' => now()->toIso8601String()];
        }

        $active = $availability?->active;
        $health = match (true) {
            $active === false => 'offline',
            $recentErrors > 0 => 'warning',
            default => 'ok',
        };

        return [
            'id'                  => $app->id(),
            'health'              => $health,
            'active'              => $active,
            'maintenance_message' => $availability?->message,
            'diagnostics'         => [
                'activity_24h'     => $activity,
                'errors_1h'        => $recentErrors,
                'errors_24h'       => $errors,
                'last_activity_at' => $this->iso($lastActivity),
                'last_error_at'    => $this->iso($lastError),
            ],
            'checked_at'          => now()->toIso8601String(),
        ];
    }

    /**
     * @description ISO 8601 of a database timestamp (null stays null).
     * @param mixed $value
     * @return string|null
     */
    private function iso(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toIso8601String();
    }
}
