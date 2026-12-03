<?php
/**
 * @file DetectProbing.php
 * @path app/Http/Middleware/DetectProbing.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Hands every API request to RequestInspector before its route runs (issue #84):
 *   scanning tools, malformed requests and attack patterns become security events. Only records
 *   - it never refuses or changes the request (the validation of the route answers as before).
 * @note Prepended to the `api` group (bootstrap/app.php), so it sees the request first - also one
 *   refused later (array query, 401, 403, 404 of the fallback).
 * @dependencies RequestInspector
 */

namespace App\Http\Middleware;

use App\Services\Security\RequestInspector;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DetectProbing
{
    /**
     * @description Inspects the request, then passes it on unchanged.
     * @param Request $request Incoming request.
     * @param Closure $next Next middleware.
     * @return Response The answer of the route.
     */
    public function handle(Request $request, Closure $next): Response
    {
        RequestInspector::inspect($request);

        return $next($request);
    }
}
