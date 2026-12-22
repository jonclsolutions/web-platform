<?php
/**
 * @file SurveyMaintenanceController.php
 * @path app/Apps/Surveys/Http/Controllers/SurveyMaintenanceController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The maintenance switch of the public survey pages: the public status (always answers
 *   - the maintenance page asks it), and the switch of the administration (the password of the
 *   account confirms it; every change and every refused attempt is logged).
 * @dependencies SurveySetting, SurveyLog, PasswordGuard, LogsActivity.
 */

namespace App\Apps\Surveys\Http\Controllers;

use App\Apps\Surveys\Models\SurveyLog;
use App\Apps\Surveys\Models\SurveySetting;
use App\Http\Controllers\Controller;
use App\Support\Auth\PasswordGuard;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class SurveyMaintenanceController extends Controller
{
    use LogsActivity;

    /**
     * @description The status of the public pages (no sign-in).
     * @return JsonResponse { is_surveys_active, maintenance_message (null = the default text of the
     *   page), show_footer_copyright }
     */
    public function publicStatus(): JsonResponse
    {
        $settings = Cache::remember(SurveySetting::ACTIVE_CACHE_KEY, 300, fn () => SurveySetting::current());

        return $this->respond([
            'is_surveys_active' => (bool) $settings->is_surveys_active,
            'maintenance_message' => $settings->is_surveys_active ? null : ($settings->maintenance_message ?: null),
            'show_footer_copyright' => $settings->show_footer_copyright !== false,
        ]);
    }

    /** @description The switch for the administration. */
    public function show(): JsonResponse
    {
        $settings = SurveySetting::current();

        return $this->respond(['is_surveys_active' => (bool) $settings->is_surveys_active, 'maintenance_message' => $settings->maintenance_message]);
    }

    /**
     * @description Switches the public pages on / off (password of the account required).
     * @param Request $request { confirm_password, is_surveys_active?, maintenance_message? }
     * @return JsonResponse The switch; 403 for a wrong password.
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirm_password' => 'required|string',
            'is_surveys_active' => 'sometimes|boolean',
            'maintenance_message' => 'sometimes|nullable|string|max:500',
        ]);
        $auth = $request->user();
        if ($locked = PasswordGuard::lockout($auth)) {
            return $locked;
        }
        if (!PasswordGuard::verify($request, $auth, $validated['confirm_password'], 'surveys-maintenance')) {
            $this->logAction($request, SurveyLog::class, 'unauthorized_maintenance_toggle_attempt', 'SurveySetting',
                "⚠️ UNAUTHORIZED attempt to toggle the maintenance of the surveys by {$auth->user_email}. Incorrect password provided.",
                null, 'SurveySetting');

            return response()->json(['message' => 'Invalid confirmation password.'], 403);
        }

        $settings = SurveySetting::current();
        $settings->fill(array_intersect_key($validated, array_flip(['is_surveys_active', 'maintenance_message'])));
        $settings->save();
        Cache::forget(SurveySetting::ACTIVE_CACHE_KEY);
        if (array_key_exists('is_surveys_active', $validated)) {
            $statusText = $validated['is_surveys_active'] ? 'ENABLED (Operational)' : 'DISABLED (Maintenance)';
            $this->logAction($request, SurveyLog::class, 'maintenance_status_changed', 'SurveySetting',
                "User {$auth->user_email} changed the status of the public surveys - {$statusText}.", $settings->id, 'SurveySetting');
        }

        return $this->show();
    }
}
