<?php
/**
 * @file CoreRoleController.php
 * @path app/Http/Controllers/Api/Core/CoreRoleController.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Manages CRUD operations for user roles, including pagination for administrative tables,
 *              permission-matrix synchronization, and audit logging of all data changes.
 * @note The system role (CoreRole::PROTECTED_ROLE_NAMES - sysadmin) cannot be edited, deleted,
 *       or have its permissions changed via this controller. A role that has at least one user
 *       assigned cannot be deleted; a deleted role is gone (no trash).
 * @note Reading (index / show) is for the sysadmin and the account managers (routes/api.php);
 *       creating, deleting and changing the permissions of a role need the password confirmed
 *       (RequiresPasswordConfirmation, scopes `role:new` / `role:{id}`); a change of the
 *       permissions is logged with the added and removed keys.
 */

namespace App\Http\Controllers\Api\Core;

use App\Support\Realtime\AdminAudience;
use App\Support\Realtime\Realtime;
use App\Http\Controllers\Controller;
use App\Http\Requests\Core\CoreRole\StoreCoreRoleRequest;
use App\Http\Requests\Core\CoreRole\SyncRolePermissionsRequest;
use App\Http\Requests\Core\CoreRole\UpdateCoreRoleRequest;
use App\Http\Resources\Core\CoreRoleResource;
use App\Models\Core\CorePermission;
use App\Models\Core\CoreRole;
use App\Models\Core\CoreLog;
use App\Traits\LogsActivity;
use App\Traits\RequiresPasswordConfirmation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\History\RecordHistory;

class CoreRoleController extends Controller
{
    use LogsActivity;
    use RequiresPasswordConfirmation;

    /** @description Largest page of the role list. */
    private const MAX_PER_PAGE = 100;

    /** @description Most permission keys named per direction in the audit log (the rest is counted). */
    private const LOG_KEYS_LIMIT = 40;

    /**
     * @description Role name required of the ACTOR (not the role being edited) for every
     * mutating action on this controller. Must match
     * `UserController::SYSADMIN_ROLE_NAME`.
     */
    private const SYSADMIN_ROLE_NAME = 'sysadmin';

    /**
     * Retrieves a list of roles for the administrative interface.
     * Supports `no_pagination=true` for the permission-matrix UI, which needs all roles at once.
     * @note `per_page` 1-100; the search is a plain text (`%` / `_` match themselves, max 100 chars).
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(self::MAX_PER_PAGE, (int) $request->input('per_page', 15)));
        $noPagination = filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN);

        $query = CoreRole::query()->withCount('users')->with('permissions');

        $search = $request->input('search');
        if (is_string($search) && trim($search) !== '') {
            // `!` escapes the wildcards - the same in MySQL / MariaDB and SQLite (tests)
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_substr(trim($search), 0, 100)) . '%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw("role_name LIKE ? ESCAPE '!'", [$like])
                  ->orWhereRaw("description LIKE ? ESCAPE '!'", [$like]);
            });
        }

        if ($noPagination) {
            $roles = $query->orderBy('id')->get();
            return $this->respond(CoreRoleResource::collection($roles));
        }

        $roles = $query->paginate($perPage);

        return $this->respondPaginated($roles, CoreRoleResource::class);
    }

    /**
     * Stores a new role entity in the database.
     * @note CRITICAL PROTECTION: only sysadmin is allowed to create new roles.
     */
    public function store(StoreCoreRoleRequest $request): JsonResponse
    {
        if (!$this->actorIsSysadmin($request)) {
            $this->logAction($request, CoreLog::class, 'create_denied', 'CoreRole', 'Denied attempt to create role - actor is not sysadmin.');
            return response()->json(['message' => 'Roles can only be managed by sysadmin.'], 403);
        }

        if ($denied = $this->requirePasswordConfirmation($request, 'role:new')) {
            return $denied;
        }

        $role = CoreRole::create($request->validated());

        $this->logAction($request, CoreLog::class, 'create', 'CoreRole', "Created role: {$role->role_name}", $role->id, 'CoreRole');

        return $this->respond(new CoreRoleResource($role->loadCount('users')->load('permissions')), 201);
    }

    /**
     * Displays a specific role entity.
     * @param int $id Route parameter is named `id`, see routes/api.php.
     */
    public function show($id): JsonResponse
    {
        $role = CoreRole::findOrFail($id);
        return $this->respond(new CoreRoleResource($role->loadCount('users')->load('permissions')));
    }

    /**
     * Updates an existing role entity (name/description/forced 2FA - permissions go through syncPermissions()).
     * Switching the forced 2FA needs the password confirmed (step-up, scope `role:{id}`).
     * @note CRITICAL PROTECTION: only sysadmin is allowed to edit roles.
     */
    public function update(UpdateCoreRoleRequest $request, $id): JsonResponse
    {
        if (!$this->actorIsSysadmin($request)) {
            $this->logAction($request, CoreLog::class, 'update_denied', 'CoreRole', "Denied attempt to update role ID {$id} - actor is not sysadmin.", (int) $id, 'CoreRole');
            return response()->json(['message' => 'Roles can only be managed by sysadmin.'], 403);
        }

        $role = CoreRole::findOrFail($id);

        if ($role->isProtected()) {
            return response()->json(['message' => 'System role cannot be modified.'], 403);
        }

        $validated = $request->validated();
        // Switching the forced 2FA changes the sign-in security of every account with the role -
        // confirmed with the password like the permissions (a rename / description does not ask).
        $twoFaChange = array_key_exists('forces_2fa', $validated) && (bool) $validated['forces_2fa'] !== (bool) $role->forces_2fa;
        if ($twoFaChange && ($refusal = $this->requirePasswordConfirmation($request, "role:{$role->id}"))) {
            return $refusal;
        }

        $role->update($validated);

        $twoFaNote = $twoFaChange ? ' (forced 2FA ' . ($role->forces_2fa ? 'on' : 'off') . ')' : '';
        $this->logAction($request, CoreLog::class, 'update', 'CoreRole', "Updated role: {$role->role_name}{$twoFaNote}", $role->id, 'CoreRole');

        return $this->respond(new CoreRoleResource($role->loadCount('users')->load('permissions')));
    }

    /**
     * Synchronizes the set of permissions assigned to a role (matrix UI "save" action).
     * @note CRITICAL PROTECTION: only sysadmin is allowed to change role permissions - this is the MOST CRITICAL
     * endpoint in the entire controller (direct path to privilege escalation).
     */
    public function syncPermissions(SyncRolePermissionsRequest $request, $id): JsonResponse
    {
        if (!$this->actorIsSysadmin($request)) {
            $this->logAction($request, CoreLog::class, 'sync_permissions_denied', 'CoreRole', "Denied attempt to change permissions of role ID {$id} - actor is not sysadmin.", (int) $id, 'CoreRole');
            return response()->json(['message' => 'Role permissions can only be managed by sysadmin.'], 403);
        }

        $role = CoreRole::findOrFail($id);

        if ($role->isProtected()) {
            return response()->json(['message' => 'Permissions of a system role cannot be modified.'], 403);
        }

        if ($denied = $this->requirePasswordConfirmation($request, "role:{$role->id}")) {
            return $denied;
        }

        $before = $role->permissions()->pluck('permission_key')->all();
        $permissions = CorePermission::whereIn('permission_key', $request->validated()['permission_keys'])
            ->get(['id', 'permission_key']);

        $role->permissions()->sync($permissions->pluck('id'));

        $after = $permissions->pluck('permission_key')->all();
        RecordHistory::noteRelation($role, 'permissions', $before, $after); // history of the role (issue #82)
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        sort($added);
        sort($removed);
        if ($added || $removed) {
            // the open tabs of its accounts reload the permissions and the menu (instant updates)
            Realtime::signal('auth.permissions.changed', [], AdminAudience::users($role->users()->pluck('users.id')->all()));
        }

        $this->logAction(
            $request,
            CoreLog::class,
            'sync_permissions',
            'CoreRole',
            "Updated role permissions: {$role->role_name} (" . count($after) . ' permissions; added: '
                . $this->keysForLog($added) . '; removed: ' . $this->keysForLog($removed) . ')',
            $role->id,
            'CoreRole'
        );

        return $this->respond(new CoreRoleResource($role->loadCount('users')->load('permissions')));
    }

    /**
     * Deletes a role entity (permanently - a role without users has nothing to restore).
     * Blocked for protected (system) roles and for any role currently assigned to a user.
     * @note CRITICAL PROTECTION: only sysadmin is allowed to delete roles.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        if (!$this->actorIsSysadmin($request)) {
            $this->logAction($request, CoreLog::class, 'delete_denied', 'CoreRole', "Denied attempt to delete role ID {$id} - actor is not sysadmin.", (int) $id, 'CoreRole');
            return response()->json(['message' => 'Roles can only be managed by sysadmin.'], 403);
        }

        $role = CoreRole::withTrashed()->findOrFail($id);

        if ($role->isProtected()) {
            return response()->json(['message' => 'System role cannot be deleted.'], 403);
        }

        $usersCount = $role->users()->count();

        if ($usersCount > 0) {
            return response()->json([
                'message' => "Role cannot be deleted - it is assigned to {$usersCount} user account(s). Please assign a different role to these users first.",
            ], 403);
        }

        if ($denied = $this->requirePasswordConfirmation($request, "role:{$role->id}")) {
            return $denied;
        }

        $role->forceDelete();

        $this->logAction($request, CoreLog::class, 'hard_delete', 'CoreRole', "Deleted role ID: $id", (int) $id, 'CoreRole');

        return response()->json(null, 204);
    }

    /**
     * @description Permission keys for the audit log: all of them up to LOG_KEYS_LIMIT, then the
     *   count of the rest.
     * @param array<int, string> $keys Keys.
     * @return string `a, b, c (+12 more)` or `none`.
     */
    private function keysForLog(array $keys): string
    {
        if ($keys === []) {
            return 'none';
        }
        $shown = implode(', ', array_slice($keys, 0, self::LOG_KEYS_LIMIT));
        $rest = count($keys) - self::LOG_KEYS_LIMIT;

        return $rest > 0 ? "{$shown} (+{$rest} more)" : $shown;
    }

    /**
     * @description Determines whether the authenticated user from the given request has the
     * sysadmin role. Shared helper method for store()/update()/syncPermissions()/destroy() -
     * same principle and same name as in `UserController`.
     */
    private function actorIsSysadmin(Request $request): bool
    {
        return $request->user()
            ?->roles()
            ->where('role_name', self::SYSADMIN_ROLE_NAME)
            ->exists() ?? false;
    }
}
