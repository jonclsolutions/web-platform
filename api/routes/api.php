<?php

/**
 * @file api.php
 * @path routes/api.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description API endpoints of the core (sign-in, accounts, roles, settings, calendar, logs,
 * languages and translations, legal documents, attachments) - public and protected. The
 * endpoints of the applications (web, e-shop, project portal) are in app/Apps/<App>/routes.php,
 * loaded near the end of this file from the registry (config/apps.php).
 * @security-note (2026-10-23) Removed the `@TEMP-DEBUG` unprotected `debug/users` route (local env
 *   only, bypassed CheckPermission - open finding #3).
 * @security-note (2026-11-30) Ids of the social links are 1-9 digits (`int $id` of the controller
 *   answered text / an overflowing number with a 500 - audit R-01).
 */

use App\Support\Auth\AuthCookies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AccountActivationController;
use App\Http\Controllers\Api\Auth\PasswordResetController;
use App\Http\Controllers\Api\Auth\PasswordConfirmationController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserPreferenceController;
use App\Http\Controllers\Api\UserAvatarController;
use App\Http\Controllers\Api\KnowledgeBaseController;
use App\Http\Controllers\Api\TranslationController;
use App\Support\Apps\AppRegistry;
use App\Http\Controllers\Api\Core\CoreRoleController;
use App\Http\Controllers\Api\Core\CorePermissionController;
use App\Http\Controllers\Api\Core\CoreSecurityEventController;
use App\Http\Controllers\Api\Core\CoreSecuritySettingController;
use App\Http\Controllers\Api\Core\CoreRetentionSettingController;
use App\Http\Controllers\Api\Legal\CookieConsentController;
use App\Http\Controllers\Api\Legal\DocumentSectionController;
use App\Http\Controllers\Api\Legal\LegalDocumentController;
use App\Http\Controllers\Api\Legal\SiteConfigurationController;
use App\Http\Controllers\Api\Legal\DocumentTypeController;
use App\Http\Controllers\Api\Core\CoreExternalLinkController;
use App\Http\Controllers\Api\Core\CoreLanguageController;
use App\Http\Controllers\Api\Core\CoreLogController;
use App\Http\Controllers\Api\Core\CoreMediaController;
use App\Http\Controllers\Api\Core\CoreEmbedController;
use App\Http\Controllers\Api\Core\CoreAppStatusController;
use App\Http\Controllers\Api\Core\CoreReleaseController;
use App\Http\Controllers\Api\Core\CoreSupportController;
use App\Http\Controllers\Api\Core\CoreSystemStatusController;
use App\Http\Controllers\Api\AttachmentDownloadController;
use App\Http\Controllers\Api\UploadRulesController;
use App\Http\Controllers\Api\CspReportController;
use App\Http\Controllers\Api\VersionController;
use App\Models\Core\CoreSecurityEvent;
use App\Http\Controllers\Api\Core\CoreAgendaController;
use App\Http\Controllers\Api\Core\CoreDashboardController;
use App\Http\Controllers\Api\Core\CoreNotificationController;
use App\Http\Controllers\Api\Core\CoreCalendarEventController;
use App\Http\Controllers\Api\Core\CoreEmailAccessPolicyController;
use App\Http\Controllers\Api\Core\CoreRecordHistoryController;
use App\Http\Controllers\Api\Core\CoreRealtimeController;
use App\Http\Controllers\Api\Legal\PageTitleController;

/*
|--------------------------------------------------------------------------
| LANGUAGES — public access (frontend does not require a token)
|--------------------------------------------------------------------------
| Only GET for language lists and translations — no mutations without authorization.
| `throttle:600,1,public-read` (audit of the public part 2026-11, VP-11): one shared per-IP bucket of
| the public reads (languages, translations, legal documents, statuses) - a page load needs 10-20
| of them (an office behind one address several times that), a flood from one address is stopped
| before it reaches the database.
*/
Route::middleware('throttle:600,1,public-read')->group(function () {
    Route::get('languages', [TranslationController::class, 'getAllLanguages']);
    Route::get('languages/{module}', [TranslationController::class, 'getLanguages'])
        ->where('module', TranslationController::MODULE_PATTERN);
    Route::get('translations/{module}/{lang}', [TranslationController::class, 'show'])
        ->where(['module' => TranslationController::MODULE_PATTERN, 'lang' => TranslationController::LANG_PATTERN]);
});

// Attachment rules of every upload (allowed types, limits) - the same AttachmentPolicy the
// requests validate with; the frontend uses it for the file picker and the hints.
Route::get('upload-rules', [UploadRulesController::class, 'index'])->middleware('throttle:600,1,public-read');

// Violation reports of the Content-Security-Policy of the SPA (report-uri in deploy/docker/Caddyfile).
Route::post('csp-report', [CspReportController::class, 'store'])->middleware('throttle:20,1,csp-report');

// Release of the running code - checked by the deploy smoke test (deploy/docker, APP_VERSION).
Route::get('version', VersionController::class)->middleware('throttle:60,1,version');

/*
|--------------------------------------------------------------------------
| PUBLIC LEGAL DOCUMENTS AND CONFIGURATION
|--------------------------------------------------------------------------
*/
// Release notes of an application that publishes them (AppManifest::publicChangelog(), else 404).
Route::get('public/releases/{app}', [CoreReleaseController::class, 'publicIndex'])
    ->where('app', '[a-z0-9-]+')->middleware('throttle:600,1,public-read');

Route::prefix('public/legal')->middleware('throttle:600,1,public-read')->group(function () {
    Route::get('/config',      [SiteConfigurationController::class, 'publicShow']);
    Route::get('/page-titles', [PageTitleController::class, 'publicIndex']);
    Route::get('/{slug}',      [DocumentSectionController::class, 'publicShow']);
});
// The document as a PDF - drawn on every request, so with a limit of its own.
Route::get('public/legal/{slug}/pdf', [DocumentSectionController::class, 'publicPdf'])
    ->where('slug', '[a-z0-9-]+')->middleware('throttle:10,1,public-legal-pdf');

/*
|--------------------------------------------------------------------------
| ACCOUNT ACTIVATION — public, token-based (account created by an admin without a password)
|--------------------------------------------------------------------------
*/
Route::prefix('account-activation')->group(function () {
    Route::get('/{token}',  [AccountActivationController::class, 'show'])
        ->middleware('throttle:20,1,account-activation-show');
    Route::post('/{token}', [AccountActivationController::class, 'activate'])
        ->middleware('throttle:10,1,account-activation-activate');
});

/*
|--------------------------------------------------------------------------
| Authentication (public)
|--------------------------------------------------------------------------
*/
Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:login');

Route::post('/login/verify-2fa', [AuthController::class, 'verifyTwoFactor'])
    ->middleware('throttle:10,1,login-verify-2fa');

Route::post('/login/resend-2fa', [AuthController::class, 'resendTwoFactor'])
    ->middleware('throttle:login-2fa-resend');

// The refresh token comes ONLY from its HttpOnly cookie (AuthCookies) - one per account signed in
// in the browser (`jsw_refresh_{slot}`, header X-Session-Slot); their Path is this route.
Route::post('/refresh', [AuthController::class, 'refresh'])
    ->name(AuthCookies::REFRESH_ROUTE)
    ->middleware('throttle:30,1,auth-refresh');
// Accounts remembered in this browser (login page: "Continue as ..."), under the cookie Path.
Route::post('/refresh/accounts', [AuthController::class, 'rememberedAccounts'])
    ->middleware('throttle:30,1,auth-accounts');

/*
|--------------------------------------------------------------------------
| Password reset (public) — request the link and set the new password
|--------------------------------------------------------------------------
| IP throttle against brute force / enumeration; audit log in core_logs.
*/
Route::post('/forgot-password', [PasswordResetController::class, 'forgotPassword'])
    ->middleware('throttle:5,1,password-forgot');
Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])
    ->middleware('throttle:10,1,password-reset');

// Media of the public pages changed in the admin (AppManifest::mediaSlots()) - what a page shows
// instead of its default files; read by the website / e-shop (public, no personal data).
Route::get('public/media/{module}', [CoreMediaController::class, 'publicIndex'])
    ->where('module', '[a-z][a-z0-9-]{0,39}')
    ->middleware('throttle:120,1,public-media');

// Embedded parts placed at the end of the public pages of an application (EmbedRegistry) - paths
// of the site and their titles (public, no personal data).
Route::get('public/embeds/{module}', [CoreEmbedController::class, 'publicIndex'])
    ->where('module', '[a-z][a-z0-9-]{0,39}')
    ->middleware('throttle:120,1,public-embeds');

// Cookie consent record (GDPR Art. 7(1), VT-12) - anonymous (random consent id, no IP / user
// agent stored); sent by the cookie bar on every decision. Not behind web.active: the bar is
// also shown by the e-shop.
Route::post('cookie-consents', [CookieConsentController::class, 'store'])
    ->middleware('throttle:20,1,cookie-consent');

/*
|--------------------------------------------------------------------------
| ATTACHMENT DOWNLOAD / VIEW — signed URLs only
|--------------------------------------------------------------------------
| `throttle:1200,1,signed-files`: one per-IP bucket of every signed file of the API (attachments,
| profile photos, files of JS Creator) - a list of thumbnails asks for many at once, an office
| behind one address several times that; a flood from one address still stops before the disk.
*/
Route::get('/attachments/download/{path}', [AttachmentDownloadController::class, 'download'])
    ->where('path', '.*')
    ->middleware(['signed', 'throttle:1200,1,signed-files'])
    ->name('attachments.download');

Route::get('/attachments/view/{path}', [AttachmentDownloadController::class, 'view'])
    ->where('path', '.*')
    ->middleware(['signed', 'throttle:1200,1,signed-files'])
    ->name('attachments.view');

// Profile photo of an admin account (UserAvatar::url) - signed URL only, so <img> needs no token;
// relative signature (the URL is relative, see UserAvatar::url).
Route::get('/users/{id}/avatar', [UserAvatarController::class, 'show'])
    ->middleware(['signed:relative', 'throttle:1200,1,signed-files'])
    ->name('users.avatar');

/*
|--------------------------------------------------------------------------
| Protected Routes (auth:sanctum + rate limit)
|--------------------------------------------------------------------------
| @note `throttle:300,1` needs no prefix: for a LOGGED-IN user the throttle signature is the
| user_id, not the IP, so it is separate from the public buckets above; auth:sanctum runs
| BEFORE the throttle.
*/
Route::middleware(['auth:sanctum', 'throttle:300,1'])->group(function () {

    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user',    [AuthController::class, 'user']);
    // Instant updates (backlog B-02): the connection of this session and the authorization of its
    // one channel - no permission, every admin listens to its own session (CoreRealtimeController).
    Route::get('/realtime', [CoreRealtimeController::class, 'config'])->middleware('throttle:60,1,realtime-config');
    Route::post('/realtime/auth', [CoreRealtimeController::class, 'auth'])->middleware('throttle:60,1,realtime-auth');
    // Media of the public pages of an application (Texts → Media, the visual editor) - the
    // permissions of the application are checked by the controller (module from the address).
    Route::prefix('media/{module}')
        ->where(['module' => '[a-z][a-z0-9-]{0,39}', 'slot' => '[a-z0-9_]+(\.[a-z0-9_]+)*'])
        ->group(function () {
            Route::get('/', [CoreMediaController::class, 'index']);
            Route::post('/{slot}', [CoreMediaController::class, 'store'])->middleware('throttle:30,1,media-upload');
            Route::delete('/{slot}', [CoreMediaController::class, 'destroy']);
        });

    // Embedded parts of other applications placed on the pages of a host application (the
    // permissions of the host are checked by the controller - module from the address).
    Route::get('/embeds/{module}', [CoreEmbedController::class, 'index'])->where('module', '[a-z][a-z0-9-]{0,39}');
    Route::put('/embeds/{module}', [CoreEmbedController::class, 'update'])->where('module', '[a-z][a-z0-9-]{0,39}')
        ->middleware('throttle:30,1,embeds-update');

    // Display preferences of the own account (colour mode of the administration) - no permission,
    // always the signed-in account.
    Route::put('/user/preferences', [UserPreferenceController::class, 'update'])
        ->middleware('throttle:30,1,user-preferences');
    // Step-up confirmation of the own password for one sensitive operation (sysadmin accounts,
    // e-mail access policy) - see App\Traits\RequiresPasswordConfirmation (2026-10-26).
    Route::post('/confirm-password', [PasswordConfirmationController::class, 'confirm'])
        ->middleware('throttle:20,1,password-confirmation');

    // Internal manual (Knowledge Base) - every signed-in user, content filtered by the permissions.
    Route::get('/knowledge-base', [KnowledgeBaseController::class, 'index']);
    // search of the manual (only the pages / sections of the user's permissions)
    Route::get('/knowledge-base/search', [KnowledgeBaseController::class, 'search'])->middleware('throttle:120,1,knowledge-base-search');
    Route::get('/knowledge-base/pages/{id}', [KnowledgeBaseController::class, 'show'])
        ->where('id', '[a-z0-9-]{1,80}');

        // Any application's translation permission lets the request in; TranslationController then
        // checks the permission of the module of the URL (only the sysadmin when none is registered).
        $translationPermission = 'permission:' . (implode('|', AppRegistry::translationPermissions()) ?: 'sysadmin-only');
        Route::post('/save_translations/{module}', [TranslationController::class, 'save'])
            ->where('module', TranslationController::MODULE_PATTERN)
            ->middleware($translationPermission);

    // core.page: nothing to choose when the repository is only in Czech (config/core_pages.php).
    Route::prefix('languages')->middleware(['core.page:languages', $translationPermission])
        ->where(['module' => TranslationController::MODULE_PATTERN, 'code' => TranslationController::LANG_PATTERN])
        ->group(function () {
            Route::post('/{module}',     [TranslationController::class, 'saveLanguages']);
            // what the languages still lack - a language is switched on only when complete
            Route::get('/{module}/completeness', [TranslationController::class, 'completeness']);
            Route::delete('/{module}/{code}',    [TranslationController::class, 'destroyLanguage']);
        });

    /*
    |----------------------------------------------------------------------
    | CORE
    |----------------------------------------------------------------------
    */
    Route::prefix('core')->group(function () {

        // Status of the applications (core/apps): no page permission - only the applications of
        // the user's tab permissions are returned (CoreAppStatusController).
        Route::get('/apps/status', [CoreAppStatusController::class, 'index'])->middleware('throttle:60,1,core-apps-status');

        // Release notes: no page permission - the core and the applications of the user's tab
        // permissions (CoreReleaseController).
        Route::get('/releases', [CoreReleaseController::class, 'index'])->middleware('throttle:60,1,core-releases');

        // Agenda of the admin calendar (core/calendar): no page permission - every source is
        // filtered by the user's permissions inside (CoreAgendaController).
        Route::get('/agenda', [CoreAgendaController::class, 'index'])->middleware(['core.page:calendar', 'throttle:60,1,core-agenda']);
        // Shared data of the module dashboards (metrics over time, matters that need attention):
        // no page permission - every metric / item is filtered by the user's permissions inside
        // (CoreDashboardController). A dashboard asks again every minute while it is visible.
        Route::get('/dashboard/trends', [CoreDashboardController::class, 'trends'])->middleware('throttle:60,1,core-dashboard-trends');
        Route::get('/dashboard/attention', [CoreDashboardController::class, 'attention'])->middleware('throttle:60,1,core-dashboard-attention');
        // Notifications of the administration (side menu numbers): no page permission - every
        // kind is filtered by the user's permissions inside, marks are the user's own
        // (CoreNotificationController). Asked every minute while an admin page is visible.
        Route::get('/notifications', [CoreNotificationController::class, 'index'])->middleware('throttle:60,1,core-notifications');
        Route::post('/notifications/seen', [CoreNotificationController::class, 'seen'])->middleware('throttle:60,1,core-notifications-seen');
        // History of a record (issue #82): no route permission - the rule of the record's detail is
        // checked inside (RecordHistory type: permission / own account / scope), an unreadable
        // record answers 404 like its detail (CoreRecordHistoryController).
        Route::get('/record-history/{type}/{id}', [CoreRecordHistoryController::class, 'index'])
            ->where(['type' => '[a-z][a-z0-9_]{1,59}', 'id' => '[0-9]{1,19}'])
            ->middleware('throttle:120,1,core-record-history');
        // Own personal events of the calendar (scoped to the owner, no permission - own data);
        // core.page: 404 when the repository has no calendar (config/core_pages.php).
        Route::post('/calendar-events', [CoreCalendarEventController::class, 'store'])->middleware(['core.page:calendar', 'throttle:60,1,core-calendar-events']);
        Route::put('/calendar-events/{id}', [CoreCalendarEventController::class, 'update'])->middleware(['core.page:calendar', 'throttle:60,1,core-calendar-events']);
        Route::delete('/calendar-events/{id}', [CoreCalendarEventController::class, 'destroy'])->middleware(['core.page:calendar', 'throttle:60,1,core-calendar-events']);

        // Read only - every row of the log is written by the server itself (LogsActivity,
        // DatabaseLogHandler, LogDataExport); there is no write endpoint.
        Route::prefix('logs')->group(function () {
            // Own permission, not the Core tab: the log holds e-mail and IP addresses of every account.
            Route::get('/',     [CoreLogController::class, 'index'])
                ->middleware('permission:core-logs-view');
            Route::get('/{id}', [CoreLogController::class, 'show'])
                ->middleware('permission:core-logs-view');
        });

        // ── core/security_events ────────────────────────────────────────────
        Route::prefix('security_events')->group(function () {
            Route::get('/stats', [CoreSecurityEventController::class, 'stats'])
                ->middleware('permission:core-security-view');
            // Who tries what (issue #84): one IP / account, top actors, paths, agents, networks.
            Route::get('/actor', [CoreSecurityEventController::class, 'actor'])
                ->middleware('permission:core-security-view');
            Route::get('/overview', [CoreSecurityEventController::class, 'overview'])
                ->middleware('permission:core-security-view');
            // The sample of a request - the sysadmin only, every view logged (issue #84).
            Route::get('/{id}/payload', [CoreSecurityEventController::class, 'payload'])
                ->middleware('sysadmin');
            Route::delete('/purge', [CoreSecurityEventController::class, 'purge'])
                ->middleware('permission:core-security-delete');
            Route::get('/',      [CoreSecurityEventController::class, 'index'])
                ->middleware('permission:core-security-view');
            Route::get('/{id}',  [CoreSecurityEventController::class, 'show'])
                ->middleware('permission:core-security-view');
            Route::put('/{id}',  [CoreSecurityEventController::class, 'update'])
                ->middleware('permission:core-security-update');
            Route::patch('/{id}', [CoreSecurityEventController::class, 'update'])
                ->middleware('permission:core-security-update');
            Route::delete('/{id}', [CoreSecurityEventController::class, 'destroy'])
                ->middleware('permission:core-security-delete');
        });

        // ── core/security_settings ──────────────────────────────────────────
        Route::prefix('security_settings')->group(function () {
            Route::get('/',  [CoreSecuritySettingController::class, 'show'])
                ->middleware('permission:core-security-view');
            // How many records a (shorter) retention would delete now - nothing changes.
            Route::get('/impact', [CoreSecuritySettingController::class, 'impact'])
                ->middleware('permission:core-security-view');
            Route::put('/', [CoreSecuritySettingController::class, 'update'])
                ->middleware('permission:core-security-update');
        });

        // ── core/retention_settings (GDPR storage limitation, VT-10) ──────────
        // Periods of the personal data + an immediate run of the daily `retention:purge`.
        Route::prefix('retention_settings')->group(function () {
            Route::get('/', [CoreRetentionSettingController::class, 'index'])
                ->middleware('permission:core-legal-config-view');
            // How many audit log rows a period would delete (shown before a shorter one / the purge).
            Route::get('/impact', [CoreRetentionSettingController::class, 'impact'])
                ->middleware('permission:core-legal-config-view');
            Route::put('/', [CoreRetentionSettingController::class, 'update'])
                ->middleware('permission:core-legal-config-update');
            Route::post('/purge', [CoreRetentionSettingController::class, 'purge'])
                ->middleware(['throttle:5,1,retention-purge', 'permission:core-legal-config-update']);
        });

        // ── core/support ("Nahlásit chybu" of the account menu + its key) ─────────────
        Route::prefix('support')->group(function () {
            Route::get('/', [CoreSupportController::class, 'state'])
                ->middleware('permission:core-support-use');
            Route::post('/link', [CoreSupportController::class, 'link'])
                ->middleware(['permission:core-support-use', 'throttle:20,1,core-support-link']);
            Route::get('/settings', [CoreSupportController::class, 'show'])
                ->middleware('permission:core-support-manage');
            Route::put('/settings', [CoreSupportController::class, 'update'])
                ->middleware('permission:core-support-manage');
            Route::post('/test', [CoreSupportController::class, 'test'])
                ->middleware(['permission:core-support-manage', 'throttle:20,1,core-support-test']);
        });

        // ── core/email-access-policy ────────────────────────────────────────────
        Route::prefix('email-access-policy')->group(function () {
            Route::get('/',                [CoreEmailAccessPolicyController::class, 'show']);
            Route::put('/primary-domain',  [CoreEmailAccessPolicyController::class, 'updatePrimaryDomain']);
            Route::post('/rules',          [CoreEmailAccessPolicyController::class, 'storeRule']);
            Route::delete('/rules/{id}',   [CoreEmailAccessPolicyController::class, 'destroyRule']);
            // Who would lose access by a change (nothing is saved) - the admin asks before saving.
            Route::post('/impact',         [CoreEmailAccessPolicyController::class, 'impact']);
        });

        // ── core/system-status (Core → Stav systému) ────────────────────────
        // STRICTLY the sysadmin role (EnsureSysadmin, alias `sysadmin`) - no permission opens it.
        // The button "Zkontrolovat teď" has its own limit of one run a minute over all accounts
        // (CoreSystemStatusController::check); the throttle only stops a looping client.
        Route::prefix('system-status')->middleware('sysadmin')->group(function () {
            Route::get('/',              [CoreSystemStatusController::class, 'index']);
            Route::get('/runs',          [CoreSystemStatusController::class, 'hour']);
            Route::get('/runs/{id}',     [CoreSystemStatusController::class, 'show']);
            Route::post('/check',        [CoreSystemStatusController::class, 'check'])->middleware('throttle:10,1,system-check');
            Route::get('/notifications', [CoreSystemStatusController::class, 'notifications']);
            Route::put('/notifications', [CoreSystemStatusController::class, 'updateNotifications'])->middleware('throttle:30,1,system-notifications');
        });

        // ── core/users ────────────────────────────────────────────────────
        // {id} routes pass 'selfParam' => id (CheckPermission) - the own account
        // (personal info page) is reachable without core-administrators-*.
        //
        // No bulk delete / import for core/users on purpose: UserController::destroy() protects the
        // sysadmin (no deleting yourself, only a sysadmin deletes a sysadmin) - a bulkDestroy() would
        // have to repeat that exactly; an import would have to hash passwords and assign roles - both
        // need a security review first.
        //
        Route::prefix('users')->group(function () {
            Route::delete('/force-delete-all', [UserController::class, 'forceDeleteAllTrashed'])
                ->middleware('permission:core-administrators-delete');

            Route::get('/',    [UserController::class, 'index'])
                ->middleware('permission:core-administrators-view');
            Route::post('/',   [UserController::class, 'store'])
                ->middleware('permission:core-administrators-create');
            Route::get('/{id}', [UserController::class, 'show'])
                ->middleware('permission:core-administrators-view,id');
            Route::put('/{id}', [UserController::class, 'update'])
                ->middleware('permission:core-administrators-update,id');
            Route::patch('/{id}', [UserController::class, 'update'])
                ->middleware('permission:core-administrators-update,id');
            Route::put('/{id}/change-password', [UserController::class, 'changePassword'])
                ->middleware('permission:core-administrators-update,id');
            Route::post('/{id}/avatar', [UserAvatarController::class, 'store'])
                ->middleware(['permission:core-administrators-update,id', 'throttle:20,1,user-avatar']);
            Route::delete('/{id}/avatar', [UserAvatarController::class, 'destroy'])
                ->middleware('permission:core-administrators-update,id');
            Route::post('/{id}/resend-activation', [UserController::class, 'resendActivation'])
                ->middleware('permission:core-administrators-update');
            // A link to a new password chosen by the owner (nobody sets another account's password).
            Route::post('/{id}/send-password-reset', [UserController::class, 'sendPasswordReset'])
                ->middleware('permission:core-administrators-update');
            Route::post('/{id}/restore', [UserController::class, 'restore'])
                ->middleware('permission:core-administrators-delete');
            Route::delete('/{id}', [UserController::class, 'destroy'])
                ->middleware('permission:core-administrators-delete');
        });

        // Roles and permissions are READ by the sysadmin and the account managers (the role and
        // the extra permissions of an account - core/administrators); nobody else sees who may do
        // what (2026-11). The sysadmin passes every permission check.
        $roleReaders = 'permission:core-administrators-view|core-administrators-create|core-administrators-update';
        Route::get('/permissions', [CorePermissionController::class, 'index'])->middleware($roleReaders);

        // core/roles - changes are sysadmin-only (the role_name === 'sysadmin' check in
        // CoreRoleController) and creating, deleting and changing permissions need the password
        // confirmed (step-up). No bulk delete and no trash: a deleted role is gone (it has no users).
        Route::prefix('roles')->group(function () use ($roleReaders) {
            Route::get('/',                 [CoreRoleController::class, 'index'])->middleware($roleReaders);
            Route::post('/',                [CoreRoleController::class, 'store']);
            Route::get('/{id}',             [CoreRoleController::class, 'show'])->middleware($roleReaders);
            Route::put('/{id}',             [CoreRoleController::class, 'update']);
            Route::put('/{id}/permissions', [CoreRoleController::class, 'syncPermissions']);
            Route::delete('/{id}',          [CoreRoleController::class, 'destroy']);
        });

        // ── core/languages ───────────────────────────────────────────────
        // The central languages (LanguageCatalog): the applications only choose from them
        // (languages/{module}); a deleted language goes from every application and the core content.
        Route::prefix('languages')->middleware('core.page:languages')->where(['code' => '[a-z]{2}'])->group(function () {
            Route::get('/', [CoreLanguageController::class, 'index'])
                ->middleware('permission:core-languages-view');
            Route::post('/', [CoreLanguageController::class, 'store'])
                ->middleware('permission:core-languages-create');
            Route::put('/{code}', [CoreLanguageController::class, 'update'])
                ->middleware('permission:core-languages-update');
            Route::post('/{code}/icon', [CoreLanguageController::class, 'icon'])
                ->middleware('permission:core-languages-update');
            Route::delete('/{code}', [CoreLanguageController::class, 'destroy'])
                ->middleware('permission:core-languages-delete');
        });

        // ── core/external_links ──────────────────────────────────────────
        // No bulk delete on purpose - destroy() is scoped to the owner
        // ($request->user()->externalLinks()); a bulkDestroy() must use the SAME scope, otherwise
        // foreign links could be deleted by guessing IDs.
        Route::prefix('external_links')->group(function () {
            Route::delete('/force-delete-all', [CoreExternalLinkController::class, 'forceDeleteAllTrashed'])
                ->middleware('permission:core-external-links-delete');
            Route::get('/',      [CoreExternalLinkController::class, 'index'])
                ->middleware('permission:core-external-links-view');
            Route::post('/',     [CoreExternalLinkController::class, 'store'])
                ->middleware('permission:core-external-links-create');
                  Route::post('/bulk-delete', [CoreExternalLinkController::class, 'bulkDestroy'])
        ->middleware('permission:core-external-links-delete');
            Route::get('/{id}',  [CoreExternalLinkController::class, 'show'])
                ->middleware('permission:core-external-links-view');
            Route::put('/{id}',  [CoreExternalLinkController::class, 'update'])
                ->middleware('permission:core-external-links-update');
            Route::patch('/{id}', [CoreExternalLinkController::class, 'update'])
                ->middleware('permission:core-external-links-update');
            Route::post('/{id}/restore', [CoreExternalLinkController::class, 'restore'])
                ->middleware('permission:core-external-links-delete');
            Route::delete('/{id}', [CoreExternalLinkController::class, 'destroy'])
                ->middleware('permission:core-external-links-delete');
        });

    });

    /*
    |----------------------------------------------------------------------
    | LEGAL — managed on the core/edit-legal page (GDPR / TOS / cookies)
    |----------------------------------------------------------------------
    */
Route::prefix('legal')->group(function () {

    Route::get('document-types', [DocumentTypeController::class, 'index'])
        ->middleware('permission:core-legal-documents-view');

    Route::prefix('document-sections')->group(function () {
        Route::get('/',       [DocumentSectionController::class, 'index'])
            ->middleware('permission:core-legal-documents-view');
        Route::post('/',      [DocumentSectionController::class, 'store'])
            ->middleware('permission:core-legal-documents-create');
        Route::get('/{id}',   [DocumentSectionController::class, 'show'])
            ->middleware('permission:core-legal-documents-view');
        Route::put('/{id}',   [DocumentSectionController::class, 'update'])
            ->middleware('permission:core-legal-documents-update');
        Route::delete('/{id}', [DocumentSectionController::class, 'destroy'])
            ->middleware('permission:core-legal-documents-delete');
        // order of the sections - in every language
        Route::post('/{id}/move', [DocumentSectionController::class, 'move'])
            ->middleware('permission:core-legal-documents-update');
    });

    // Published versions: state of a document + language, publishing, the archive.
    Route::prefix('documents/{typeId}')->whereNumber('typeId')->group(function () {
        Route::get('/status',   [LegalDocumentController::class, 'status'])
            ->middleware('permission:core-legal-documents-view');
        Route::post('/publish', [LegalDocumentController::class, 'publish'])
            ->middleware('permission:core-legal-documents-update');
    });
    Route::get('document-versions/{id}', [LegalDocumentController::class, 'version'])
        ->whereNumber('id')->middleware('permission:core-legal-documents-view');
    Route::get('document-versions/{id}/pdf', [LegalDocumentController::class, 'pdf'])
        ->whereNumber('id')->middleware(['throttle:30,1,legal-pdf', 'permission:core-legal-documents-view']);

    Route::prefix('config')->group(function () {
        Route::get('/',              [SiteConfigurationController::class, 'index'])
            ->middleware('permission:core-legal-config-view');
        Route::put('/settings',      [SiteConfigurationController::class, 'updateSettings'])
            ->middleware('permission:core-legal-config-update');

        Route::post('/social',       [SiteConfigurationController::class, 'storeSocial'])
            ->middleware('permission:core-legal-config-create');
        Route::put('/social/{id}',   [SiteConfigurationController::class, 'updateSocial'])->where('id', '[0-9]{1,9}')
            ->middleware('permission:core-legal-config-update');
        Route::delete('/social/{id}', [SiteConfigurationController::class, 'destroySocial'])->where('id', '[0-9]{1,9}')
            ->middleware('permission:core-legal-config-delete');
        Route::post('/social/{id}',  [SiteConfigurationController::class, 'updateSocial'])->where('id', '[0-9]{1,9}')
            ->middleware('permission:core-legal-config-update');
    });
});
});

/*
|--------------------------------------------------------------------------
| APPLICATIONS — the routes of every registered application (config/apps.php)
|--------------------------------------------------------------------------
| Each application keeps its public and protected routes in app/Apps/<App>/routes.php (same
| `api` prefix and middleware group as this file); a removed application has none.
*/
foreach (AppRegistry::apps() as $application) {
    if ($routesFile = $application->routesFile()) {
        require $routesFile;
    }
}

/*
|--------------------------------------------------------------------------
| SCANNING / PROBING DETECTION — MUST stay at the very end of the file
|--------------------------------------------------------------------------
|
| Typical pattern of automated vulnerability scanning. `throttle:30,1` protects the fallback
| route itself from becoming a load source (CoreSecurityEvent::record() is bucketed, the HTTP
| answer still has a cost). The route never has a logged-in user, so it is always recorded.
*/
Route::fallback(function (Request $request) {
    CoreSecurityEvent::record(
        'scan_probe',
        'warning',
        $request->ip(),
        CoreSecurityEvent::contextFromRequest($request)
    );

    return response()->json(['message' => 'Not Found.'], 404);
})->middleware('throttle:30,1,scan-probe');
