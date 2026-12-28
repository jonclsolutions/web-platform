<?php
/**
 * @file HelpdeskCookie.php
 * @path app/Apps/Helpdesk/Support/HelpdeskCookie.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Cookie of a session of the public page /helpdesk: HttpOnly, SameSite=Strict, Secure in
 *   production, only for the public routes of the Helpdesk (see AuthCookies).
 * @dependencies AuthCookies, HelpdeskSession.
 */

namespace App\Apps\Helpdesk\Support;

use App\Apps\Helpdesk\Models\HelpdeskSession;
use App\Support\Auth\AuthCookies;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

final class HelpdeskCookie
{
    public const NAME = 'jsw_helpdesk_session';

    /** @description Path of the public routes. */
    private const PATH = '/api/helpdesk/public';

    /**
     * @param Request $request Current request.
     * @param string $token Token of the session.
     * @return Cookie
     */
    public static function issue(Request $request, string $token): Cookie
    {
        return AuthCookies::credential(self::NAME, $token, HelpdeskSession::SESSION_MINUTES, $request->getBaseUrl() . self::PATH);
    }

    /**
     * @description Expired cookie - the browser deletes it.
     * @param Request $request Current request.
     * @return Cookie
     */
    public static function forget(Request $request): Cookie
    {
        return AuthCookies::credential(self::NAME, '', -5 * 365 * 24 * 60, $request->getBaseUrl() . self::PATH);
    }
}
