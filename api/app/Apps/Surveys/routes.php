<?php

/**
 * @file routes.php
 * @path app/Apps/Surveys/routes.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description API endpoints of JS Dotazníky. Loaded by routes/api.php inside the `api` prefix
 *   (AppManifest::routesFile()).
 * @note Public part (`surveys/public/…`, no sign-in): the status always answers (the maintenance
 *   page asks it); everything else is behind `surveys.active` (503 in maintenance). A response:
 *   the per-IP limit `public-form`, then PublicFormGuard (honeypot, captcha; no e-mail is sent, so
 *   the recipient quota never applies - its field `_none` is never sent).
 * @note Administration (`surveys/…`): signed-in accounts, every route checks its permission.
 * @dependencies SurveyPublicController, SurveyController, SurveyResultController,
 *   SurveyMaintenanceController, SurveySettingController, SurveyLogController, PageTitleController;
 *   middleware `auth:sanctum`, `permission`, `throttle`, `surveys.active`, `public.form`.
 */

use App\Apps\Surveys\Http\Controllers\SurveyController;
use App\Apps\Surveys\Http\Controllers\SurveyLogController;
use App\Apps\Surveys\Http\Controllers\SurveyMaintenanceController;
use App\Apps\Surveys\Http\Controllers\SurveyPublicController;
use App\Apps\Surveys\Http\Controllers\SurveyResultController;
use App\Apps\Surveys\Http\Controllers\SurveySettingController;
use App\Http\Controllers\Api\Legal\PageTitleController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| PUBLIC SURVEYS
|--------------------------------------------------------------------------
*/

// Maintenance (always answers - the maintenance page asks it).
Route::get('surveys/public/status', [SurveyMaintenanceController::class, 'publicStatus'])
    ->middleware('throttle:600,1,public-read');

Route::prefix('surveys/public')->middleware('surveys.active')->group(function () {
    // The open public surveys (the page /survey).
    Route::get('surveys', [SurveyPublicController::class, 'index'])
        ->middleware('throttle:60,1,survey-list');
    // One survey: by the secret link (any visibility) / by the slug (a public one).
    Route::get('link/{token}', [SurveyPublicController::class, 'showLink'])
        ->middleware('throttle:60,1,survey-show');
    Route::post('link/{token}/responses', [SurveyPublicController::class, 'submitLink'])
        ->middleware(['throttle:public-form', 'public.form:survey,_none']);
    Route::get('{slug}', [SurveyPublicController::class, 'show'])
        ->where('slug', '[a-z0-9-]{1,120}')->middleware('throttle:60,1,survey-show');
    Route::post('{slug}/responses', [SurveyPublicController::class, 'submit'])
        ->where('slug', '[a-z0-9-]{1,120}')->middleware(['throttle:public-form', 'public.form:survey,_none']);
});

/*
|--------------------------------------------------------------------------
| ADMINISTRATION (signed-in users; every route checks its permission)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:sanctum', 'throttle:300,1'])->prefix('surveys')->group(function () {
    // Maintenance switch of the public pages (dashboard, core Applications page).
    Route::get('maintenance', [SurveyMaintenanceController::class, 'show'])
        ->middleware('permission:surveys-set-maintenance-mode');
    Route::put('maintenance', [SurveyMaintenanceController::class, 'update'])
        ->middleware(['permission:surveys-set-maintenance-mode', 'throttle:10,1,maintenance-toggle']);

    // The copyright line of the public footer (the switch of Texty dotazníků).
    Route::get('settings/footer', [SurveySettingController::class, 'showFooter'])
        ->middleware('permission:surveys-settings-view');
    Route::put('settings/footer', [SurveySettingController::class, 'updateFooter'])
        ->middleware(['permission:surveys-settings-update', 'throttle:30,1,surveys-settings']);

    // Browser titles of the public pages (Texty dotazníků).
    Route::get('page-titles', [PageTitleController::class, 'index'])
        ->defaults('area', 'surveys')
        ->middleware('permission:surveys-settings-view');
    Route::put('page-titles', [PageTitleController::class, 'update'])
        ->defaults('area', 'surveys')
        ->middleware('permission:surveys-settings-update');

    // ── surveys/surveys (the surveys with their questions) ───────────────────
    Route::get('surveys', [SurveyController::class, 'index'])
        ->middleware('permission:surveys-manage|surveys-results-view');
    Route::post('surveys', [SurveyController::class, 'store'])
        ->middleware(['permission:surveys-manage', 'throttle:30,1,survey-create']);
    Route::post('surveys/bulk-delete', [SurveyController::class, 'bulkDestroy'])
        ->middleware(['permission:surveys-manage', 'throttle:10,1,survey-bulk-delete']);
    Route::get('surveys/{id}', [SurveyController::class, 'show'])
        ->whereNumber('id')->middleware('permission:surveys-manage|surveys-results-view');
    Route::put('surveys/{id}', [SurveyController::class, 'update'])
        ->whereNumber('id')->middleware(['permission:surveys-manage', 'throttle:120,1,survey-save']);
    Route::delete('surveys/{id}', [SurveyController::class, 'destroy'])
        ->whereNumber('id')->middleware('permission:surveys-manage');
    Route::post('surveys/{id}/publish', [SurveyController::class, 'publish'])
        ->whereNumber('id')->middleware('permission:surveys-manage');
    Route::post('surveys/{id}/close', [SurveyController::class, 'close'])
        ->whereNumber('id')->middleware('permission:surveys-manage');
    Route::post('surveys/{id}/reopen', [SurveyController::class, 'reopen'])
        ->whereNumber('id')->middleware('permission:surveys-manage');
    Route::post('surveys/{id}/duplicate', [SurveyController::class, 'duplicate'])
        ->whereNumber('id')->middleware(['permission:surveys-manage', 'throttle:30,1,survey-create']);
    Route::post('surveys/{id}/link', [SurveyController::class, 'regenerateToken'])
        ->whereNumber('id')->middleware(['permission:surveys-manage', 'throttle:10,1,survey-link']);
    // the preview (exactly the public shape, any state)
    Route::get('surveys/{id}/preview', [SurveyController::class, 'preview'])
        ->whereNumber('id')->middleware('permission:surveys-manage|surveys-results-view');
    // the texts of one language as a JSON file (export; import into a draft)
    Route::get('surveys/{id}/texts', [SurveyController::class, 'exportTexts'])
        ->whereNumber('id')->middleware('permission:surveys-manage');
    Route::post('surveys/{id}/texts', [SurveyController::class, 'importTexts'])
        ->whereNumber('id')->middleware(['permission:surveys-manage', 'throttle:30,1,survey-texts']);

    // ── surveys/surveys/{id}/results ─────────────────────────────────────────
    Route::get('surveys/{id}/results/summary', [SurveyResultController::class, 'summary'])
        ->whereNumber('id')->middleware('permission:surveys-results-view');
    // the responses as rows of the shared table (a row button and the selection delete them)
    Route::get('surveys/{id}/responses', [SurveyResultController::class, 'responses'])
        ->whereNumber('id')->middleware('permission:surveys-results-view');
    Route::post('surveys/{id}/responses/bulk-delete', [SurveyResultController::class, 'bulkDestroy'])
        ->whereNumber('id')->middleware(['permission:surveys-results-delete', 'throttle:20,1,survey-responses-delete']);
    Route::delete('surveys/{id}/responses/{responseId}', [SurveyResultController::class, 'destroyOne'])
        ->whereNumber('id')->whereNumber('responseId')->middleware('permission:surveys-results-delete');
    Route::get('surveys/{id}/results/export', [SurveyResultController::class, 'export'])
        ->whereNumber('id')->middleware(['permission:surveys-results-view', 'throttle:10,1,survey-export']);
    // every response at once (or the given ids)
    Route::post('surveys/{id}/results/delete', [SurveyResultController::class, 'destroy'])
        ->whereNumber('id')->middleware(['permission:surveys-results-delete', 'throttle:20,1,survey-responses-delete']);

    // Audit log of the surveys.
    Route::get('logs', [SurveyLogController::class, 'index'])
        ->middleware('permission:surveys-view-logs');
    Route::get('logs/{id}', [SurveyLogController::class, 'show'])
        ->middleware('permission:surveys-view-logs');
});
