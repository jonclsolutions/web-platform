<?php

/**
 * @file EnsureAppPage.php
 * @path app/Http/Middleware/EnsureAppPage.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Middleware `app.page:<application>,<page>`: the endpoints of an admin page the application has switched off (AppManifest::switchedOffPages())
 *   answer 404 to everybody, also the sysadmin. The frontend twin is appAccessGuard.
 * @dependencies AppRegistry
 */

namespace App\Http\Middleware;

use App\Support\Apps\AppRegistry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAppPage
{
    /**
     * @description Lets the request through only when the page is switched on.
     * @param Request $request Incoming request.
     * @param Closure $next Next handler.
     * @param string $app Application id.
     * @param string $page Path of the page below `/admin/<app>/`.
     * @return Response
     */
    public function handle(Request $request, Closure $next, string $app, string $page): Response
    {
        return in_array($page, AppRegistry::app($app)?->switchedOffPages() ?? [], true)
            ? response()->json(['message' => 'Not found.'], 404)
            : $next($request);
    }
}
