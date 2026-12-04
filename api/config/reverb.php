<?php
/**
 * @file reverb.php
 * @path config/reverb.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of the Laravel Reverb server (container `realtime`, `php artisan
 *   reverb:start`) - the WebSocket server of the instant updates (config/realtime.php).
 * @note Same credentials as config/realtime.php (derived from APP_KEY unless REVERB_APP_KEY /
 *   REVERB_APP_SECRET are set) - RealtimeConfigTest keeps the two in step.
 * @note Security (plan 2.7): only the origins of the installation (APP_URL, FRONTEND_URL or
 *   REVERB_ALLOWED_ORIGINS); the browser never sends events (accept_client_events_from 'none');
 *   a limit of messages per connection; at most REVERB_APP_MAX_CONNECTIONS connections (default
 *   800; at most 900 without ext-uv - the stream_select loop holds ~1024 open files). The
 *   HTTP API of the server (/realtime/apps/*) is reachable only inside the Docker network - the
 *   Caddyfile serves just /realtime/app/* (the WebSocket).
 * @note Needs the package laravel/reverb 1.8.1+ (`composer require laravel/reverb:^1.8.1` - older
 *   versions refuse the API's signature with the /realtime path); without it the file is unused.
 * @dependencies config/realtime.php, deploy/compose.prod.yaml, deploy/docker/Caddyfile.
 */

// Connections of the server: without ext-uv Reverb's event loop is stream_select, limited to about
// 1024 open files - so never more than 900 there (audit A2-01; Reverb docs: over 1000 concurrent
// connections need ext-uv, which Reverb then uses by itself).
$maxConnections = (int) env('REVERB_APP_MAX_CONNECTIONS', 800);
if (!extension_loaded('uv')) {
    $maxConnections = min($maxConnections, 900);
}

$appKey = (string) env('APP_KEY', '');
$derive = static fn (string $label): string => hash_hmac('sha256', 'realtime:' . $label, $appKey);

// Hosts allowed as Origin of a WebSocket: the installation's own addresses.
$origins = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) env(
    'REVERB_ALLOWED_ORIGINS',
    implode(',', array_filter([
        parse_url((string) env('APP_URL', ''), PHP_URL_HOST),
        parse_url((string) env('FRONTEND_URL', ''), PHP_URL_HOST),
    ]))
)))))) ?: ['localhost'];

return [
    'default' => env('REVERB_SERVER', 'reverb'),

    'servers' => [
        'reverb' => [
            'host' => env('REVERB_SERVER_HOST', '0.0.0.0'),
            'port' => (int) env('REVERB_SERVER_PORT', 8080),
            'path' => '/' . trim((string) env('REVERB_SERVER_PATH', 'realtime'), '/'),
            'hostname' => env('REVERB_HOST'),
            'options' => [
                'tls' => [],
            ],
            'max_request_size' => (int) env('REVERB_MAX_REQUEST_SIZE', 10_000),
            // one server per installation - no Redis between servers
            'scaling' => [
                'enabled' => false,
                'channel' => 'reverb',
                'server' => [
                    'url' => env('REDIS_URL'),
                    'host' => env('REDIS_HOST', '127.0.0.1'),
                    'port' => env('REDIS_PORT', '6379'),
                    'username' => env('REDIS_USERNAME'),
                    'password' => env('REDIS_PASSWORD'),
                    'database' => env('REDIS_DB', '0'),
                    'timeout' => env('REDIS_TIMEOUT', 60),
                ],
            ],
            'pulse_ingest_interval' => 15,
            'telescope_ingest_interval' => 15,
        ],
    ],

    'apps' => [
        'provider' => 'config',
        'apps' => [
            [
                'key' => (string) (env('REVERB_APP_KEY') ?: substr($derive('key'), 0, 20)),
                'secret' => (string) (env('REVERB_APP_SECRET') ?: $derive('secret')),
                'app_id' => (string) env('REVERB_APP_ID', 'web-platform'),
                'options' => [
                    'host' => env('REVERB_HOST'),
                    'port' => (int) env('REVERB_PORT', 443),
                    'scheme' => env('REVERB_SCHEME', 'https'),
                    'useTLS' => env('REVERB_SCHEME', 'https') === 'https',
                ],
                'allowed_origins' => $origins,
                'ping_interval' => (int) env('REVERB_APP_PING_INTERVAL', 60),
                'activity_timeout' => (int) env('REVERB_APP_ACTIVITY_TIMEOUT', 30),
                'max_connections' => $maxConnections,
                'max_message_size' => (int) env('REVERB_APP_MAX_MESSAGE_SIZE', 10_000),
                // the browser only listens - signals come from the API alone
                'accept_client_events_from' => 'none',
                'rate_limiting' => [
                    'enabled' => true,
                    'max_attempts' => (int) env('REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS', 60),
                    'decay_seconds' => 60,
                    'terminate_on_limit' => true,
                ],
            ],
        ],
    ],
];
