<?php
/**
 * @file ProjectPortalRealtimeController.php
 * @path app/Apps/ProjectPortal/Http/Controllers/ProjectPortalRealtimeController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Instant updates of the client portal (backlog B-02): the connection of the client
 *   session of the request (middleware project.session) and the authorization of its one channel.
 *   The browser sends both as BACKGROUND requests (ProjectSession::BACKGROUND_HEADER) - listening
 *   never extends the session of an unattended tab (VP-10).
 * @note Another channel is refused (403) and recorded as a security event; what a client
 *   receives is chosen by the server (PortalAudience - its project only, never an internal note).
 * @dependencies PortalAudience, RealtimeChannels, CoreSecurityEvent
 */

namespace App\Apps\ProjectPortal\Http\Controllers;

use App\Apps\ProjectPortal\Models\ProjectSession;
use App\Apps\ProjectPortal\Support\PortalAudience;
use App\Http\Controllers\Controller;
use App\Models\Core\CoreSecurityEvent;
use App\Support\Realtime\RealtimeChannels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProjectPortalRealtimeController extends Controller
{
    /**
     * @description GET projects/public/{token}/realtime - connection of this client session.
     * @param Request $request Request of a valid client session.
     * @return JsonResponse {data: {enabled, key, path, channel}}
     */
    public function config(Request $request): JsonResponse
    {
        return $this->respond(RealtimeChannels::clientConfig(self::channelOf($request)));
    }

    /**
     * @description POST projects/public/{token}/realtime/auth - authorization of the subscription
     *   to the channel of this client session.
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
                CoreSecurityEvent::contextFromRequest($request, ['scope' => PortalAudience::SCOPE]));

            return response()->json(['message' => 'This channel is not available.'], 403);
        }

        return $this->respond(RealtimeChannels::authorize((string) $validated['socket_id'], $own));
    }

    /**
     * @description Channel of the client session of the request.
     * @param Request $request Request after the middleware project.session.
     * @return string|null
     */
    private static function channelOf(Request $request): ?string
    {
        $session = $request->attributes->get('current_project_session');

        return $session instanceof ProjectSession ? PortalAudience::channelOf($session) : null;
    }
}
