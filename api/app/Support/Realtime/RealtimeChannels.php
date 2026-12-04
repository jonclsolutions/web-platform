<?php
/**
 * @file RealtimeChannels.php
 * @path app/Support/Realtime/RealtimeChannels.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Names and authorizations of the private channels (Pusher protocol, served by
 *   Laravel Reverb). One channel per session (plan 2.3): `private-<scope>.<hash>`, where the hash
 *   is an HMAC of the session id under the realtime secret - the channel name reveals nothing and
 *   cannot be guessed; the session learns its own name only from the API (GET realtime).
 * @note Authorization of a subscription = `<key>:<HMAC-SHA256(secret, "<socket_id>:<channel>")>`
 *   (Pusher "private channel authorization"; RealtimeProtocolTest checks the documented example).
 *   The controllers authorize ONLY the channel of the session of the request.
 * @dependencies config/realtime.php
 */

namespace App\Support\Realtime;

use InvalidArgumentException;

final class RealtimeChannels
{
    /** @description Scope of the admin sessions (refresh token family). */
    public const ADMIN = 'admin';

    /** @description Form of a scope (an application may add its own, e.g. 'portal'). */
    public const SCOPE_PATTERN = '/^[a-z][a-z0-9-]{1,19}$/';

    /** @description Form of a socket id sent by the browser ("123.456"). */
    public const SOCKET_ID_PATTERN = '/^\d{1,20}\.\d{1,20}$/';

    /**
     * @description Channel of one session.
     * @param string $scope Scope (ADMIN, 'portal', …).
     * @param string|int $sessionId Id of the session in its scope (admin: refresh token family).
     * @return string `private-<scope>.<40 hex>`
     */
    public static function forSession(string $scope, string|int $sessionId): string
    {
        if (!preg_match(self::SCOPE_PATTERN, $scope) || (string) $sessionId === '') {
            throw new InvalidArgumentException('Invalid realtime channel scope or session.');
        }
        $hash = substr(hash_hmac('sha256', $scope . '|' . $sessionId, self::secret()), 0, 40);

        return "private-{$scope}.{$hash}";
    }

    /**
     * @description Authorization of a subscription (answer of the auth endpoints).
     * @param string $socketId Socket id of the connection (SOCKET_ID_PATTERN).
     * @param string $channel Channel - the caller has checked that it belongs to the session.
     * @return array{auth: string}
     * @throws InvalidArgumentException For a malformed socket id.
     */
    public static function authorize(string $socketId, string $channel): array
    {
        if (!preg_match(self::SOCKET_ID_PATTERN, $socketId)) {
            throw new InvalidArgumentException('Invalid socket id.');
        }

        return ['auth' => self::key() . ':' . hash_hmac('sha256', $socketId . ':' . $channel, self::secret())];
    }

    /**
     * @description What the browser needs to connect (GET realtime of the admin / the portal).
     * @param string|null $channel Channel of the session (null = no session that can receive).
     * @return array{enabled: bool, key: string|null, path: string|null, channel: string|null}
     */
    public static function clientConfig(?string $channel): array
    {
        $enabled = (bool) config('realtime.enabled') && $channel !== null;

        return [
            'enabled' => $enabled,
            'key' => $enabled ? self::key() : null,
            'path' => $enabled ? (string) config('realtime.path') : null,
            'channel' => $enabled ? $channel : null,
        ];
    }

    /** @description Public key of the realtime app. */
    public static function key(): string
    {
        return (string) config('realtime.key');
    }

    /** @description Secret of the realtime app. */
    public static function secret(): string
    {
        return (string) config('realtime.secret');
    }
}
