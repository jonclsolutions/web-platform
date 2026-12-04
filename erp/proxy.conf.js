/**
 * @file proxy.conf.js
 * @path erp/proxy.conf.js
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Dev-server proxy of `ng serve` (angular.json → serve.options.proxyConfig):
 *   relative /api, /erp and /storage requests go to the Laravel API.
 *   Target: API_PROXY_TARGET (compose.yaml sets http://api:8000 - the api container),
 *   otherwise http://127.0.0.1:8000 (ng serve running directly on the host).
 *   /realtime (WebSocket of the instant updates) goes to Laravel Reverb: REALTIME_PROXY_TARGET
 *   (compose.yaml: http://realtime:8080), otherwise http://127.0.0.1:8080 - like the Caddyfile in
 *   production, so the browser always connects to its own origin.
 */

const target = process.env.API_PROXY_TARGET || 'http://127.0.0.1:8000';
const realtimeTarget = process.env.REALTIME_PROXY_TARGET || 'http://127.0.0.1:8080';

/** Same options for every proxied path. */
const route = { target, secure: false, changeOrigin: true };

module.exports = {
  '/api': route,
  '/erp': route,
  '/storage': route,
  // the WebSocket only (the HTTP API of the server stays internal, as in production)
  '/realtime/app': { target: realtimeTarget, secure: false, ws: true },
};
