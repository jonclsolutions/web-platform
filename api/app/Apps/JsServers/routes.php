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
 *   permissions.
 * @note `POST js-servers/report` - the reports of the servers: no sign-in, the HMAC signature of
 *   the key of the server (ReportController / ReportReceiver), 60 per minute per address (route) and
 *   20 accepted reports per minute per server (controller).
 * @dependencies ServerController, ServerReportController, AlertSettingsController, JsServersLogController,
 *   ReportController; middleware
 *   `auth:sanctum`, `sysadmin`, `throttle`.
 */

use App\Apps\JsServers\Http\Controllers\AlertSettingsController;
use App\Apps\JsServers\Http\Controllers\JsServersLogController;
use App\Apps\JsServers\Http\Controllers\ReportController;
use App\Apps\JsServers\Http\Controllers\ServerController;
use App\Apps\JsServers\Http\Controllers\ServerReportController;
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
    // reports of one server: overview, one hour of the history, one report
    Route::get('servers/{id}/reports', [ServerReportController::class, 'index']);
    Route::get('servers/{id}/reports/hour', [ServerReportController::class, 'hour']);
    Route::get('servers/{id}/reports/{reportId}', [ServerReportController::class, 'show']);

    // ── js-servers/settings (the own choice of the e-mails, their delivery) ─────
    Route::get('settings', [AlertSettingsController::class, 'show']);
    Route::put('settings', [AlertSettingsController::class, 'update'])->middleware('throttle:30,1,js-servers-settings');

    // ── js-servers/logs (audit log of the application) ────────────────────────
    Route::get('logs', [JsServersLogController::class, 'index']);
    Route::get('logs/{id}', [JsServersLogController::class, 'show']);
});

// ── js-servers/report (the reports of the servers - signed, no sign-in) ─────────
Route::post('js-servers/report', [ReportController::class, 'store'])->middleware('throttle:60,1,js-servers-report');
