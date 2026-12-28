<?php
/**
 * @file CheckHelpdeskSession.php
 * @path app/Apps/Helpdesk/Http/Middleware/CheckHelpdeskSession.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Routes of the public page that need an entry (HelpdeskSession): the cookie must be of
 *   a valid session that still leads somewhere (HelpdeskSession::isAlive()), checked on every request. The controller reads
 *   `helpdesk_session` and `helpdesk_projects` of the request.
 * @security The token is taken only from the HttpOnly cookie.
 * @dependencies HelpdeskSession, HelpdeskCookie.
 */

namespace App\Apps\Helpdesk\Http\Middleware;

use App\Apps\Helpdesk\Models\HelpdeskSession;
use App\Apps\Helpdesk\Support\HelpdeskCookie;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckHelpdeskSession
{
    /**
     * @param Request $request
     * @param Closure $next
     * @return Response 401 without a valid entry (an invalid cookie is deleted).
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->cookie(HelpdeskCookie::NAME);
        $session = is_string($token) ? HelpdeskSession::ofToken($token) : null;
        if ($session === null || !$session->isAlive()) {
            $answer = response()->json(['message' => 'Authentication required.'], 401);

            return $token === null ? $answer : $answer->withCookie(HelpdeskCookie::forget($request));
        }
        $request->attributes->set('helpdesk_session', $session);
        $request->attributes->set('helpdesk_projects', $session->projects());

        return $next($request);
    }
}
