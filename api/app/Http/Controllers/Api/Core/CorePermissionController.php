<?php
/**
 * @file CorePermissionController.php
 * @path app/Http/Controllers/Api/Core/CorePermissionController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Read-only listing of all available system permissions, used to render the
 *              permission matrix (rows) on the role management page. Permissions themselves
 *              are seeded/managed directly in the database, not through this API.
 * @note Readable by the sysadmin and the account managers (core-administrators-view / create /
 *   update - the extra permissions of an account), routes/api.php. Every row carries
 *   `sensitive` (CorePermission::isSensitive()).
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Controller;
use App\Models\Core\CorePermission;
use App\Support\Apps\AppRegistry;
use App\Support\CorePages;
use Illuminate\Http\JsonResponse;

class CorePermissionController extends Controller
{
    /**
     * Returns all permissions, ordered by module then key, so the frontend can group them
     * into sections (Web / Shop / Core) without any extra requests.
     *
     * @return JsonResponse
     */
    public function index(): JsonResponse
    {
        $appSensitive = [];
        foreach (AppRegistry::apps() as $app) {
            array_push($appSensitive, ...$app->sensitivePermissions());
        }

        $permissions = CorePermission::query()
            ->orderBy('module')
            ->orderBy('permission_key')
            ->get(['id', 'permission_key', 'description', 'module'])
            // a switched-off core page has nothing to allow (config/core_pages.php)
            ->filter(fn (CorePermission $permission) => CorePages::allowsPermission($permission->permission_key))
            ->values()
            ->map(fn (CorePermission $permission) => [
                'id'             => $permission->id,
                'permission_key' => $permission->permission_key,
                'description'    => $permission->description,
                'module'         => $permission->module,
                'sensitive'      => CorePermission::isSensitive($permission->permission_key, $appSensitive),
            ]);

        return $this->respond($permissions);
    }
}
