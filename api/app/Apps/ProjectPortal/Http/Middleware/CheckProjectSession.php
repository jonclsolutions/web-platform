<?php
/**
 * @file CheckProjectSession.php
 * @path app/Apps/ProjectPortal/Http/Middleware/CheckProjectSession.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Customer-portal session guard - COMPLETELY SEPARATE from Sanctum/
 * CheckPermission (staff auth). Applied to every authenticated public project route
 * (`projects/public/{token}/...`). Two independent checks happen on EVERY request,
 * not just at login:
 * 1) The project (resolved from the PERMANENT `access_token` route param) must still
 *    be `visibility = 'public'` and not soft-deleted - flipping a live project to
 *    'private' therefore locks out an ALREADY-LOGGED-IN customer immediately, on
 *    their very next request, without needing to hunt down and delete their session
 *    row separately. This is the direct fix for consultation note 4.
 * 2) The session cookie (the 24h-sliding SESSION, distinct from the permanent URL
 *    token) must resolve to a non-expired `project_portal_project_sessions` row belonging to
 *    THIS SAME project - a session issued for project A can never be replayed
 *    against project B's routes, even if somehow guessed (IDOR guard).
 *
 * 3) The session belongs to a client account (ProjectAccount) of the project - removing the
 *    account (or resetting its password) deletes its sessions, so the client is signed out at once.
 *
 * On success, the resolved project, session and account are attached to the request via
 * `$request->attributes` so controllers never need to re-resolve/re-validate them,
 * and the session's expiry is SLID FORWARD (not just checked) - see
 * ProjectSession::slideExpiry(), the concrete implementation of consultation
 * note 1's "24h of inactivity, not a hard wall-clock timer from login". The cookie is re-issued
 * with every answer, so it slides together with the session - except the automatic refreshes of
 * an open page (header ProjectSession::BACKGROUND_HEADER): they neither extend the session nor
 * re-issue the cookie, so an unattended tab signs out after 24 h (VP-10).
 *
 * @security The session token is accepted ONLY from the HttpOnly / Secure / SameSite=Strict cookie
 *   of PortalCookie (never a header, query or body value): JavaScript cannot read it (no theft by
 *   XSS), and another site cannot make the browser send it (no CSRF). An invalid session deletes
 *   the cookie.
 */

namespace App\Apps\ProjectPortal\Http\Middleware;

use App\Models\Core\CoreSecurityEvent;
use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Models\ProjectSession;
use App\Apps\ProjectPortal\Support\PortalCookie;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckProjectSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->route('token');

        $project = Project::where('access_token', $token)->first();

        if (!$project || $project->visibility !== 'public') {
            // Same answer for "does not exist" and "is private", so a link to a private project
            // cannot be told apart from an invalid one.
            CoreSecurityEvent::record(
                'project_session_invalid',
                'info',
                $request->ip(),
                CoreSecurityEvent::contextFromRequest($request, ['reason' => 'project_unavailable'])
            );

            return response()->json(['message' => 'The project was not found or is not available.'], 404);
        }

        $plainSession = (string) $request->cookie(PortalCookie::NAME);
        if ($plainSession === '') {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        $session = ProjectSession::findValidByPlaintextToken($plainSession);

        $account = $session?->account;
        if (!$session || (int) $session->project_id !== (int) $project->id
            || !$account || (int) $account->project_id !== (int) $project->id) {
            CoreSecurityEvent::record(
                'project_session_invalid',
                'warning',
                $request->ip(),
                CoreSecurityEvent::contextFromRequest($request, ['reason' => 'session_mismatch_or_expired', 'project_id' => $project->id])
            );

            return response()->json(['message' => 'The session has expired or is invalid. Please log in again.'], 401)
                ->withCookie(PortalCookie::forget($request, $token));
        }

        // Only what the client does extends the session - not the automatic refreshes (VP-10).
        $background = $request->headers->get(ProjectSession::BACKGROUND_HEADER) === '1';
        if (!$background) {
            $session->slideExpiry();
        }

        $request->attributes->set('current_project', $project);
        $request->attributes->set('current_project_session', $session);
        $request->attributes->set('current_project_account', $account);

        $response = $next($request);

        // Slide the cookie with the session - unless the action replaced it (logout) or it was an
        // automatic refresh (the cookie keeps the expiry of the session).
        $replaced = $request->attributes->get('project_session_cookie');
        if ($replaced !== null || !$background) {
            $response->headers->setCookie($replaced ?? PortalCookie::issue($request, $token, $plainSession));
        }

        return $response;
    }
}
