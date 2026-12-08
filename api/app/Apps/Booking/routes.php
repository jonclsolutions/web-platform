<?php

/**
 * @file routes.php
 * @path app/Apps/Booking/routes.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description API endpoints of JS Rezervace. Loaded by routes/api.php inside the `api` prefix
 *   (AppManifest::routesFile()).
 * @note Public part (`booking/public/…`, no sign-in): the status always answers (the maintenance
 *   page asks it); everything else is behind `booking.active` (503 in maintenance).
 * @note Administration (`booking/…`): signed-in accounts, every route checks its permission.
 * @note A new reservation: the per-IP limit `public-form`, then PublicFormGuard (honeypot, quota per
 *   recipient e-mail, captcha) - the administration books through its own routes without them.
 * @dependencies BookingPublicController, BookingEventController, BookingReservationController,
 *   BookingMaintenanceController, BookingSettingController, BookingLogController,
 *   BookingMyNotificationsController, PageTitleController; middleware `auth:sanctum`,
 *   `permission`, `throttle`, `booking.active`.
 */

use App\Apps\Booking\Http\Controllers\BookingDashboardController;
use App\Apps\Booking\Http\Controllers\BookingEventController;
use App\Apps\Booking\Http\Controllers\BookingLogController;
use App\Apps\Booking\Http\Controllers\BookingMaintenanceController;
use App\Apps\Booking\Http\Controllers\BookingMyNotificationsController;
use App\Apps\Booking\Http\Controllers\BookingPublicController;
use App\Apps\Booking\Http\Controllers\BookingReservationController;
use App\Apps\Booking\Http\Controllers\BookingSettingController;
use App\Http\Controllers\Api\Legal\PageTitleController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| PUBLIC RESERVATIONS
|--------------------------------------------------------------------------
*/

// Maintenance and the global pause (always answers - the maintenance page asks it).
Route::get('booking/public/status', [BookingMaintenanceController::class, 'publicStatus'])
    ->middleware('throttle:600,1,public-read');

Route::prefix('booking/public')->middleware('booking.active')->group(function () {
    // Public events, one event (slug of a public one / link token of any one), its free times.
    Route::get('events', [BookingPublicController::class, 'events'])
        ->middleware('throttle:60,1,booking-events');
    Route::get('events/{ref}', [BookingPublicController::class, 'show'])
        ->middleware('throttle:60,1,booking-event');
    Route::get('events/{ref}/availability', [BookingPublicController::class, 'availability'])
        ->middleware('throttle:60,1,booking-availability');
    // A new reservation of the public form.
    Route::post('events/{ref}/reservations', [BookingPublicController::class, 'store'])
        ->middleware(['throttle:public-form', 'public.form:booking,email']);
    // The cancel link of the confirmation e-mail.
    Route::get('cancel/{token}', [BookingPublicController::class, 'cancelShow'])
        ->middleware('throttle:30,1,booking-cancel');
    Route::post('cancel/{token}', [BookingPublicController::class, 'cancel'])
        ->middleware('throttle:10,1,booking-cancel-post');
});

/*
|--------------------------------------------------------------------------
| ADMINISTRATION (signed-in users; every route checks its permission)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:sanctum', 'throttle:300,1'])->prefix('booking')->group(function () {
    // Maintenance switch of the public pages (dashboard, core Applications page).
    Route::get('maintenance', [BookingMaintenanceController::class, 'show'])
        ->middleware('permission:booking-set-maintenance-mode');
    Route::put('maintenance', [BookingMaintenanceController::class, 'update'])
        ->middleware(['permission:booking-set-maintenance-mode', 'throttle:10,1,maintenance-toggle']);

    // Settings: the global pause of the reservations.
    Route::get('settings', [BookingSettingController::class, 'show'])
        ->middleware('permission:booking-settings-view');
    Route::put('settings', [BookingSettingController::class, 'update'])
        ->middleware(['permission:booking-settings-update', 'throttle:30,1,booking-settings']);
    // the texts of the e-mails to the visitors per language (the shared e-mail editor)
    Route::get('settings/email-template', [BookingSettingController::class, 'showEmailTemplate'])
        ->middleware('permission:booking-settings-view');
    Route::put('settings/email-template', [BookingSettingController::class, 'updateEmailTemplate'])
        ->middleware(['permission:booking-settings-update', 'throttle:30,1,booking-settings']);
    // the copyright line of the public footer shown (the switch of Texty rezervací)
    Route::get('settings/footer', [BookingSettingController::class, 'showFooter'])
        ->middleware('permission:booking-settings-view');
    Route::put('settings/footer', [BookingSettingController::class, 'updateFooter'])
        ->middleware(['permission:booking-settings-update', 'throttle:30,1,booking-settings']);

    // Browser titles of the public pages (Texty rezervací).
    Route::get('page-titles', [PageTitleController::class, 'index'])
        ->defaults('area', 'booking')
        ->middleware('permission:booking-settings-view');
    Route::put('page-titles', [PageTitleController::class, 'update'])
        ->defaults('area', 'booking')
        ->middleware('permission:booking-settings-update');

    // ── booking/events (reservation events with their times) ─────────────────
    Route::get('events', [BookingEventController::class, 'index'])
        ->middleware('permission:booking-reservations-view|booking-events-manage');
    Route::post('events', [BookingEventController::class, 'store'])
        ->middleware(['permission:booking-events-manage', 'throttle:30,1,booking-event-create']);
    // several at once (the selection of the list); an event with an upcoming reservation is skipped
    Route::post('events/bulk-delete', [BookingEventController::class, 'bulkDestroy'])
        ->middleware(['permission:booking-events-manage', 'throttle:10,1,booking-event-bulk-delete']);
    Route::get('events/{id}', [BookingEventController::class, 'show'])
        ->whereNumber('id')->middleware('permission:booking-reservations-view|booking-events-manage');
    Route::put('events/{id}', [BookingEventController::class, 'update'])
        ->whereNumber('id')->middleware('permission:booking-events-manage');
    Route::delete('events/{id}', [BookingEventController::class, 'destroy'])
        ->whereNumber('id')->middleware('permission:booking-events-manage');
    Route::post('events/{id}/link', [BookingEventController::class, 'regenerateToken'])
        ->whereNumber('id')->middleware(['permission:booking-events-manage', 'throttle:10,1,booking-event-link']);
    // the times of the dialog of a new reservation (window ignored, full times included)
    Route::get('events/{id}/availability', [BookingEventController::class, 'availability'])
        ->whereNumber('id')->middleware('permission:booking-reservations-manage');

    // ── booking/dashboard ────────────────────────────────────────────────────
    // today's reservations of the dashboard (only the columns it shows)
    Route::get('dashboard/today', [BookingDashboardController::class, 'today'])
        ->middleware(['permission:booking-reservations-view', 'throttle:60,1,booking-dashboard-today']);

    // ── booking/reservations ─────────────────────────────────────────────────
    Route::get('reservations', [BookingReservationController::class, 'index'])
        ->middleware('permission:booking-reservations-view');
    Route::post('reservations', [BookingReservationController::class, 'store'])
        ->middleware(['permission:booking-reservations-manage', 'throttle:60,1,booking-reservation-create']);
    Route::post('reservations/bulk-cancel', [BookingReservationController::class, 'bulkCancel'])
        ->middleware(['permission:booking-reservations-manage', 'throttle:20,1,booking-bulk-cancel']);
    Route::get('reservations/{id}', [BookingReservationController::class, 'show'])
        ->whereNumber('id')->middleware('permission:booking-reservations-view');
    Route::put('reservations/{id}', [BookingReservationController::class, 'update'])
        ->whereNumber('id')->middleware('permission:booking-reservations-manage');
    Route::post('reservations/{id}/cancel', [BookingReservationController::class, 'cancel'])
        ->whereNumber('id')->middleware('permission:booking-reservations-manage');

    // The own e-mails about new reservations (the envelope of the page Rezervace, off by default).
    Route::get('my-notifications', [BookingMyNotificationsController::class, 'show'])
        ->middleware('permission:booking-reservations-view');
    Route::put('my-notifications', [BookingMyNotificationsController::class, 'update'])
        ->middleware(['permission:booking-reservations-view', 'throttle:30,1,booking-my-notifications']);

    // Audit log of the reservations.
    Route::get('logs', [BookingLogController::class, 'index'])
        ->middleware('permission:booking-view-logs');
    Route::get('logs/{id}', [BookingLogController::class, 'show'])
        ->middleware('permission:booking-view-logs');
});
