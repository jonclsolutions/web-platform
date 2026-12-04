<?php
/**
 * @file AuthorizesRealtimeChannel.php
 * @path app/Traits/AuthorizesRealtimeChannel.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The two endpoints every scope of the instant updates needs (backlog B-02, audit
 *   R-17): the connection data of the browser and the authorization of its ONE channel. The
 *   controller of a scope (administration, client portal, a future public scope of an
 *   application) only says which channel belongs to the session of the request - the rules
 *   (only the own channel, 403 + security event otherwise, off when REALTIME_ENABLED is false)
 *   live here once.
 * @usage
 *   class ShopRealtimeController extends Controller {
 *       use AuthorizesRealtimeChannel;
 *       public function config(Request $r) { return $this->realtimeConfig($this->channelOf($r)); }
 *       public function auth(Request $r) { return $this->realtimeAuthorize($r, $this->channelOf($r), 'shop'); }
 *   }
 * @dependencies RealtimeChannels, CoreSecurityEvent, RespondsWithData (respond() of the Controller)
 */

namespace App\Traits;

use App\Models\Core\CoreSecurityEvent;
use App\Support\Realtime\RealtimeChannels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait AuthorizesRealtimeChannel
{
    /**
     * @description Connection data of the browser: `{enabled, key, path, channel}` - all null /
     *   false when realtime is off or the session has no channel (the page keeps its polling).
     * @param string|null $channel Channel of the session of the request.
     * @return JsonResponse
     */
    protected function realtimeConfig(?string $channel): JsonResponse
    {
        return $this->respond(RealtimeChannels::clientConfig($channel));
    }

    /**
     * @description Authorizes the subscription of a socket to the channel of the session (Pusher
     *   private channel). Any other channel - or realtime off - is refused with 403 and recorded
     *   as the security event `realtime_channel_denied` (context: the scope).
     * @param Request $request Body: socket_id ("123.456"), channel_name.
     * @param string|null $own Channel of the session of the request (null = none).
     * @param string $scope Scope of the channel (admin, portal …) - context of the event.
     * @return JsonResponse `{auth}` or 403.
     */
    protected function realtimeAuthorize(Request $request, ?string $own, string $scope): JsonResponse
    {
        $validated = $request->validate([
            'socket_id' => ['required', 'string', 'max:50', 'regex:' . RealtimeChannels::SOCKET_ID_PATTERN],
            'channel_name' => ['required', 'string', 'max:100'],
        ]);
        $own = config('realtime.enabled') ? $own : null;
        if ($own === null || !hash_equals($own, (string) $validated['channel_name'])) {
            CoreSecurityEvent::record('realtime_channel_denied', 'warning', $request->ip(),
                CoreSecurityEvent::contextFromRequest($request, ['scope' => $scope]));

            return response()->json(['message' => 'This channel is not available.'], 403);
        }

        return $this->respond(RealtimeChannels::authorize((string) $validated['socket_id'], $own));
    }
}
