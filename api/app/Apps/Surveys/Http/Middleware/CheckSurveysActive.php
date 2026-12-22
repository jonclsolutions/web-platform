<?php
/**
 * @file CheckSurveysActive.php
 * @path app/Apps/Surveys/Http/Middleware/CheckSurveysActive.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description `surveys.active`: the public survey requests answer 503 (error_code
 *   SURVEYS_MAINTENANCE) while the public part is switched off in the administration.
 * @dependencies SurveySetting (cached 5 minutes, forgotten on every change).
 */

namespace App\Apps\Surveys\Http\Middleware;

use App\Apps\Surveys\Models\SurveySetting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class CheckSurveysActive
{
    /** @description Message of the 503 when the administration wrote none. */
    public const DEFAULT_MESSAGE = 'We apologize, the surveys are currently undergoing maintenance.';

    /**
     * @description Lets the request through only while the public part is on.
     * @param Request $request
     * @param Closure $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $settings = Cache::remember(SurveySetting::ACTIVE_CACHE_KEY, 300, fn () => SurveySetting::current());

        if (!$settings->is_surveys_active) {
            return response()->json(['message' => $settings->maintenance_message ?: self::DEFAULT_MESSAGE, 'error_code' => 'SURVEYS_MAINTENANCE'], 503);
        }

        return $next($request);
    }
}
