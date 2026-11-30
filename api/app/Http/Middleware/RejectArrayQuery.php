<?php
/**
 * @file RejectArrayQuery.php
 * @path app/Http/Middleware/RejectArrayQuery.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Every parameter of the query string of an API request must be a plain value:
 *   `?search[]=x` or `?sort_by[a]=b` is answered 422 before any controller runs. The API never
 *   takes a list in the query (lists - ids, attachments - travel in the body, filters as comma
 *   separated text), but the controllers read the query as text, so an array ended in a 500
 *   ("Array to string conversion") in about 35 places - lists of the admin, the manual, the logs
 *   and the public e-shop (security audit 2026-11-30, R-01). The body is not touched: its arrays
 *   are checked by the validation of each request.
 * @note Appended to the `api` middleware group (bootstrap/app.php), so it runs for the public
 *   and the signed-in routes alike; the SEO routes (`/`, robots.txt, sitemap.xml) are outside it.
 * @dependencies none
 */

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RejectArrayQuery
{
    /** @description Most invalid parameter names listed in the answer. */
    private const MAX_LISTED = 10;

    /**
     * @description Refuses a request with an array in its query string.
     * @param Request $request Incoming request.
     * @param Closure $next Next middleware.
     * @return Response 422 with the offending parameter names, otherwise the answer of the route.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $invalid = [];
        foreach ($request->query->all() as $key => $value) {
            if (is_array($value)) {
                $invalid[(string) $key] = ['The parameter must be a single value.'];
                if (count($invalid) >= self::MAX_LISTED) {
                    break;
                }
            }
        }

        if ($invalid !== []) {
            return response()->json([
                'message' => 'Query parameters must be single values.',
                'errors'  => $invalid,
            ], 422);
        }

        return $next($request);
    }
}
