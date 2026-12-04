<?php
/**
 * @file Realtime.php
 * @path app/Support/Realtime/Realtime.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Entry point of the instant updates (backlog B-02, plan
 *   claude/websocket-realtime-plan-2026-12): `Realtime::signal($type, $ids, $audience)` tells the
 *   sessions of the audience that something changed; the types of the core are CORE_TYPES, an
 *   application registers its own in AppManifest::realtimeSignals() (removed application = its
 *   types and signals are gone, the core does not depend on it).
 * @usage
 *   Realtime::signal('portal.thread.message', ['project' => 3, 'thread' => 12], AdminAudience::permission(...));
 *   $fake = Realtime::fake(); …; $fake->assertSent('core.apps.changed');
 * @dependencies RealtimeHub, RealtimeFake, AppRegistry
 */

namespace App\Support\Realtime;

use App\Support\Apps\AppRegistry;
use Illuminate\Support\Facades\Cache;

final class Realtime
{
    /**
     * @description Signal types of the core.
     * - core.notifications.changed {}: a number of the menu may have changed - load the counts.
     * - core.notifications.seen {}: the account opened a page of a kind in another tab / device.
     * - core.apps.changed {}: the state of an application changed (maintenance, on / off).
     * - auth.session.ended {}: this session was ended (password, e-mail, block, admin) - sign out.
     * - auth.permissions.changed {}: the permissions of the account changed - reload them.
     */
    public const CORE_TYPES = [
        'core.notifications.changed',
        'core.notifications.seen',
        'core.apps.changed',
        'auth.session.ended',
        'auth.permissions.changed',
    ];

    /**
     * @description Queues a signal (see RealtimeHub::signal()).
     * @param string $type Registered type.
     * @param array<string, int> $ids Ids of the changed records.
     * @param Audience $audience Receiving sessions.
     * @return void
     */
    public static function signal(string $type, array $ids, Audience $audience): void
    {
        app(RealtimeHub::class)->signal($type, $ids, $audience);
    }

    /**
     * @description Queues a signal whose audience is resolved once when the request / job is over
     *   (see RealtimeHub::signalDeferred()) - for signals many saved records repeat.
     * @param string $key Identity (the same key = one signal per request).
     * @param string $type Registered type.
     * @param array<string, int> $ids Ids of the changed records.
     * @param \Closure(): Audience $audience Makes the receiving sessions.
     * @return void
     */
    public static function signalDeferred(string $key, string $type, array $ids, \Closure $audience): void
    {
        app(RealtimeHub::class)->signalDeferred($key, $type, $ids, $audience);
    }

    /**
     * @description Queues a signal at most once per a number of seconds (over all requests) - for
     *   frequent sources (e.g. security events of a scan) whose receivers only reload a number.
     *   The first change of a window signals at once; later changes of the same window signal
     *   once more when it ends (a delayed queued job - audit R-05), so the last change is never
     *   left to the slow polling.
     * @param string $key Name of the window (a fixed name of the code).
     * @param int $seconds Length of the window.
     * @param string $type Registered type.
     * @param array<string, int> $ids Ids of the changed records.
     * @param \Closure(): Audience $audience Receiving sessions (resolved only when sent; it must
     *   be serializable - no objects of the request in its `use`).
     * @return void
     */
    public static function signalAtMostEvery(string $key, int $seconds, string $type, array $ids, \Closure $audience): void
    {
        if (!config('realtime.enabled')) {
            return;
        }
        try {
            $first = Cache::add('realtime:window:' . $key, 1, $seconds);
        } catch (\Throwable) {
            $first = true;
        }
        if ($first) {
            self::signal($type, $ids, $audience());

            return;
        }
        try {
            $trailing = Cache::add('realtime:trailing:' . $key, 1, $seconds);
        } catch (\Throwable) {
            $trailing = false;
        }
        if ($trailing) {
            dispatch(static function () use ($type, $ids, $audience): void {
                Realtime::signal($type, $ids, $audience());
            })->delay(now()->addSeconds($seconds));
        }
    }

    /**
     * @description Types of the core and of the switched-on applications.
     * @return array<int, string>
     */
    public static function knownTypes(): array
    {
        $types = self::CORE_TYPES;
        foreach (AppRegistry::apps() as $app) {
            array_push($types, ...$app->realtimeSignals());
        }

        return $types;
    }

    /**
     * @description Replaces the hub with a recording one (tests).
     * @return RealtimeFake
     */
    public static function fake(): RealtimeFake
    {
        $fake = new RealtimeFake(app(PusherPublisher::class));
        app()->instance(RealtimeHub::class, $fake);

        return $fake;
    }
}
