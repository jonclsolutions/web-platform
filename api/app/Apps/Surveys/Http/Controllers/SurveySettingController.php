<?php
/**
 * @file SurveySettingController.php
 * @path app/Apps/Surveys/Http/Controllers/SurveySettingController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Settings of the public survey pages: the copyright line of their footer (the switch
 *   of Texty dotazníků; logged when it changed).
 * @dependencies SurveySetting, SurveyLog, LogsActivity.
 */

namespace App\Apps\Surveys\Http\Controllers;

use App\Apps\Surveys\Models\SurveyLog;
use App\Apps\Surveys\Models\SurveySetting;
use App\Http\Controllers\Controller;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class SurveySettingController extends Controller
{
    use LogsActivity;

    /** @description Whether the copyright line of the footer is shown. */
    public function showFooter(): JsonResponse
    {
        return $this->respond(['show_footer_copyright' => (bool) SurveySetting::current()->show_footer_copyright]);
    }

    /**
     * @description Shows or hides the copyright line of the public footer (all languages).
     * @param Request $request { show_footer_copyright: bool }
     * @return JsonResponse { show_footer_copyright: bool }
     */
    public function updateFooter(Request $request): JsonResponse
    {
        $validated = $request->validate(['show_footer_copyright' => 'required|boolean']);
        $settings = SurveySetting::current();
        $settings->show_footer_copyright = (bool) $validated['show_footer_copyright'];
        if ($settings->isDirty('show_footer_copyright')) {
            $settings->save();
            Cache::forget(SurveySetting::ACTIVE_CACHE_KEY);
            $state = $settings->show_footer_copyright ? 'shown' : 'hidden';
            $this->logAction($request, SurveyLog::class, 'footer_updated', 'SurveySetting', "Footer copyright line {$state}.", $settings->id, 'SurveySetting');
        }

        return $this->respond(['show_footer_copyright' => (bool) $settings->show_footer_copyright]);
    }
}
