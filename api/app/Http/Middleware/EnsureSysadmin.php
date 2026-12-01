<?php
/**
 * @file EnsureSysadmin.php
 * @path app/Http/Middleware/EnsureSysadmin.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Route middleware `sysadmin`: the request passes ONLY for an account with the
 *   'sysadmin' role - no permission key, no "all permissions" role and no own-account exception
 *   lets anybody else in. For the critical parts of the installation (Core → Stav systému, the
 *   application JS Servery and its actions), where the permission system must not be able to
 *   grant access by mistake. The frontend twin is `sysadminGuard` (admin routes) and
 *   `AdminNavItem.sysadminOnly` (menu).
 * @note A refusal answers like a missing permission (403 'Insufficient permissions.') and records
 *   the security event `permission_denied` (warning, context `required_permission: sysadmin`) - an
 *   account probing a sysadmin endpoint shows up in the security monitoring. Without a signed-in
 *   account (the route is normally inside `auth:sanctum`, defence in depth): 401 and the event
 *   `unauthenticated_access_attempt` (info), as CheckPermission does.
 * @note A blocked account is refused too (defence in depth - a sysadmin account can never be
 *   blocked, UserController::NEVER_BLOCK_ROLE_NAMES, and blocking revokes the tokens).
 * @dependencies AccountAuthority (role check), CoreSecurityEvent.
 */

namespace App\Http\Middleware;

use App\Models\Core\CoreSecurityEvent;
use App\Support\Auth\AccountAuthority;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSysadmin
{
    /** @description Value of `required_permission` in the context of a refusal. */
    public const REQUIRED = 'sysadmin';

    /**
     * @description Lets a sysadmin through and refuses everybody else (see the class description).
     * @param Request $request Incoming request.
     * @param Closure $next Next handler.
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            CoreSecurityEvent::record(
                'unauthenticated_access_attempt',
                'info',
                $request->ip(),
                CoreSecurityEvent::contextFromRequest($request, ['required_permission' => self::REQUIRED])
            );

            return response()->json(['message' => 'Not logged in.'], 401);
        }

        if (!$user->is_blocked && AccountAuthority::isSysadmin($user)) {
            return $next($request);
        }

        CoreSecurityEvent::record(
            'permission_denied',
            'warning',
            $request->ip(),
            CoreSecurityEvent::contextFromRequest($request, ['required_permission' => self::REQUIRED])
        );

        return response()->json(['message' => 'Insufficient permissions.'], 403);
    }
}
