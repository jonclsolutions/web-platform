<?php
/**
 * @file CoreRetentionSettingController.php
 * @path app/Http/Controllers/Api/Core/CoreRetentionSettingController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Retention periods of the personal data (core_retention_settings, GDPR storage
 * limitation) - list, change, and an immediate run of the purge that otherwise runs daily
 * (`retention:purge`, RetentionPurgeService).
 * @security Every change and every manual run is written to the core log (who, what) - counts
 * only, no personal data.
 * @security The audit logs (2026-11-30, LG-01): a shorter period deletes the history of the
 *   changes - it needs the permission `core-logs-delete` (or a sysadmin) and the password (scope
 *   `audit-retention`); the admin first shows how many rows go (impact). A manual run deletes at
 *   once - it needs the password (scope `retention-purge`).
 * @dependencies RetentionPurgeService, CoreRetentionSetting, LogsActivity,
 *   RequiresPasswordConfirmation.
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\Core\CoreRetentionSetting\UpdateCoreRetentionSettingRequest;
use App\Models\Core\CoreLog;
use App\Models\Core\CoreRetentionSetting;
use App\Services\Retention\RetentionPurgeService;
use App\Traits\LogsActivity;
use App\Traits\RequiresPasswordConfirmation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class CoreRetentionSettingController extends Controller
{
    use LogsActivity, RequiresPasswordConfirmation;

    /** @description Permission to shorten the retention of the audit logs (it deletes their history). */
    public const LOGS_DELETE_PERMISSION = 'core-logs-delete';

    /**
     * @description Every retention setting in the admin order.
     * @return JsonResponse { data: CoreRetentionSetting[] }
     */
    public function index(): JsonResponse
    {
        return $this->respond(CoreRetentionSetting::allInOrder());
    }

    /**
     * @description Stores the changed periods and logs every change.
     * @param UpdateCoreRetentionSettingRequest $request { settings: [{data_key, retention_days}] }.
     * @return JsonResponse { data: CoreRetentionSetting[] }
     */
    public function update(UpdateCoreRetentionSettingRequest $request): JsonResponse
    {
        $rows = collect(CoreRetentionSetting::allInOrder())->keyBy('data_key');

        // A shorter period of the audit logs deletes the history of the changes (LG-01).
        foreach ($request->validated('settings') as $item) {
            if ($item['data_key'] !== RetentionPurgeService::AUDIT_LOGS) {
                continue;
            }
            $previous = $rows[$item['data_key']]->retention_days;
            if ($previous !== null && (int) $item['retention_days'] < $previous) {
                if (!$this->mayDeleteLogs($request)) {
                    $this->logAction($request, CoreLog::class, 'retention_denied', 'Core', "Denied shortening of the audit log retention from {$previous} to {$item['retention_days']} days (no permission to delete the logs).", $rows[$item['data_key']]->id, 'CoreRetentionSetting');

                    return response()->json([
                        'message' => 'A shorter retention deletes the audit logs - it needs the permission to delete them.',
                        'error_code' => 'RETENTION_NEEDS_LOG_DELETE',
                    ], 403);
                }
                if ($refusal = $this->requirePasswordConfirmation($request, 'audit-retention')) {
                    return $refusal;
                }
            }
        }

        foreach ($request->validated('settings') as $item) {
            $setting = $rows[$item['data_key']];
            $previous = $setting->retention_days;
            $setting->update(['retention_days' => $item['retention_days']]);

            if ($previous !== $setting->retention_days) {
                $this->logAction(
                    $request, CoreLog::class, 'retention_updated', 'Core',
                    sprintf('Retention of %s changed from %s to %s days.', $setting->data_key, $previous ?? 'off', $setting->retention_days ?? 'off'),
                    $setting->id, 'CoreRetentionSetting'
                );
            }
        }

        return $this->respond(CoreRetentionSetting::allInOrder());
    }

    /**
     * @description Runs the retention purge at once (the same as the daily command).
     * @param Request $request Admin request.
     * @param RetentionPurgeService $service The purge.
     * @return JsonResponse { data: { deleted: {key: count|null}, failed: string[],
     *   settings: CoreRetentionSetting[] } } - `failed` = kinds of data whose purge failed (details
     *   in the application log).
     */
    public function purge(Request $request, RetentionPurgeService $service): JsonResponse
    {
        // Deletes at once (also the audit logs past their period) - confirmed by the password.
        if ($refusal = $this->requirePasswordConfirmation($request, 'retention-purge')) {
            return $refusal;
        }
        $deleted = $service->purgeAll();
        $failed = $service->failedKeys();

        $this->logAction(
            $request, CoreLog::class, 'retention_purge', 'Core',
            'Retention purge run by hand: ' . json_encode($deleted) . ($failed === [] ? '' : ' - failed: ' . implode(', ', $failed)),
            null, 'CoreRetentionSetting'
        );

        return $this->respond(['deleted' => $deleted, 'failed' => $failed, 'settings' => CoreRetentionSetting::allInOrder()]);
    }

    /**
     * @description How many rows of the audit logs (core + applications) a period would delete now
     *   - the admin shows it before a shorter period is saved or the purge is run. Nothing changes.
     * @param Request $request `retention_days` (optional; default the stored period).
     * @return JsonResponse { data: { retention_days, deleted_count } }
     */
    public function impact(Request $request, RetentionPurgeService $service): JsonResponse
    {
        $stored = collect(CoreRetentionSetting::allInOrder())->firstWhere('data_key', RetentionPurgeService::AUDIT_LOGS)?->retention_days;
        $days = $request->filled('retention_days')
            ? max(CoreRetentionSetting::AUDIT_LOGS_MIN_DAYS, min((int) $request->input('retention_days'), CoreRetentionSetting::MAX_DAYS))
            : $stored;

        return $this->respond([
            'retention_days' => $days,
            'deleted_count'  => $days === null ? 0 : $service->countAuditLogs(Carbon::now()->subDays($days)),
        ]);
    }

    /**
     * @description Whether the actor may delete the audit logs (sysadmin or `core-logs-delete`).
     * @param Request $request
     * @return bool
     */
    private function mayDeleteLogs(Request $request): bool
    {
        $actor = $request->user();

        return $actor->roles()->where('role_name', 'sysadmin')->exists()
            || in_array(self::LOGS_DELETE_PERMISSION, (array) $actor->permissions, true);
    }
}
