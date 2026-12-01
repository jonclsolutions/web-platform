<?php

/**
 * @file routes.php
 * @path app/Apps/JsServers/routes.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description API endpoints of the application "JS Servery". Loaded by routes/api.php inside the
 *   `api` prefix (AppManifest::routesFile()) - only where the application is switched on
 *   (`JS_SERVERS_ENABLED`, AppRegistry::apps()); elsewhere none of them exists (404).
 * @note Everything below `js-servers/…` is for the sysadmin role only (middleware `sysadmin` -
 *   EnsureSysadmin: role check, a refusal is a security event); the application has no
 *   permissions. The endpoint receiving the reports of the servers (no sign-in, HMAC) follows in
 *   0370.
 * @dependencies ServerController, JsServersLogController; middleware `auth:sanctum`, `sysadmin`.
 */

use App\Apps\JsServers\Http\Controllers\JsServersLogController;
use App\Apps\JsServers\Http\Controllers\ServerController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'sysadmin', 'throttle:300,1'])->prefix('js-servers')->group(function () {
    // ── js-servers/servers (registered servers of the clients) ──────────────────
    Route::get('servers', [ServerController::class, 'index']);
    Route::post('servers', [ServerController::class, 'store'])->middleware('throttle:20,1,js-servers-add');
    Route::get('servers/{id}', [ServerController::class, 'show']);
    Route::put('servers/{id}', [ServerController::class, 'update']);
    Route::put('servers/{id}/block', [ServerController::class, 'block']);
    Route::post('servers/{id}/key', [ServerController::class, 'rotate'])->middleware('throttle:10,1,js-servers-key');
    Route::delete('servers/{id}', [ServerController::class, 'destroy']);

    // ── js-servers/logs (audit log of the application) ────────────────────────
    Route::get('logs', [JsServersLogController::class, 'index']);
    Route::get('logs/{id}', [JsServersLogController::class, 'show']);
});
