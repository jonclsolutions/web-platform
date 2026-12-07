<?php

/**
 * @file RoleTest.php
 * @path api/tests/Feature/Core/RoleTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of roles and permissions (CoreRoleController,
 *   CorePermissionController): reading only for the sysadmin and the account managers,
 *   sysadmin-only management with the password confirmed (create, permissions, delete), the
 *   protected sysadmin role, permission matrix sync with the added / removed keys in the log,
 *   permanent delete (no trash), the sensitive flag of the permissions.
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers); the test application RosterApp
 *   (sensitive permissions of an application - no installed application needed).
 */

namespace Tests\Feature\Core;

use App\Models\Core\CoreLog;
use App\Models\Core\CoreRole;
use App\Support\Apps\AppManifest;
use Tests\TestCase;

/**
 * @description /api/core/roles and /api/core/permissions.
 */
class RoleTest extends TestCase
{
    /**
     * @description The permission list is ordered by module, then key, with the sensitive flag
     *   (every *-delete, core accounts / logs / security, the applications' own list); only the
     *   sysadmin and the account managers read it.
     * @input Test application roster (sensitive roster-people-view); permissions site/b, core/z,
     *   core/a, core-logs-view, x-delete, roster-people-view; GET as an account manager, as an
     *   account without them.
     * @output 200 ordered with id, permission_key, description, module, sensitive; sensitive true
     *   for core-logs-view, x-delete, roster-people-view; 403 for the other account.
     */
    public function test_permissions_are_listed_by_module(): void
    {
        config(['apps.apps' => [RosterApp::class], 'apps.enabled' => []]);
        $this->permission('b-key', 'site');
        $this->permission('z-key', 'core');
        $this->permission('a-key', 'core');
        $this->permission('core-logs-view', 'core');
        $this->permission('x-delete', 'core');
        $this->permission('roster-people-view', 'roster');
        $this->signIn($this->userWith(['core-administrators-view']));

        $rows = $this->getJson('/api/core/permissions')
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'permission_key', 'description', 'module', 'sensitive']]])
            ->json('data');
        $byKey = collect($rows)->keyBy('permission_key');
        $this->assertSame(['a-key', 'core-administrators-view', 'core-logs-view', 'x-delete', 'z-key', 'roster-people-view', 'b-key'],
            collect($rows)->pluck('permission_key')->all());
        $this->assertSame([false, true, true, true], [$byKey['a-key']['sensitive'], $byKey['core-logs-view']['sensitive'],
            $byKey['x-delete']['sensitive'], $byKey['roster-people-view']['sensitive']]);

        $this->signIn($this->userWith(['core-external-links-view']));
        $this->getJson('/api/core/permissions')->assertStatus(403);
    }

    /**
     * @description Only the sysadmin and the account managers read roles (list and detail) -
     *   nobody else learns who may do what.
     * @input Account with core-external-links-view only; account with core-administrators-create.
     * @output 403 list / detail; 200 list / detail.
     */
    public function test_roles_are_read_only_by_account_managers(): void
    {
        $role = $this->role('viewer');
        $this->signIn($this->userWith(['core-external-links-view']));
        $this->getJson('/api/core/roles?no_pagination=true')->assertStatus(403);
        $this->getJson("/api/core/roles/{$role->id}")->assertStatus(403);

        $this->signIn($this->userWith(['core-administrators-create']));
        $this->getJson('/api/core/roles?no_pagination=true')->assertOk();
        $this->getJson("/api/core/roles/{$role->id}")->assertOk();
    }

    /**
     * @description The role list is paginated and carries user counts and permission keys.
     * @input Role 'editor' (core-external-links-view) with 1 user; GET /api/core/roles?per_page=1
     *   &search=edit as the sysadmin; per_page 5000.
     * @output 200 {data, total, per_page 1, current_page, last_page}; users_count, permissions;
     *   per_page capped at 100.
     */
    public function test_index_paginated(): void
    {
        $editor = $this->role('editor', ['core-external-links-view'], ['description' => 'Edits links']);
        $this->user([], $editor);
        $this->signIn($this->sysadmin());

        $this->getJson('/api/core/roles?per_page=1&search=edit')
            ->assertOk()
            ->assertJson(['meta' => ['total' => 1, 'per_page' => 1, 'current_page' => 1, 'last_page' => 1]])
            ->assertJsonPath('data.0.role_name', 'editor')
            ->assertJsonPath('data.0.users_count', 1)
            ->assertJsonPath('data.0.permissions', ['core-external-links-view'])
            ->assertJsonPath('data.0.is_protected', false);
        $this->getJson('/api/core/roles?per_page=5000&search=editor')->assertJsonPath('meta.per_page', 100);
    }

    /**
     * @description Search matches name or description as plain text (`%` / `_` are no wildcards);
     *   no_pagination returns a plain array ordered by id; the trash parameter is ignored.
     * @input 'alpha' (desc 'news'), 'beta' (desc 'old'), 'a_b'; ?no_pagination=true&search=news,
     *   search=_ , search=%, only_trashed=1.
     * @output alpha; a_b; nothing; all three.
     */
    public function test_index_search_and_no_pagination(): void
    {
        $this->role('alpha', [], ['description' => 'news']);
        $this->role('beta', [], ['description' => 'old']);
        $this->role('a_b');
        $this->signIn($this->sysadmin());

        $names = fn (string $query) => collect($this->getJson('/api/core/roles?no_pagination=true&' . $query)->assertOk()->json('data'))
            ->pluck('role_name')->reject(fn ($n) => $n === 'sysadmin')->values()->all();
        $this->assertSame(['alpha'], $names('search=news'));
        $this->assertSame(['a_b'], $names('search=_'));
        $this->assertSame([], $names('search=%25'));
        $this->assertSame(['alpha', 'beta', 'a_b'], $names('only_trashed=1'));
    }

    /**
     * @description A role detail (for the sysadmin and the account managers); unknown id is 404.
     * @input GET /api/core/roles/{id}, /api/core/roles/999 as an account manager.
     * @output 200 with the role; 404.
     */
    public function test_show(): void
    {
        $role = $this->role('viewer');
        $this->signIn($this->userWith(['core-administrators-view']));

        $this->getJson("/api/core/roles/{$role->id}")->assertOk()->assertJsonPath('data.role_name', 'viewer');
        $this->getJson('/api/core/roles/999')->assertStatus(404);
    }

    /**
     * @description Every mutating action is sysadmin-only (403 + denied log).
     * @input Non-sysadmin: store, update, sync, destroy; the removed restore / force-delete-all.
     * @output 403 for all four with one *_denied core log each; the trash routes do not exist (404 / 405).
     */
    public function test_non_sysadmin_cannot_manage_roles(): void
    {
        $role = $this->role('target');
        $this->signIn($this->userWith(['core-administrators-update']));

        $this->postJson('/api/core/roles', ['role_name' => 'x'])->assertStatus(403);
        $this->putJson("/api/core/roles/{$role->id}", ['role_name' => 'y'])->assertStatus(403);
        $this->putJson("/api/core/roles/{$role->id}/permissions", ['permission_keys' => []])->assertStatus(403);
        $this->deleteJson("/api/core/roles/{$role->id}")->assertStatus(403);
        foreach (['create_denied', 'update_denied', 'sync_permissions_denied', 'delete_denied'] as $type) {
            $this->assertCoreLog($type);
        }

        $this->signIn($this->sysadmin());
        $this->assertContains($this->postJson("/api/core/roles/{$role->id}/restore")->status(), [404, 405]);
        $this->assertContains($this->deleteJson('/api/core/roles/force-delete-all')->status(), [404, 405]);
        $this->assertNotNull($role->fresh());
    }

    /**
     * @description A sysadmin creates a role after confirming the password (single use); the
     *   name must be unique.
     * @input Sysadmin: POST without a confirmation; confirm `role:new`, POST {role_name:'editor',
     *   forces_2fa:true}; POST again without a confirmation; POST {role_name:'editor'} confirmed.
     * @output 403 PASSWORD_CONFIRMATION_REQUIRED scope role:new; 201 with forces_2fa true,
     *   users_count 0; 403 again; 422 "This role already exists."
     */
    public function test_sysadmin_creates_role(): void
    {
        $this->signIn($this->sysadmin());

        $this->postJson('/api/core/roles', ['role_name' => 'editor'])
            ->assertStatus(403)->assertJson(['error_code' => 'PASSWORD_CONFIRMATION_REQUIRED', 'scope' => 'role:new']);
        $this->confirmPassword('role:new');
        $this->postJson('/api/core/roles', ['role_name' => 'editor', 'description' => 'd', 'forces_2fa' => true])
            ->assertCreated()
            ->assertJsonPath('data.role_name', 'editor')
            ->assertJsonPath('data.forces_2fa', true)
            ->assertJsonPath('data.users_count', 0);
        $this->assertCoreLog('create', 'Created role: editor');
        $this->postJson('/api/core/roles', ['role_name' => 'writer'])->assertStatus(403);

        $this->confirmPassword('role:new');
        $this->postJson('/api/core/roles', ['role_name' => 'editor'])
            ->assertStatus(422)->assertJsonPath('errors.role_name.0', 'This role already exists.');
    }

    /**
     * @description A sysadmin renames a role (keeping its own name is not a duplicate); switching
     *   the forced 2FA needs the password; the protected sysadmin role cannot be modified.
     * @input Sysadmin: PUT role 'editor' {role_name:'editor', description}; forces_2fa unchanged;
     *   forces_2fa switched on without / with confirmation `role:{id}`; PUT the sysadmin role.
     * @output 200 with the new description; 200 (no password for the same value); 403
     *   PASSWORD_CONFIRMATION_REQUIRED and 2FA still off; 200 forces_2fa true, log '(forced 2FA on)';
     *   403 "System role cannot be modified."
     */
    public function test_sysadmin_updates_role(): void
    {
        $admin = $this->signIn($this->sysadmin());
        $role = $this->role('editor');

        $this->putJson("/api/core/roles/{$role->id}", ['role_name' => 'editor', 'description' => 'new'])
            ->assertOk()->assertJsonPath('data.description', 'new');
        $this->assertCoreLog('update', 'Updated role: editor');

        // switching the forced 2FA needs the password; the same value does not
        $this->putJson("/api/core/roles/{$role->id}", ['role_name' => 'editor', 'forces_2fa' => false])->assertOk();
        $this->putJson("/api/core/roles/{$role->id}", ['role_name' => 'editor', 'forces_2fa' => true])
            ->assertStatus(403)->assertJson(['error_code' => 'PASSWORD_CONFIRMATION_REQUIRED', 'scope' => "role:{$role->id}"]);
        $this->assertFalse((bool) $role->fresh()->forces_2fa);
        $this->confirmPassword("role:{$role->id}");
        $this->putJson("/api/core/roles/{$role->id}", ['role_name' => 'editor', 'forces_2fa' => true])
            ->assertOk()->assertJsonPath('data.forces_2fa', true);
        $this->assertCoreLog('update', 'Updated role: editor (forced 2FA on)');

        $this->putJson('/api/core/roles/' . $admin->roles->first()->id, ['role_name' => 'sysadmin'])
            ->assertStatus(403)->assertJson(['message' => 'System role cannot be modified.']);
    }

    /**
     * @description The permission matrix replaces the role's permissions after the password is
     *   confirmed for that role; the log names the added and removed keys; unknown keys are refused;
     *   the sysadmin role is protected (no password asked).
     * @input Sysadmin: PUT [a, b] on 'editor' (had c) without / with confirmation `role:{id}`;
     *   a confirmation of another role; PUT ['nope']; PUT on the sysadmin role.
     * @output 403 scope role:{id}; 200 [a, b], log '(2 permissions; added: a-key, b-key; removed:
     *   c-key)'; 403 with the other role's confirmation; 422; 403 "Permissions of a system role…".
     */
    public function test_sync_permissions(): void
    {
        $admin = $this->signIn($this->sysadmin());
        $role = $this->role('editor', ['c-key']);
        $this->permission('a-key');
        $this->permission('b-key');

        $this->putJson("/api/core/roles/{$role->id}/permissions", ['permission_keys' => ['a-key', 'b-key']])
            ->assertStatus(403)->assertJson(['error_code' => 'PASSWORD_CONFIRMATION_REQUIRED', 'scope' => "role:{$role->id}"]);
        $this->confirmPassword("role:{$role->id}");
        $this->putJson("/api/core/roles/{$role->id}/permissions", ['permission_keys' => ['a-key', 'b-key']])
            ->assertOk()->assertJsonPath('data.permissions', ['a-key', 'b-key']);
        $this->assertCoreLog('sync_permissions', '(2 permissions; added: a-key, b-key; removed: c-key)');

        $other = $this->role('other');
        $this->confirmPassword("role:{$other->id}");
        $this->putJson("/api/core/roles/{$role->id}/permissions", ['permission_keys' => []])->assertStatus(403);

        $this->putJson("/api/core/roles/{$role->id}/permissions", ['permission_keys' => ['nope']])
            ->assertStatus(422)->assertJsonPath('errors', fn ($e) => isset($e['permission_keys.0']));
        $this->putJson('/api/core/roles/' . $admin->roles->first()->id . '/permissions', ['permission_keys' => []])
            ->assertStatus(403)->assertJson(['message' => 'Permissions of a system role cannot be modified.']);
    }

    /**
     * @description Deleting: the sysadmin role and roles in use cannot be deleted (no password
     *   asked); an unused role is deleted permanently after the password is confirmed.
     * @input Sysadmin: DELETE sysadmin role, role with a user, unused role without / with
     *   confirmation `role:{id}`.
     * @output 403, 403 naming the user count, 403 PASSWORD_CONFIRMATION_REQUIRED, 204 (role gone).
     */
    public function test_destroy(): void
    {
        $admin = $this->signIn($this->sysadmin());
        $used = $this->role('used');
        $this->user([], $used);
        $unused = $this->role('unused');

        $this->deleteJson('/api/core/roles/' . $admin->roles->first()->id)->assertStatus(403);
        $this->deleteJson("/api/core/roles/{$used->id}")
            ->assertStatus(403)->assertJsonPath('message', fn ($m) => str_contains($m, 'assigned to 1 user account(s)'));
        $this->deleteJson("/api/core/roles/{$unused->id}")->assertStatus(403)->assertJsonPath('scope', "role:{$unused->id}");
        $this->confirmPassword("role:{$unused->id}");
        $this->deleteJson("/api/core/roles/{$unused->id}")->assertNoContent();

        $this->assertNull(CoreRole::withTrashed()->find($unused->id));
        $this->assertCoreLog('hard_delete', "Deleted role ID: {$unused->id}");
    }
}

/**
 * @description Test application with one sensitive permission of its own.
 */
final class RosterApp extends AppManifest
{
    /** @description Test id. */
    public function id(): string
    {
        return 'roster';
    }

    /** @description Test tab permission. */
    public function tabPermission(): string
    {
        return 'roster-view';
    }

    /** @description The core log (any log model). */
    public function logModel(): string
    {
        return CoreLog::class;
    }

    /** @description Its list of people reaches personal data. */
    public function sensitivePermissions(): array
    {
        return ['roster-people-view'];
    }
}
