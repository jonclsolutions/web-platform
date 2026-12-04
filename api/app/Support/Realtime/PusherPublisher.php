<?php
/**
 * @file PusherPublisher.php
 * @path app/Support/Realtime/PusherPublisher.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Sends one event to channels of the realtime server through its HTTP API
 *   (Pusher protocol "trigger an event", implemented by Laravel Reverb): POST
 *   <internal_url><path>/apps/<app_id>/events, signed with the secret. Inside the Docker network
 *   only - the Caddyfile does not serve /realtime/apps/*.
 * @note Signature (Pusher REST API "authentication signatures"): HMAC-SHA256 hex of
 *   "POST\n<path>\n<sorted query>", the query holding auth_key, auth_timestamp, auth_version=1.0
 *   and body_md5. The path is signed WITHOUT the prefix of the server (Reverb strips it before
 *   checking). RealtimeChannelsTest checks the example of the Pusher documentation.
 * @note No SDK: the package pusher/pusher-php-server is not needed for this one request.
 * @dependencies Illuminate\Support\Facades\Http, config/realtime.php
 */

namespace App\Support\Realtime;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class PusherPublisher
{
    /**
     * @description Sends one event to up to max_channels_per_request channels.
     * @param array<int, string> $channels Channels.
     * @param string $event Event name.
     * @param array<string, mixed> $data Data of the event (sent as a JSON string).
     * @return void
     * @throws RuntimeException When the server does not accept it.
     */
    public function publish(array $channels, string $event, array $data): void
    {
        $appId = (string) config('realtime.app_id');
        $path = "/apps/{$appId}/events";
        $body = json_encode(
            ['name' => $event, 'channels' => array_values($channels), 'data' => json_encode($data, JSON_THROW_ON_ERROR)],
            JSON_THROW_ON_ERROR
        );
        $query = self::signedQuery('POST', $path, $body, RealtimeChannels::key(), RealtimeChannels::secret(), time());
        $url = config('realtime.internal_url') . config('realtime.path') . $path . '?' . http_build_query($query);

        $response = Http::timeout((int) config('realtime.timeout_seconds'))
            ->connectTimeout((int) config('realtime.timeout_seconds'))
            ->withBody($body, 'application/json')
            ->post($url);
        if (!$response->successful()) {
            throw new RuntimeException('The realtime server answered HTTP ' . $response->status() . '.');
        }
    }

    /**
     * @description Signed query of a request to the HTTP API.
     * @param string $method HTTP method.
     * @param string $path Path WITHOUT the server prefix ("/apps/<id>/events").
     * @param string $body Raw body ('' = none).
     * @param string $key App key.
     * @param string $secret App secret.
     * @param int $timestamp Unix time (the server accepts ±600 s).
     * @return array<string, string> Query parameters including auth_signature.
     */
    public static function signedQuery(string $method, string $path, string $body, string $key, string $secret, int $timestamp): array
    {
        $params = ['auth_key' => $key, 'auth_timestamp' => (string) $timestamp, 'auth_version' => '1.0'];
        if ($body !== '') {
            $params['body_md5'] = md5($body);
        }
        ksort($params);
        $query = implode('&', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($params), $params));
        $params['auth_signature'] = hash_hmac('sha256', strtoupper($method) . "\n" . $path . "\n" . $query, $secret);

        return $params;
    }
}
