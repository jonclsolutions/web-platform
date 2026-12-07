<?php

/**
 * @file routes.php
 * @path app/Apps/ProjectPortal/routes.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description API endpoints of the customer project portal: the public order form
 *   (project-portal/public/... - the lead of a link, sending an order), the public portal of a
 *   project (projects/public/{token} - sign-in by password / one-time code / link, then the
 *   session routes) and the administration (project-portal/..., signed-in users with permissions).
 *   Loaded by routes/api.php inside the `api` prefix (AppManifest::routesFile()), so every path
 *   here is below /api.
 * @dependencies
 * - App\Apps\ProjectPortal\Http\Controllers\*; core PageTitleController (browser titles of the
 *   public pages); PortalCookie::ROUTE (Path of the session cookie); middleware `project.session`
 *   and `project-portal.active` (maintenance switch - every public route but the status answers
 *   503 while the portal is off) (ProjectPortalApp::middlewareAliases()), core `public.form`,
 *   `auth:sanctum`, `permission`; named rate limiter `public-form`.
 */

use App\Apps\ProjectPortal\Http\Controllers\ProjectAccountController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectApprovalController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectPortalAccessController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectPortalAccountEmailController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectPortalController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectPortalDashboardController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectPortalLogController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectPortalMaintenanceController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectPortalPreferenceController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectPublicController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectPortalRealtimeController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectTemplateController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectThreadController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectUpdateController;
use App\Apps\ProjectPortal\Http\Controllers\SalesLeadController;
use App\Apps\ProjectPortal\Http\Controllers\SalesOrderController;
use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Support\PortalCookie;
use App\Http\Controllers\Api\Legal\PageTitleController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| PUBLIC PROJECT PORTAL — customer login by permanent access_token, then a
| 24h-sliding session (CheckProjectSession middleware, alias 'project.session')
|--------------------------------------------------------------------------
*/
// Public status of the maintenance switch (always answers - the maintenance page asks it).
Route::get('project-portal/public/status', [ProjectPortalMaintenanceController::class, 'publicStatus'])
    ->middleware('throttle:600,1,public-read');

Route::middleware('project-portal.active')->group(function () {
    Route::post('projects/public/{token}/login', [ProjectPublicController::class, 'login'])
        ->middleware('throttle:10,1,project-login');
    // Password-less sign-in: a one-time code / link sent to the account's e-mail (also invitations).
    Route::post('projects/public/{token}/login/code-request', [ProjectPortalAccessController::class, 'requestCode'])
        ->middleware('throttle:5,1,project-code-request');
    Route::post('projects/public/{token}/login/code', [ProjectPortalAccessController::class, 'loginWithCode'])
        ->middleware('throttle:10,1,project-login');
    Route::post('projects/public/{token}/login/link', [ProjectPortalAccessController::class, 'loginWithLink'])
        ->middleware('throttle:10,1,project-login');
    // The link of the e-mail confirming a new address - no session needed (VP-09).
    Route::post('projects/public/{token}/account/email/confirm-link', [ProjectPortalAccountEmailController::class, 'confirmLink'])
        ->middleware('throttle:10,1,project-email-confirm');

    Route::prefix('projects/public/{token}')
        ->middleware(['project.session', 'throttle:120,1,project-session'])
        ->group(function () {
            Route::get('/',       [ProjectPublicController::class, 'me'])->name(PortalCookie::ROUTE);
            Route::post('logout', [ProjectPublicController::class, 'logout']);
            // Instant updates of this client session (sent as background requests - VP-10).
            Route::get('realtime', [ProjectPortalRealtimeController::class, 'config']);
            Route::post('realtime/auth', [ProjectPortalRealtimeController::class, 'auth']);

            Route::get('threads',            [ProjectPublicController::class, 'threadsIndex']);
            Route::get('threads/{threadId}', [ProjectPublicController::class, 'threadShow']);
            Route::get('threads/{threadId}/messages', [ProjectPublicController::class, 'olderMessages']);
            Route::post('threads', [ProjectPublicController::class, 'threadStore'])
                ->middleware('throttle:20,1,project-thread-create');
            Route::post('threads/{threadId}/messages', [ProjectPublicController::class, 'messageStore'])
                ->middleware('throttle:30,1,project-message-create');
            Route::post('threads/{threadId}/status', [ProjectPublicController::class, 'updateStatus']);
            Route::get('threads/{threadId}/new-messages', [ProjectPublicController::class, 'newMessages']);
            Route::get('files', [ProjectPublicController::class, 'files']);
            Route::post('account', [ProjectPublicController::class, 'updateAccount'])
                ->middleware('throttle:20,1,project-account-settings');
            // A new e-mail is used only after its confirmation (VP-09).
            Route::post('account/email/confirm', [ProjectPortalAccountEmailController::class, 'confirm'])
                ->middleware('throttle:10,1,project-email-confirm');
            Route::post('account/email/resend', [ProjectPortalAccountEmailController::class, 'resend'])
                ->middleware('throttle:5,1,project-email-resend');
            Route::post('account/email/cancel', [ProjectPortalAccountEmailController::class, 'cancel']);
            Route::get('activity', [ProjectPortalController::class, 'activity']);
            Route::post('activity/seen', [ProjectPortalController::class, 'markActivitySeen']);
            Route::get('updates', [ProjectPortalController::class, 'updates']);
            Route::get('approvals', [ProjectPortalController::class, 'approvals']);
            Route::post('approvals/{approvalId}/decision', [ProjectPortalController::class, 'decide'])
                ->middleware('throttle:20,1,project-approval-decision');
        });
});

/*
|--------------------------------------------------------------------------
| PUBLIC ORDER FORM — the lead of a link (by its unguessable token only, never by the internal
| id; prefills the form) and sending an order (per-IP limit `public-form`, then the quota per
| recipient e-mail and the captcha - PublicFormGuard). The admin creates orders through the
| authenticated routes below, which have none of these checks.
|--------------------------------------------------------------------------
*/
Route::prefix('project-portal/public')->middleware('project-portal.active')->group(function () {
    Route::get('sales-leads/{token}', [SalesLeadController::class, 'showByToken'])
        ->middleware('throttle:30,1,sales-lead-token');
    Route::post('sales-orders', [SalesOrderController::class, 'store'])
        ->middleware(['throttle:public-form', 'public.form:sales_order,client_email']);
});

/*
|--------------------------------------------------------------------------
| ADMINISTRATION (signed-in users; every route checks its permission)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'throttle:300,1'])->group(function () {
    Route::prefix('project-portal')->group(function () {

        // Maintenance switch of the public portal and order form (dashboard, core Applications page).
        Route::get('/maintenance', [ProjectPortalMaintenanceController::class, 'show'])
            ->middleware('permission:project-portal-set-maintenance-mode');
        Route::put('/maintenance', [ProjectPortalMaintenanceController::class, 'update'])
            ->middleware(['permission:project-portal-set-maintenance-mode', 'throttle:10,1,maintenance-toggle']);

        // What needs attention (dashboard): counts with links to the lists showing those records.
        Route::get('/attention', [ProjectPortalDashboardController::class, 'attention'])
            ->middleware('permission:project-portal-view-dashboard');

        // The user's own e-mails about the clients' activity (VP-16) - those who get them.
        Route::get('/my-notifications', [ProjectPortalPreferenceController::class, 'show'])
            ->middleware('permission:' . Project::ASSIGNEE_PERMISSION);
        Route::put('/my-notifications', [ProjectPortalPreferenceController::class, 'update'])
            ->middleware(['permission:' . Project::ASSIGNEE_PERMISSION, 'throttle:30,1,portal-preferences']);

        // Browser titles of the public pages of the portal (project-portal/settings).
        Route::get('/page-titles', [PageTitleController::class, 'index'])
            ->defaults('area', 'project-portal')
            ->middleware('permission:project-portal-settings-view');
        Route::put('/page-titles', [PageTitleController::class, 'update'])
            ->defaults('area', 'project-portal')
            ->middleware('permission:project-portal-settings-update');

        // ── project-portal/sales_leads ──────────────────────────────────────
        Route::prefix('sales_leads')->group(function () {
            Route::post('/bulk-delete', [SalesLeadController::class, 'bulkDestroy'])
                ->middleware('permission:project-portal-sales-leads-delete');
            Route::delete('/force-delete-all', [SalesLeadController::class, 'forceDeleteAllTrashed'])
                ->middleware('permission:project-portal-sales-leads-delete');
            Route::get('/import/template', [SalesLeadController::class, 'importTemplate'])
                ->middleware('permission:project-portal-sales-leads-create');
            Route::post('/import/validate', [SalesLeadController::class, 'importValidate'])
                ->middleware(['throttle:30,1,import-sales-leads-validate', 'permission:project-portal-sales-leads-create']);
            Route::post('/import/commit', [SalesLeadController::class, 'importCommit'])
                ->middleware(['throttle:30,1,import-sales-leads-commit', 'permission:project-portal-sales-leads-create']);
            Route::get('/',      [SalesLeadController::class, 'index'])
                ->middleware('permission:project-portal-sales-leads-view');
            Route::post('/',     [SalesLeadController::class, 'store'])
                ->middleware('permission:project-portal-sales-leads-create');
            Route::get('/{id}',  [SalesLeadController::class, 'show'])
                ->middleware('permission:project-portal-sales-leads-view');
            Route::put('/{id}',  [SalesLeadController::class, 'update'])
                ->middleware('permission:project-portal-sales-leads-update');
            Route::patch('/{id}', [SalesLeadController::class, 'update'])
                ->middleware('permission:project-portal-sales-leads-update');
            Route::post('/{id}/restore', [SalesLeadController::class, 'restore'])
                ->middleware('permission:project-portal-sales-leads-delete');
            Route::delete('/{id}', [SalesLeadController::class, 'destroy'])
                ->middleware('permission:project-portal-sales-leads-delete');
            Route::post('/{id}/generate-link', [SalesLeadController::class, 'generateLink'])
                ->middleware('permission:project-portal-sales-leads-update');
        });

        // ── project-portal/sales_orders ─────────────────────────────────────
        // No import and no create on purpose: an order is created only by the client through the
        // public form (SalesOrderController - the lead token and the client's GDPR / terms consent
        // cannot be recorded by the administration on the client's behalf).
        Route::prefix('sales_orders')->group(function () {
            Route::get('/email-template', [SalesOrderController::class, 'emailTemplate'])
                ->middleware('permission:project-portal-sales-orders-update');
            Route::put('/email-template', [SalesOrderController::class, 'updateEmailTemplate'])
                ->middleware('permission:project-portal-sales-orders-update');
            Route::post('/bulk-delete', [SalesOrderController::class, 'bulkDestroy'])
                ->middleware('permission:project-portal-sales-orders-delete');
            Route::delete('/force-delete-all', [SalesOrderController::class, 'forceDeleteAllTrashed'])
                ->middleware('permission:project-portal-sales-orders-delete');
            Route::get('/',      [SalesOrderController::class, 'index'])
                ->middleware('permission:project-portal-sales-orders-view');
            Route::get('/{id}',  [SalesOrderController::class, 'show'])
                ->middleware('permission:project-portal-sales-orders-view');
            Route::put('/{id}',  [SalesOrderController::class, 'update'])
                ->middleware('permission:project-portal-sales-orders-update');
            Route::patch('/{id}', [SalesOrderController::class, 'update'])
                ->middleware('permission:project-portal-sales-orders-update');
            Route::post('/{id}/restore', [SalesOrderController::class, 'restore'])
                ->middleware('permission:project-portal-sales-orders-delete');
            Route::delete('/{id}', [SalesOrderController::class, 'destroy'])
                ->middleware('permission:project-portal-sales-orders-delete');
        });

        // ── project-portal/logs (audit log of the portal) ─────────────────────
        Route::prefix('logs')->group(function () {
            Route::get('/',     [ProjectPortalLogController::class, 'index'])
                ->middleware('permission:project-portal-view-logs');
            Route::get('/{id}', [ProjectPortalLogController::class, 'show'])
                ->middleware('permission:project-portal-view-logs');
        });

        // ── project-portal/projects────────────────────────────────────────────────
        Route::prefix('projects')->group(function () {
            Route::post('/bulk-delete', [ProjectController::class, 'bulkDestroy'])
                ->middleware('permission:project-portal-projects-delete');
            Route::delete('/force-delete-all', [ProjectController::class, 'forceDeleteAllTrashed'])
                ->middleware('permission:project-portal-projects-delete');

            Route::get('/',      [ProjectController::class, 'index'])
                ->middleware('permission:project-portal-projects-view');
            // Administrators who can be responsible for a project (select of the project form).
            Route::get('/assignees', [ProjectController::class, 'assignees'])
                ->middleware('permission:project-portal-projects-view');
            // Orders for the order select of the create form (id, client, project) - no contact data.
            Route::get('/order-options', [ProjectController::class, 'orderOptions'])
                ->middleware('permission:project-portal-projects-create');

            // ── Project templates (before /{id}) ──────────────────────
            Route::get('/templates', [ProjectTemplateController::class, 'index'])
                ->middleware('permission:project-portal-projects-view');
            Route::post('/templates', [ProjectTemplateController::class, 'store'])
                ->middleware('permission:project-portal-projects-update');
            Route::get('/templates/{templateId}', [ProjectTemplateController::class, 'show'])
                ->middleware('permission:project-portal-projects-view');
            Route::put('/templates/{templateId}', [ProjectTemplateController::class, 'update'])
                ->middleware('permission:project-portal-projects-update');
            Route::delete('/templates/{templateId}', [ProjectTemplateController::class, 'destroy'])
                ->middleware('permission:project-portal-projects-update');
            Route::post('/',     [ProjectController::class, 'store'])
                ->middleware('permission:project-portal-projects-create');
            Route::get('/{id}',  [ProjectController::class, 'show'])
                ->middleware('permission:project-portal-projects-view');
            Route::put('/{id}',  [ProjectController::class, 'update'])
                ->middleware('permission:project-portal-projects-update');
            Route::patch('/{id}', [ProjectController::class, 'update'])
                ->middleware('permission:project-portal-projects-update');
            Route::post('/{id}/restore', [ProjectController::class, 'restore'])
                ->middleware('permission:project-portal-projects-delete');
            Route::delete('/{id}', [ProjectController::class, 'destroy'])
                ->middleware('permission:project-portal-projects-delete');
            // New address of the portal (a leaked link) - every client session of the project ends.
            Route::post('/{id}/access-token', [ProjectController::class, 'rotateAccessToken'])
                ->middleware(['permission:project-portal-projects-update', 'throttle:10,1,project-access-token']);
            // A new thread opened by the team (first message to the client).
            Route::post('/{projectId}/threads', [ProjectThreadController::class, 'store'])
                ->middleware(['permission:project-portal-projects-update', 'throttle:20,1,project-thread-admin-create']);

            // Files of the project (threads - also internal notes, flagged - updates, approvals).
            Route::get('/{id}/files', [ProjectController::class, 'files'])
                ->middleware('permission:project-portal-projects-view');
            // What happened lately (client messages, approval decisions, updates, checkpoints).
            Route::get('/{id}/activity', [ProjectController::class, 'activity'])
                ->middleware('permission:project-portal-projects-view');
            // Templates: save the checkpoints as a template / add a template's checkpoints.
            Route::post('/{projectId}/template', [ProjectTemplateController::class, 'storeFromProject'])
                ->middleware('permission:project-portal-projects-update');
            Route::post('/{projectId}/apply-template', [ProjectTemplateController::class, 'applyToProject'])
                ->middleware('permission:project-portal-projects-update');

            // ── Updates for the client ────────────────────────────────
            Route::get('/{projectId}/updates', [ProjectUpdateController::class, 'index'])
                ->middleware('permission:project-portal-projects-view');
            Route::post('/{projectId}/updates', [ProjectUpdateController::class, 'store'])
                ->middleware('permission:project-portal-projects-update');
            // POST (multipart: files) for a change.
            Route::post('/{projectId}/updates/{updateId}', [ProjectUpdateController::class, 'update'])
                ->middleware('permission:project-portal-projects-update');
            Route::delete('/{projectId}/updates/{updateId}', [ProjectUpdateController::class, 'destroy'])
                ->middleware('permission:project-portal-projects-update');

            // ── Approval requests ─────────────────────────────────────
            Route::get('/{projectId}/approvals', [ProjectApprovalController::class, 'index'])
                ->middleware('permission:project-portal-projects-view');
            Route::post('/{projectId}/approvals', [ProjectApprovalController::class, 'store'])
                ->middleware('permission:project-portal-projects-update');
            Route::post('/{projectId}/approvals/{approvalId}', [ProjectApprovalController::class, 'update'])
                ->middleware('permission:project-portal-projects-update');
            Route::post('/{projectId}/approvals/{approvalId}/reopen', [ProjectApprovalController::class, 'reopen'])
                ->middleware('permission:project-portal-projects-update');
            Route::post('/{projectId}/approvals/{approvalId}/cancel', [ProjectApprovalController::class, 'cancel'])
                ->middleware('permission:project-portal-projects-update');
            Route::delete('/{projectId}/approvals/{approvalId}', [ProjectApprovalController::class, 'destroy'])
                ->middleware('permission:project-portal-projects-update');

            // ── Client accounts of the portal ─────────────────────────
            // A password reset is security sensitive (it ends the account's sessions), but whoever
            // may edit a project may manage its access: the same permission as update(), no extra key.
            Route::get('/{projectId}/accounts', [ProjectAccountController::class, 'index'])
                ->middleware('permission:project-portal-projects-view');
            Route::post('/{projectId}/accounts', [ProjectAccountController::class, 'store'])
                ->middleware('permission:project-portal-projects-update');
            Route::put('/{projectId}/accounts/{accountId}', [ProjectAccountController::class, 'update'])
                ->middleware('permission:project-portal-projects-update');
            Route::post('/{projectId}/accounts/{accountId}/password', [ProjectAccountController::class, 'resetPassword'])
                ->middleware('permission:project-portal-projects-update');
            Route::post('/{projectId}/accounts/{accountId}/invite', [ProjectAccountController::class, 'invite'])
                ->middleware('permission:project-portal-projects-update');
            // Sign the account out of every device (password stays).
            Route::post('/{projectId}/accounts/{accountId}/sessions/end', [ProjectAccountController::class, 'endSessions'])
                ->middleware('permission:project-portal-projects-update');
            Route::delete('/{projectId}/accounts/{accountId}', [ProjectAccountController::class, 'destroy'])
                ->middleware('permission:project-portal-projects-update');

            // ── Checkpoints (nested under a project) ──────────────────
            Route::post('/{projectId}/checkpoints', [ProjectController::class, 'storeCheckpoint'])
                ->middleware('permission:project-portal-projects-update');
            Route::put('/{projectId}/checkpoints/order', [ProjectController::class, 'reorderCheckpoints'])
                ->middleware('permission:project-portal-projects-update');
            Route::put('/{projectId}/checkpoints/{checkpointId}', [ProjectController::class, 'updateCheckpoint'])
                ->middleware('permission:project-portal-projects-update');
            Route::delete('/{projectId}/checkpoints/{checkpointId}', [ProjectController::class, 'destroyCheckpoint'])
                ->middleware('permission:project-portal-projects-update');
        });

        // ── project-portal/project-threads────────────────────────────────────────────
        Route::prefix('project-threads')->group(function () {
            Route::get('/',    [ProjectThreadController::class, 'index'])
                ->middleware('permission:project-portal-projects-view');
            Route::get('/{id}', [ProjectThreadController::class, 'show'])
                ->middleware('permission:project-portal-projects-view');
            Route::post('/{threadId}/reply', [ProjectThreadController::class, 'reply'])
                ->middleware('permission:project-portal-projects-update');
            Route::put('/{threadId}/status', [ProjectThreadController::class, 'updateStatus'])
                ->middleware('permission:project-portal-projects-update');
            Route::put('/{threadId}/assignee', [ProjectThreadController::class, 'assign'])
                ->middleware('permission:project-portal-projects-update');
            Route::get('/{threadId}/messages', [ProjectThreadController::class, 'olderMessages'])
                ->middleware('permission:project-portal-projects-view');
            // New messages of an open thread - polled by the admin page every 15 s.
            Route::get('/{threadId}/new-messages', [ProjectThreadController::class, 'newMessages'])
                ->middleware('permission:project-portal-projects-view');
        });
    });
});
