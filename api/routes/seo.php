<?php

/**
 * @file seo.php
 * @path routes/seo.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Routes for search engines and the bare domain, outside `/api` and without any
 *   middleware group (no session, no cookie; only the shared limit `public-read`): `/` (language of
 *   the visitor), `/robots.txt`, `/sitemap.xml`. Loaded by bootstrap/app.php (withRouting `then`); the proxy
 *   (deploy/docker/Caddyfile) forwards exactly these three paths to PHP.
 * @note Probe fallback (security monitoring "who tries what", issue #84): the proxy also forwards
 *   the paths bots and people try on any server (`*.php`, `/wp-*`, `/.env`, `/.git` …, matcher
 *   @probe of the Caddyfile). Every method of every other path outside `/api` ends here: recorded
 *   as `scan_probe` (+ RequestInspector), answered with a plain 404. `/api` keeps its own fallback
 *   (routes/api.php) - excluded by the path pattern. The internal door of the proxy
 *   (http://127.0.0.1:8080, bound to 127.0.0.1 inside its container - never reachable from
 *   outside) is answered the same but NOT recorded: the smoke test of every release
 *   (deploy/vps/deploy.sh) checks /wp-login.php there.
 * @dependencies PublicSeoController, CoreSecurityEvent, RequestInspector
 */

use App\Http\Controllers\Api\PublicSeoController;
use App\Models\Core\CoreSecurityEvent;
use App\Services\Security\RequestInspector;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The shared per-IP bucket of the public reads (see routes/api.php) - the sitemap reads the database.
Route::middleware('throttle:600,1,public-read')->group(function () {
    Route::get('/', [PublicSeoController::class, 'root']);
    Route::get('/robots.txt', [PublicSeoController::class, 'robots']);
    Route::get('/sitemap.xml', [PublicSeoController::class, 'sitemap']);
});

// Probe fallback - MUST stay last (see @note). `throttle` keeps it from being a load source, the
// events are aggregated per IP and 5 minutes (CoreSecurityEvent::record()).
Route::match(['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], '{probePath}', function (Request $request) {
    if ($request->getHttpHost() !== '127.0.0.1:8080') {
        CoreSecurityEvent::record('scan_probe', 'warning', $request->ip(), CoreSecurityEvent::contextFromRequest($request));
        RequestInspector::inspect($request);
    }

    return response('Not Found.', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
})->where('probePath', '(?!api(?:/|$)).*')->fallback()->middleware('throttle:30,1,scan-probe');
