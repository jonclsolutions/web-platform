<?php
/**
 * @file realtime.php
 * @path config/realtime.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Instant updates over WebSocket (backlog B-02): the API sends short SIGNALS (a type
 *   and ids, never data) to the realtime server (Laravel Reverb, container `realtime`); the
 *   browser then loads the data through the usual API. Plan: claude/websocket-realtime-plan-2026-12.
 * @note The credentials of the realtime app (key, secret) are DERIVED from APP_KEY by default
 *   (HMAC with a fixed label) - no new secret to generate or keep, the containers `app` and
 *   `realtime` read the same .env. REVERB_APP_KEY / REVERB_APP_SECRET override them. The key is
 *   public (the browser sends it), the secret signs the publishing and the channel authorizations.
 *   config/reverb.php derives the same values - keep the two in step (RealtimeConfigTest).
 * @note REALTIME_ENABLED=false switches it off for the whole installation: nothing is sent, the
 *   browser does not connect and every page keeps its polling; deploy.sh does not start the
 *   container (`realtime` scaled to 0).
 * @dependencies App\Support\Realtime\*, config/reverb.php, deploy/compose.prod.yaml (realtime).
 */

$appKey = (string) env('APP_KEY', '');
$derive = static fn (string $label): string => hash_hmac('sha256', 'realtime:' . $label, $appKey);

return [
    /** Switch of the installation (default on - also without the project portal). */
    'enabled' => filter_var(env('REALTIME_ENABLED', true), FILTER_VALIDATE_BOOL),

    /** Address of the realtime server inside the Docker network (publishing, health check). */
    'internal_url' => rtrim((string) env('REALTIME_INTERNAL_URL', 'http://realtime:8080'), '/'),

    /** Path prefix of the realtime server (browser: wss://<domain>/realtime/app/<key>). */
    'path' => '/' . trim((string) env('REVERB_SERVER_PATH', 'realtime'), '/'),

    /** Id of the one realtime app of the installation. */
    'app_id' => (string) env('REVERB_APP_ID', 'web-platform'),

    /** Public key of the app (sent by the browser). */
    'key' => (string) (env('REVERB_APP_KEY') ?: substr($derive('key'), 0, 20)),

    /** Secret of the app (signatures) - never sent to the browser. */
    'secret' => (string) (env('REVERB_APP_SECRET') ?: $derive('secret')),

    /** Seconds one publishing request may take (it runs after the answer was sent). */
    'timeout_seconds' => 2,

    /** Channels of one publishing request (the limit of the Pusher protocol). */
    'max_channels_per_request' => 100,
];
