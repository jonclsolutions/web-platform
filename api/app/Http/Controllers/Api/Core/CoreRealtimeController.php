<?php
/**
 * @file CoreRealtimeController.php
 * @path app/Http/Controllers/Api/Core/CoreRealtimeController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Instant updates of the administration (backlog B-02): what the browser needs to
 *   connect to the realtime server, and the authorization of its one channel - the channel of
 *   the session of the request (refresh token family carried by the access token, UserSessions).
 *   No permission: every signed-in admin listens to its own session; WHAT it receives is chosen
 *   by the server with the rules of the API (AdminAudience).
 * @note A session without a family (an access token of an older version) gets `enabled: false`
 *   and keeps the polling; a request for another channel is refused (403) and recorded as a
 *   security event.
 * @dependencies RealtimeChannels, UserSessions, CoreSecurityEvent
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Controller;
use App\Models\Core\CoreSecurityEvent;
use App\Support\Auth\UserSessions;
use App\Support\Realtime\RealtimeChannels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class CoreRealtimeController extends Controller
{
    /**
     * @description GET /api/realtime - connection of this session.
     * @param Request $request Signed-in admin.
     * @return JsonResponse {data: {enabled, key, path, channel}}
     */
    public function config(Request $request): JsonResponse
    {
        return $this->respond(RealtimeChannels::clientConfig(self::channelOf($request)));
    }

    /**
     * @description POST /api/realtime/auth - authorization of the subscription to the channel of
     *   this session (Pusher protocol; the browser sends socket_id and channel_name).
     * @param Request $request socket_id, channel_name.
     * @return JsonResponse {data: {auth}} | 403 another channel / realtime off | 422 malformed
     */
    public function auth(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'socket_id' => ['required', 'string', 'max:50', 'regex:' . RealtimeChannels::SOCKET_ID_PATTERN],
            'channel_name' => ['required', 'string', 'max:100'],
        ]);
        $own = config('realtime.enabled') ? self::channelOf($request) : null;
        if ($own === null || !hash_equals($own, (string) $validated['channel_name'])) {
            CoreSecurityEvent::record('realtime_channel_denied', 'warning', $request->ip(),
                CoreSecurityEvent::contextFromRequest($request, ['scope' => RealtimeChannels::ADMIN]));

            return response()->json(['message' => 'This channel is not available.'], 403);
        }

        return $this->respond(RealtimeChannels::authorize((string) $validated['socket_id'], $own));
    }

    /**
     * @description Channel of the session of the request.
     * @param Request $request Request authenticated by an access token.
     * @return string|null Null when the token carries no session family.
     */
    public static function channelOf(Request $request): ?string
    {
        $family = self::familyOf($request);

        return $family === null ? null : RealtimeChannels::forSession(RealtimeChannels::ADMIN, $family);
    }

    /**
     * @description Session (refresh token family) of the request - carried by the name of the
     *   access token (UserSessions::accessTokenName()).
     * @param Request $request Request authenticated by an access token.
     * @return string|null Null for a token without a family (older login, transient token).
     */
    public static function familyOf(Request $request): ?string
    {
        $token = $request->user()?->currentAccessToken();
        $name = $token instanceof PersonalAccessToken ? (string) $token->name : '';
        $family = str_starts_with($name, UserSessions::ACCESS_TOKEN_PREFIX) ? substr($name, strlen(UserSessions::ACCESS_TOKEN_PREFIX)) : '';

        return $family === '' ? null : $family;
    }
}
