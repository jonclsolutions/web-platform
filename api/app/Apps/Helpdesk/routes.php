<?php

/**
 * @file routes.php
 * @path app/Apps/Helpdesk/routes.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description API endpoints of the application "Helpdesk". Loaded by routes/api.php inside the
 *   `api` prefix (AppManifest::routesFile()), so every path here is below /api. The
 *   administration lives below `helpdesk/…` (signed-in users, every route checks its
 *   permission); public endpoints, if any, below `helpdesk/public/…` with a throttle.
 * @dependencies HelpdeskLogController, ProjectController, TicketController, HelpdeskButtonController,
 *   HelpdeskPublicController; middleware `helpdesk.session`, `public.form`, `auth:sanctum`, `permission`.
 */

use App\Apps\Helpdesk\Http\Controllers\HelpdeskButtonController;
use App\Apps\Helpdesk\Http\Controllers\HelpdeskLogController;
use App\Apps\Helpdesk\Http\Controllers\HelpdeskPublicController;
use App\Apps\Helpdesk\Http\Controllers\ProjectController;
use App\Apps\Helpdesk\Http\Controllers\TicketController;
use Illuminate\Support\Facades\Route;

// ── helpdesk/public (the page /helpdesk: the entry, a new report, own reports) ──────────────
Route::prefix('helpdesk/public')->group(function () {
    Route::get('status', [HelpdeskPublicController::class, 'status'])->middleware('throttle:600,1,public-read');
    Route::post('code', [HelpdeskPublicController::class, 'enterCode'])->middleware(['throttle:public-form', 'public.form:helpdesk-code,_none']);
    Route::post('link', [HelpdeskPublicController::class, 'requestLink'])->middleware(['throttle:public-form', 'public.form:helpdesk-link,email']);
    Route::post('open', [HelpdeskPublicController::class, 'openLink'])->middleware('throttle:20,1,helpdesk-open');
    Route::get('session', [HelpdeskPublicController::class, 'session'])->middleware(['throttle:60,1,helpdesk-session', 'helpdesk.session']);
    Route::delete('session', [HelpdeskPublicController::class, 'leave'])->middleware(['throttle:60,1,helpdesk-session', 'helpdesk.session']);
    Route::post('tickets', [HelpdeskPublicController::class, 'store'])->middleware(['throttle:public-form', 'helpdesk.session']);
    Route::get('tickets', [HelpdeskPublicController::class, 'tickets'])->middleware(['throttle:60,1,helpdesk-tickets', 'helpdesk.session']);
    Route::get('tickets/{number}', [HelpdeskPublicController::class, 'ticket'])->where('number', 'HD-\d{4}-\d{4,8}')->middleware(['throttle:60,1,helpdesk-tickets', 'helpdesk.session']);
    Route::post('tickets/{number}/messages', [HelpdeskPublicController::class, 'answer'])->where('number', 'HD-\d{4}-\d{4,8}')->middleware(['throttle:10,1,helpdesk-answer', 'helpdesk.session']);
});

// ── helpdesk/button (the button of the client's administration - signed, no sign-in) ───
Route::post('helpdesk/button', [HelpdeskButtonController::class, 'store'])->middleware('throttle:60,1,helpdesk-button');

Route::middleware(['auth:sanctum', 'throttle:300,1'])->prefix('helpdesk')->group(function () {
    // ── helpdesk/projects (projects of the clients, their contacts, support code and key) ──
    Route::get('projects', [ProjectController::class, 'index'])->middleware('permission:helpdesk-projects-view');
    Route::get('projects/{id}', [ProjectController::class, 'show'])->whereNumber('id')->middleware('permission:helpdesk-projects-view');
    Route::post('projects', [ProjectController::class, 'store'])->middleware('permission:helpdesk-projects-manage');
    Route::put('projects/{id}', [ProjectController::class, 'update'])->whereNumber('id')->middleware('permission:helpdesk-projects-manage');
    Route::post('projects/{id}/code', [ProjectController::class, 'renewCode'])->whereNumber('id')->middleware('permission:helpdesk-projects-manage');
    Route::post('projects/{id}/key', [ProjectController::class, 'renewKey'])->whereNumber('id')->middleware('permission:helpdesk-projects-manage');
    Route::delete('projects/{id}/key', [ProjectController::class, 'removeKey'])->whereNumber('id')->middleware('permission:helpdesk-projects-manage');
    Route::put('projects/{id}/closed', [ProjectController::class, 'close'])->whereNumber('id')->middleware('permission:helpdesk-projects-manage');
    Route::delete('projects/{id}', [ProjectController::class, 'destroy'])->whereNumber('id')->middleware('permission:helpdesk-projects-manage');

    // ── helpdesk/tickets (the reports, the answers, the own e-mails) ─────────────────
    Route::get('tickets', [TicketController::class, 'index'])->middleware('permission:helpdesk-tickets-view');
    Route::get('tickets/{id}', [TicketController::class, 'show'])->whereNumber('id')->middleware('permission:helpdesk-tickets-view');
    Route::put('tickets/{id}', [TicketController::class, 'update'])->whereNumber('id')->middleware('permission:helpdesk-tickets-manage');
    Route::post('tickets/{id}/messages', [TicketController::class, 'reply'])->whereNumber('id')->middleware('permission:helpdesk-tickets-manage');
    Route::delete('tickets/{id}', [TicketController::class, 'destroy'])->whereNumber('id')->middleware('permission:helpdesk-tickets-delete');
    Route::get('my-mail', [TicketController::class, 'myMail'])->middleware('permission:helpdesk-tickets-view');
    Route::put('my-mail', [TicketController::class, 'setMyMail'])->middleware(['permission:helpdesk-tickets-view', 'throttle:30,1,helpdesk-my-mail']);

    // ── helpdesk/logs (audit log of the application) ────────────────────────
    Route::get('logs', [HelpdeskLogController::class, 'index'])->middleware('permission:helpdesk-view-logs');
    Route::get('logs/{id}', [HelpdeskLogController::class, 'show'])->middleware('permission:helpdesk-view-logs');
});
