<?php
/**
 * @file WebPublicController.php
 * @path app/Apps/Web/Http/Controllers/WebPublicController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Public (unauthenticated) status endpoint used by `webMaintenanceGuard` on
 * the frontend to decide whether to redirect visitors to the web maintenance page, and by the
 * maintenance page itself for the text written by the admin when switching the web off (null =
 * the page shows its own translated text). Mirror of ShopPublicController::getStatus().
 */

namespace App\Apps\Web\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Apps\Web\Models\WebSiteSetting;
use App\Support\Apps\AppRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class WebPublicController extends Controller
{
    /**
     * @description Returns the current public-web active/maintenance status.
     * @return JsonResponse
     */
    public function getStatus(): JsonResponse
    {
        $settings = Cache::remember('site_setting_active_web', 300, function () {
            return WebSiteSetting::firstOrCreate(
                ['id' => 1],
                ['is_web_active' => true, 'web_maintenance_message' => null]
            );
        });

        return $this->respond([
            'is_web_active' => (bool) $settings->is_web_active,
            // text of the maintenance page (only while switched off; null = its translated text)
            'maintenance_message' => $settings->is_web_active ? null : ($settings->web_maintenance_message ?: null),
            // the footer shows the copyright line (texts page of the admin)
            'show_footer_copyright' => (bool) ($settings->show_footer_copyright ?? true),
            // links of the applications in the footer (only of those running here)
            'support_links' => AppRegistry::supportLinks(),
        ]);
    }
}
