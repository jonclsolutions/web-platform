<?php
/**
 * @file CoreSecuritySettingController.php
 * @path app/Http/Controllers/Api/Core/CoreSecuritySettingController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Management of security monitoring retention period (core_security_settings) -
 * singleton setting (one row).
 * @note Security monitoring audit SE-01 (2026-11-29): a SHORTER retention deletes records at the
 *   next nightly purge - so it needs the permission to delete them (`core-security-delete`, 403
 *   RETENTION_NEEDS_DELETE) and the password confirmed (scope `security-retention`), and
 *   `impact()` tells beforehand how many records it would delete. A longer retention only needs
 *   `core-security-update` (the route). Confirmed attacks are never purged (scopeExpired()).
 * @dependencies CoreSecuritySetting, CoreSecurityEvent (scopeExpired), RequiresPasswordConfirmation.
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\Core\CoreSecuritySetting\UpdateCoreSecuritySettingRequest;
use App\Models\Core\CoreLog;
use App\Models\Core\CoreSecurityEvent;
use App\Models\Core\CoreSecuritySetting;
use App\Traits\LogsActivity;
use App\Traits\RequiresPasswordConfirmation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class CoreSecuritySettingController extends Controller
{
    use LogsActivity, RequiresPasswordConfirmation;

    /** Permission to delete security records - also needed to shorten their retention. */
    private const DELETE_PERMISSION = 'core-security-delete';

    public function show(): JsonResponse
    {
        return $this->respond(CoreSecuritySetting::current()->only(['id', 'retention_days']));
    }

    /**
     * @description How many records a retention of `retention_days` would delete now, and how many
     *   confirmed attacks it keeps (nothing changes).
     * @param Request $request `retention_days` 7 - 365.
     * @return JsonResponse `{deleted_count, kept_attacks}`.
     */
    public function impact(Request $request): JsonResponse
    {
        $days = (int) $request->validate(['retention_days' => ['required', 'integer', 'min:7', 'max:365']])['retention_days'];

        return $this->respond([
            'deleted_count' => CoreSecurityEvent::expired(Carbon::now()->subDays($days))->count(),
            'kept_attacks'  => CoreSecurityEvent::where('status', 'confirmed_attack')->count(),
        ]);
    }

    public function update(UpdateCoreSecuritySettingRequest $request): JsonResponse
    {
        $setting = CoreSecuritySetting::current();
        $previousRetention = $setting->retention_days;
        $retention = (int) $request->validated()['retention_days'];

        // A shorter retention deletes records - only with the permission to delete them and the password.
        if ($retention < $previousRetention) {
            $actor = $request->user();
            $mayDelete = $actor->roles()->where('role_name', 'sysadmin')->exists()
                || in_array(self::DELETE_PERMISSION, (array) $actor->permissions, true);
            if (!$mayDelete) {
                $this->logAction($request, CoreLog::class, 'security_retention_denied', 'Core', "Denied shortening of the security monitoring retention from {$previousRetention} to {$retention} days (no delete permission).", $setting->id, 'CoreSecuritySetting');

                return response()->json([
                    'message' => 'A shorter retention deletes security records - it needs the permission to delete them.',
                    'error_code' => 'RETENTION_NEEDS_DELETE',
                ], 403);
            }
            if ($refusal = $this->requirePasswordConfirmation($request, 'security-retention')) {
                return $refusal;
            }
        }

        $setting->update(['retention_days' => $retention]);

        $this->logAction(
            $request,
            CoreLog::class,
            'security_retention_updated',
            'Core',
            "Security monitoring retention period changed from {$previousRetention} to {$setting->retention_days} days.",
            $setting->id,
            'CoreSecuritySetting'
        );

        // Wrapper {data: ...} - DataHandler.put() unwraps it on the frontend.
        return $this->respond($setting->only(['id', 'retention_days']));
    }
}
