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
 * @dependencies
 * - App\Http\Controllers\Api\AuditLogController: index / show / scope.
 * - AccountAuthority::isSysadmin(), LogDataExport::MODULE.
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Api\AuditLogController;
use App\Http\Middleware\LogDataExport;
use App\Models\Core\CoreLog;
use App\Models\User;
use App\Support\Auth\AccountAuthority;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class CoreLogController extends AuditLogController
{
    /** @description Modules whose rows only the sysadmin reads. */
    public const SYSADMIN_ONLY_MODULES = ['CoreSystemStatus'];

    /** @description Export rows of these API paths only the sysadmin reads (their description). */
    public const SYSADMIN_ONLY_EXPORTS = ['% from api/core/system-status%'];

    /** @description Model of core_logs. */
    protected function model(): string
    {
        return CoreLog::class;
    }

    /** @description See AuditLogController::scope() and the class description. */
    protected function scope(Builder $query, Request $request): void
    {
        $user = $request->user();
        if ($user instanceof User && AccountAuthority::isSysadmin($user)) {
            return;
        }

        $query->where(fn (Builder $q) => $q->whereNull('module')->orWhereNotIn('module', self::SYSADMIN_ONLY_MODULES));
        foreach (self::SYSADMIN_ONLY_EXPORTS as $pattern) {
            $query->whereNot(fn (Builder $q) => $q->where('module', LogDataExport::MODULE)->where('description', 'like', $pattern));
        }
    }
}
