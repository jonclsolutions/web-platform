<?php
/**
 * @file EnsureCorePage.php
 * @path app/Http/Middleware/EnsureCorePage.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Route middleware `core.page:<page>`: the endpoints of an optional core page answer
 *   404 when the page is switched off in the repository (config/core_pages.php) - for everybody,
 *   also the sysadmin. The frontend twin is `corePageGuard` (admin routes).
 * @dependencies CorePages
 */

namespace App\Http\Middleware;

use App\Support\CorePages;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCorePage
{
    /**
     * @description Lets the request through only when the page is switched on.
     * @param Request $request Incoming request.
     * @param Closure $next Next handler.
     * @param string $page Page (CorePages constants).
     * @return Response
     */
    public function handle(Request $request, Closure $next, string $page): Response
    {
        return CorePages::enabled($page) ? $next($request) : response()->json(['message' => 'Not found.'], 404);
    }
}
