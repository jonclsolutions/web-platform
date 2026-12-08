<?php
/**
 * @file CoreLogController.php
 * @path app/Http/Controllers/Api/Core/CoreLogController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Read access to the system-wide audit log (core_logs) - authentication
 * events, user/role/permission management, legal document changes, core site settings. The
 * endpoints are shared by AuditLogController; this class names the model and hides the rows of
 * the system status from accounts without the sysadmin role.
 * @note The system status is for the sysadmin role only, without exceptions - also its traces in
 *   the log: the rows of the module CoreSystemStatus (a check run by hand, the own choice of its
 *   e-mails) and the export rows of its reports (module Export, "... from api/core/system-status
 *   ..."). An account with core-logs-view but without the role never gets them - not in the
 *   list, an export, a chart, the dashboard nor the detail (404).
 * @note The same for every sysadmin-only application (AppManifest::sysadminOnly(), e.g. JS
 *   Servery): its traces in the core log - the password confirmations of its operations (scope
 *   `<id>-…`, module Auth) and the export rows of its endpoints.
 * @dependencies
 * - App\Http\Controllers\Api\AuditLogController: index / show / scope.
 * - AccountAuthority::isSysadmin(), LogDataExport::MODULE, AppRegistry (sysadmin-only applications).
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Api\AuditLogController;
use App\Http\Middleware\LogDataExport;
use App\Models\Core\CoreLog;
use App\Models\User;
use App\Support\Apps\AppRegistry;
use App\Support\Auth\AccountAuthority;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class CoreLogController extends AuditLogController
{
    /** @description Modules whose rows only the sysadmin reads. */
    public const SYSADMIN_ONLY_MODULES = ['CoreSystemStatus'];

    /** @description Export rows of these API paths only the sysadmin reads (their description). */
    public const SYSADMIN_ONLY_EXPORTS = ['% from api/core/system-status%'];

    /** @description Module of the password confirmations (PasswordConfirmationController). */
    public const AUTH_MODULE = 'Auth';

    /** @description Model of core_logs. */
    protected function model(): string
    {
        return CoreLog::class;
    }

    /** @description See AuditLogController::scope() and the class description. */
    protected function scope(Builder $query, Request $request): void
    {
        self::restrictForViewer($query, $request->user());
    }

    /**
     * @description Hides the rows only the sysadmin reads (the class description) from any other
     *   account - the list of this controller and the log metrics of the core dashboard
     *   (CoreDashboardSource) narrow their query the same way.
     * @param Builder $query Query of core_logs.
     * @param mixed $user The signed-in account (null / not a User = no sysadmin).
     * @return void
     */
    public static function restrictForViewer(Builder $query, mixed $user): void
    {
        if ($user instanceof User && AccountAuthority::isSysadmin($user)) {
            return;
        }

        $query->where(fn (Builder $q) => $q->whereNull('module')->orWhereNotIn('module', self::SYSADMIN_ONLY_MODULES));
        foreach (self::SYSADMIN_ONLY_EXPORTS as $pattern) {
            $query->whereNot(fn (Builder $q) => $q->where('module', LogDataExport::MODULE)->where('description', 'like', $pattern));
        }
        foreach (AppRegistry::installed() as $app) {
            if (!$app->sysadminOnly()) {
                continue;
            }
            $id = $app->id();
            $query->whereNot(fn (Builder $q) => $q->where('module', LogDataExport::MODULE)->where('description', 'like', "% from api/{$id}/%"));
            $query->whereNot(fn (Builder $q) => $q->where('module', self::AUTH_MODULE)->where('description', 'like', "%'{$id}-%"));
        }
    }
}
