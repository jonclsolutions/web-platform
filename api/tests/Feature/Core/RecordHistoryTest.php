<?php

/**
 * @file RecordHistoryTest.php
 * @path api/tests/Feature/Core/RecordHistoryTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Tests of the history of records (issue #82) in the core: RecordHistory (entries of
 *   model events, values, secrets, untracked attributes, long values, relations, pausing), the
 *   endpoint `core/record-history/{type}/{id}` (rule of the detail: permission, own account,
 *   scope, 404 of an unreadable record, bulk actions), deletion with the record, the clean-up
 *   command, the request id on the audit log rows and its filter, the registry of the types.
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema with the real migration of core_record_history,
 *   account helpers); core_external_links, core_roles and users as records with a history.
 */

namespace Tests\Feature\Core;

use App\Http\Controllers\Api\Core\CoreRecordHistoryController;
use App\Models\Core\CoreExternalLink;
use App\Models\Core\CoreLog;
use App\Models\Core\CoreRecordHistory;
use App\Models\Core\CoreRole;
use App\Models\Core\CoreSecurityEvent;
use App\Models\User;
use App\Support\Apps\AppRegistry;
use App\Support\Audit\Actor;
use App\Support\History\RecordHistory;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * @description RecordHistory, CoreRecordHistoryController, PruneRecordHistoryCommand, AuditLog request id.
 */
class RecordHistoryTest extends TestCase
{
    /**
     * @description Entries of a record, oldest first.
     * @param string $type History type.
     * @param int $id Record id.
     * @return array<int, CoreRecordHistory>
     */
    private function entries(string $type, int $id): array
    {
        return CoreRecordHistory::where('record_type', $type)->where('record_id', $id)->orderBy('id')->get()->all();
    }

    /**
     * @description An admin creates and changes a link: a created entry with its values, an
     *   updated entry with old → new; the author columns and timestamps are never in it; the entry
     *   carries the id of the request - the same as its audit log row.
     * @input Admin: POST core/external_links, PUT the name.
     * @output 2 entries (created: name, url, user_id; updated: name old → new), actor = the admin,
     *   request_id = request_id of the matching core_logs row.
     */
    public function test_entries_of_an_admin_with_the_request_id_of_the_log(): void
    {
        $admin = $this->signIn($this->userWith(['core-external-links-view', 'core-external-links-create', 'core-external-links-update']));
        $id = $this->postJson('/api/core/external_links', ['name' => 'Docs', 'url' => 'https://docs.example.com'])->assertCreated()->json('data.id');
        $this->putJson("/api/core/external_links/{$id}", ['name' => 'Manual', 'url' => 'https://docs.example.com'])->assertOk();

        [$created, $updated] = $this->entries('core_external_link', $id);
        $this->assertSame('created', $created->event);
        $fields = array_column($created->changes, 'new', 'field');
        $this->assertSame(['Docs', 'https://docs.example.com', $admin->id], [$fields['name'], $fields['url'], (int) $fields['user_id']]);
        $this->assertSame([], array_intersect(array_column($created->changes, 'field'), ['id', 'created_at', 'updated_at', 'created_by_type', 'updated_by_label']));

        $this->assertSame('updated', $updated->event);
        $this->assertSame([['field' => 'name', 'old' => 'Docs', 'new' => 'Manual']], $updated->changes);
        $this->assertSame(['user', $admin->user_email, $admin->id], [$updated->actor_type, $updated->actor_label, $updated->actor_id]);

        $this->assertTrue(Str::isUuid($updated->request_id));
        $this->assertNotSame($created->request_id, $updated->request_id);
        $this->assertSame(1, CoreLog::where('request_id', $updated->request_id)->where('event_type', 'update')->count());
    }

    /**
     * @description Secrets and untracked attributes: a new password is noted as changed without
     *   values; a change of only the last login writes nothing; yes/no values are true / false.
     * @input A user: password hash changed; last_login_at changed; enable_2fa switched on.
     * @output {field: user_password_hash, hidden: true}; no entry; enable_2fa false → true.
     */
    public function test_secrets_untracked_and_yes_no_values(): void
    {
        $user = $this->user();
        CoreRecordHistory::query()->delete();

        $user->update(['user_password_hash' => 'new-hash']);
        $user->forceFill(['last_login_at' => now()])->save();
        $user->update(['enable_2fa' => true]);

        $changes = array_map(fn ($entry) => $entry->changes, $this->entries('user', $user->id));
        $this->assertSame([[['field' => 'user_password_hash', 'hidden' => true]], [['field' => 'enable_2fa', 'old' => false, 'new' => true]]], $changes);
    }

    /**
     * @description A time (datetime cast) is kept in the history as ISO 8601 UTC with the offset - the
     *   browser shows it in its zone (issue #86); the empty side stays null.
     * @input A user without activated_at; activated at 2026-12-02 00:14 Prague.
     * @output activated_at null → '2026-12-01T23:14:00.000000Z'.
     */
    public function test_times_are_kept_with_their_offset(): void
    {
        $user = $this->user(['activated_at' => null]);
        CoreRecordHistory::query()->delete();

        $user->update(['activated_at' => \Illuminate\Support\Carbon::parse('2026-12-02 00:14:00', 'Europe/Prague')->utc()]);

        $this->assertSame([['field' => 'activated_at', 'old' => null, 'new' => '2026-12-01T23:14:00.000000Z']], $this->entries('user', $user->id)[0]->changes);
    }

    /**
     * @description A value longer than MAX_VALUE_LENGTH is cut and marked; a JSON value too long
     *   as a whole is cut as text.
     * @input A role whose description is 10 050 characters; RecordHistory::record() of a role with
     *   a forced array cast holding a long list.
     * @output new = the first 10 000 characters, truncated: true; the JSON value cut likewise.
     */
    public function test_long_values_are_cut(): void
    {
        $role = CoreRole::create(['role_name' => 'long', 'description' => str_repeat('a', 10050)]);
        $created = $this->entries('core_role', $role->id)[0];
        $description = collect($created->changes)->firstWhere('field', 'description');
        $this->assertSame(10000, mb_strlen($description['new']));
        $this->assertTrue($description['truncated']);

        $role->mergeCasts(['description' => 'array']);
        $role->setRawAttributes(['id' => $role->id, 'role_name' => 'long', 'description' => json_encode(array_fill(0, 3000, 'abcd'))]);
        RecordHistory::record($role, RecordHistory::CREATED);
        $json = collect($this->entries('core_role', $role->id)[1]->changes)->firstWhere('field', 'description');
        $this->assertTrue($json['truncated']);
        $this->assertSame(10000, mb_strlen($json['new']));

        $role->setRawAttributes(['id' => $role->id, 'role_name' => 'long', 'description' => json_encode(['a' => 1])]);
        RecordHistory::record($role, RecordHistory::CREATED);
        $this->assertSame(['a' => 1], collect($this->entries('core_role', $role->id)[2]->changes)->firstWhere('field', 'description')['new']);
    }

    /**
     * @description Soft delete and restore are entries; deleting for good takes the whole history.
     * @input A link: delete (trash), restore, delete, forceDelete.
     * @output created, deleted, restored, deleted - then no entry at all.
     */
    public function test_trash_restore_and_delete_for_good(): void
    {
        $link = CoreExternalLink::create(['user_id' => $this->user()->id, 'name' => 'T', 'url' => 'https://t.example.com']);
        $link->delete();
        $link->restore();
        $link->delete();
        $this->assertSame(['created', 'deleted', 'restored', 'deleted'], array_map(fn ($entry) => $entry->event, $this->entries('core_external_link', $link->id)));
        $this->assertSame([], $this->entries('core_external_link', $link->id)[1]->changes);

        $link->forceDelete();
        $this->assertSame([], $this->entries('core_external_link', $link->id));
    }

    /**
     * @description Changes of a relation: the role and the explicit permissions of an account
     *   (create and edit in the admin), the permissions of a role; the same list writes nothing;
     *   withoutRecording() writes nothing.
     * @input Sysadmin: POST core/users with a role; PUT the account with another role; noteRelation()
     *   of the same list in another order; an update inside withoutRecording().
     * @output roles [editor] in the entry "created"; [editor] → [viewer]; nothing for the same list
     *   or while paused.
     */
    public function test_relations_and_pausing(): void
    {
        $this->signIn($this->sysadmin());
        $editor = $this->role('editor');
        $viewer = $this->role('viewer');
        $id = $this->postJson('/api/core/users', ['user_email' => 'new@example.com', 'full_name' => 'New', 'role_id' => $editor->id])->assertCreated()->json('data.id');
        $this->putJson("/api/core/users/{$id}", ['role_id' => $viewer->id])->assertOk();

        // the role given with the creation is part of the entry "created" (one request)
        [$created, $changed] = $this->entries('user', $id);
        $this->assertSame(['field' => 'roles', 'new' => ['editor']], collect($created->changes)->firstWhere('field', 'roles'));
        $this->assertSame([['field' => 'roles', 'old' => ['editor'], 'new' => ['viewer']]], $changed->changes);

        $user = User::findOrFail($id);
        $count = CoreRecordHistory::count();
        RecordHistory::noteRelation($user, 'roles', ['b', 'a'], ['a', 'b']);
        RecordHistory::withoutRecording(fn () => $user->update(['full_name' => 'Quiet']));
        $this->assertSame($count, CoreRecordHistory::count());
        $this->assertSame('Quiet', $user->fresh()->full_name);
    }

    /**
     * @description The endpoint: the history newest first with the actor, the record and the
     *   application of the log; one bulk action marks its entries with the number of records.
     * @input Admin with the permission: 2 own links changed in one request (a test route), one
     *   alone; GET core/record-history/core_external_link/{id}.
     * @output Entries newest first; batch_size 2 for the shared request (a role created along does
     *   not count), 1 otherwise; meta.log_app core; has_log false (the test route wrote no log row).
     */
    public function test_endpoint_lists_entries_with_bulk_actions(): void
    {
        $admin = $this->signIn($this->userWith(['core-external-links-view']));
        $first = CoreExternalLink::create(['user_id' => $admin->id, 'name' => 'A', 'url' => 'https://a.example.com']);
        $second = CoreExternalLink::create(['user_id' => $admin->id, 'name' => 'B', 'url' => 'https://b.example.com']);
        \Illuminate\Support\Facades\Route::middleware(['api', 'auth:sanctum'])->post('/api/_test/bulk', function () use ($first, $second) {
            $first->update(['name' => 'A2']);
            $second->update(['name' => 'B2']);
            // a record of another kind changed along is not part of the bulk action (audit #3)
            CoreRole::create(['role_name' => 'along']);

            return response()->noContent();
        });
        $this->postJson('/api/_test/bulk')->assertNoContent();

        $response = $this->getJson("/api/core/record-history/core_external_link/{$first->id}")->assertOk();
        $this->assertSame(['updated', 'created'], array_column($response->json('data'), 'event'));
        $this->assertSame(2, $response->json('data.0.batch_size'));
        $this->assertSame(1, $response->json('data.1.batch_size'));
        $this->assertSame(['type' => 'core_external_link', 'id' => $first->id, 'label' => null, 'own' => true], $response->json('data.0.record'));
        $this->assertSame(['type' => 'user', 'label' => $admin->user_email], $response->json('data.0.actor'));
        $this->assertSame([['field' => 'name', 'old' => 'A', 'new' => 'A2']], $response->json('data.0.changes'));
        $this->assertSame(['core_external_link', 'core', 2], [$response->json('meta.type'), $response->json('meta.log_app'), $response->json('meta.total')]);
        $this->assertFalse($response->json('data.0.has_log'));
        $this->assertFalse($response->json('data.1.has_log'));
    }

    /**
     * @description The names of references are looked up once per request (audit #29); a record
     *   changed in the request is looked up again (3rd round #37).
     * @input A test route moving two links to the same owner, then changing the owner's e-mail and
     *   moving a third link to him; counting the queries of `users`.
     * @output One query per account (the old and the new owner) for the first two entries and one
     *   more after the change; the first two carry the owner's e-mail, the third the new one.
     */
    public function test_reference_names_are_cached_per_request(): void
    {
        $owner = $this->user();
        $admin = $this->signIn($this->userWith(['core-external-links-view']));
        $first = CoreExternalLink::create(['user_id' => $admin->id, 'name' => 'A', 'url' => 'https://a.example.com']);
        $second = CoreExternalLink::create(['user_id' => $admin->id, 'name' => 'B', 'url' => 'https://b.example.com']);
        $third = CoreExternalLink::create(['user_id' => $admin->id, 'name' => 'C', 'url' => 'https://c.example.com']);
        $queries = 0;
        \Illuminate\Support\Facades\Route::middleware(['api', 'auth:sanctum'])->post('/api/_test/move', function () use ($first, $second, $third, $owner, &$queries) {
            DB::listen(function ($query) use (&$queries) {
                if (str_contains($query->sql, 'from "users" where "users"."id" in') || str_contains($query->sql, 'from "users" where "users"."id" =')) {
                    $queries++;
                }
            });
            $first->update(['user_id' => $owner->id]);
            $second->update(['user_id' => $owner->id]);
            $owner->update(['user_email' => 'renamed@example.com']);
            $third->update(['user_id' => $owner->id]);

            return response()->noContent();
        });
        $this->postJson('/api/_test/move')->assertNoContent();

        // the old owner (the admin) and the new one - once each, not once per entry (6 without the
        // cache); the owner once more after his change (the admin of the third link is cached)
        $this->assertSame(3, $queries);
        foreach ([$first, $second] as $link) {
            $this->assertNotSame('renamed@example.com', $this->entries('core_external_link', $link->id)[1]->changes[0]['new_label']);
        }
        $this->assertSame('renamed@example.com', $this->entries('core_external_link', $third->id)[1]->changes[0]['new_label']);
    }

    /**
     * @description A reference keeps the name of the record it points to (audit #6); an entry links
     *   the log only when its request wrote a row there (audit #2).
     * @input Admin creates a link (API, a log row); its owner (user_id) changed in code to another
     *   account; GET its history.
     * @output created: user_id with new_label = the admin's e-mail (as the author of a change, 3rd
     *   round #36), has_log true; the change of the owner: old_label / new_label the e-mails,
     *   has_log false (no request, no log row).
     */
    public function test_reference_names_and_log_links(): void
    {
        $admin = $this->signIn($this->userWith(['core-external-links-view', 'core-external-links-create']));
        $id = $this->postJson('/api/core/external_links', ['name' => 'Docs', 'url' => 'https://docs.example.com'])->assertCreated()->json('data.id');
        $other = $this->user();
        CoreExternalLink::findOrFail($id)->update(['user_id' => $other->id]);
        CoreExternalLink::findOrFail($id)->update(['user_id' => $admin->id]);

        $entries = $this->getJson("/api/core/record-history/core_external_link/{$id}")->assertOk()->json('data');
        $this->assertSame(['field' => 'user_id', 'old' => $other->id, 'old_label' => $other->user_email, 'new' => $admin->id, 'new_label' => $admin->user_email], $entries[0]['changes'][0]);
        $this->assertFalse($entries[0]['has_log']);
        $created = collect($entries[2]['changes'])->firstWhere('field', 'user_id');
        $this->assertSame($admin->user_email, $created['new_label']);
        $this->assertTrue($entries[2]['has_log']);
    }

    /**
     * @description Who may read a history - the rule of the detail.
     * @input A link of admin A; admin B with the permission (not his link); C without the
     *   permission; the sysadmin (not his link either); an account reading its own history without
     *   any permission; unknown type, a part type, a missing record, a trashed user.
     * @output A 200; B 404 (scope); C 403 + permission_denied event; sysadmin 404 (own links only);
     *   own account 200, another account 403; 404 for the unknown type, the part and the missing
     *   record; 200 for the trashed user (sysadmin).
     */
    public function test_who_may_read_a_history(): void
    {
        $a = $this->userWith(['core-external-links-view']);
        $link = CoreExternalLink::create(['user_id' => $a->id, 'name' => 'A', 'url' => 'https://a.example.com']);
        $url = "/api/core/record-history/core_external_link/{$link->id}";

        $this->signIn($a);
        $this->getJson($url)->assertOk();
        $this->signIn($this->userWith(['core-external-links-view']));
        $this->getJson($url)->assertNotFound();
        $this->signIn($this->userWith(['core-logs-view']));
        $this->getJson($url)->assertForbidden();
        $this->assertTrue(CoreSecurityEvent::where('event_type', 'permission_denied')->exists());

        $plain = $this->signIn($this->user());
        $this->getJson("/api/core/record-history/user/{$plain->id}")->assertOk();
        $this->getJson("/api/core/record-history/user/{$a->id}")->assertForbidden();

        $this->signIn($this->sysadmin());
        $this->getJson($url)->assertNotFound();
        $this->getJson('/api/core/record-history/no_such_type/1')->assertNotFound();
        $this->getJson('/api/core/record-history/core_attachment/1')->assertNotFound();
        $this->getJson('/api/core/record-history/core_role/999999')->assertNotFound();
        $this->getJson('/api/core/record-history/core_role/abc')->assertNotFound();
        $a->delete();
        $this->getJson("/api/core/record-history/user/{$a->id}")->assertOk();
    }

    /**
     * @description A field the detail shows only to some readers: the note of the administrators
     *   about an account is only "changed" for the account itself, with its values for an admin.
     * @input A note written about a plain account; its history read by the account itself and by
     *   an admin with core-administrators-view.
     * @output Own reading: {field: internal_note, hidden: true}; the admin: old null → new text.
     */
    public function test_restricted_field_of_an_account(): void
    {
        $plain = $this->user();
        $plain->update(['internal_note' => 'Late payer']);

        $this->signIn($plain);
        $this->assertSame([['field' => 'internal_note', 'hidden' => true]], $this->getJson("/api/core/record-history/user/{$plain->id}")->assertOk()->json('data.0.changes'));
        $this->signIn($this->userWith(['core-administrators-view']));
        $this->assertSame([['field' => 'internal_note', 'old' => null, 'new' => 'Late payer']], $this->getJson("/api/core/record-history/user/{$plain->id}")->json('data.0.changes'));
    }

    /**
     * @description Only an account of the administration reads a history; a type without a
     *   permission is the sysadmin's only.
     * @input The controller called with a request of another kind of account (a client); a type
     *   registered with permission null read by an admin with every other permission.
     * @output 403 for the client; 403 for the admin, 200 for the sysadmin.
     */
    public function test_only_admins_and_sysadmin_only_types(): void
    {
        $client = Request::create('/api/core/record-history/user/1');
        $client->setUserResolver(fn () => new GenericUser(['id' => 1]));
        $this->assertSame(403, app(CoreRecordHistoryController::class)->index($client, 'user', '1')->getStatusCode());

        $registry = new \ReflectionProperty(RecordHistory::class, 'memo');
        $key = implode('|', array_keys(AppRegistry::installed()));
        RecordHistory::types();
        $memo = $registry->getValue();
        $memo[$key]['types']['test_role_sysadmin'] = \App\Support\History\HistoryType::record(CoreRole::class, null);
        $registry->setValue(null, $memo);
        try {
            $role = CoreRole::create(['role_name' => 'r']);
            $this->signIn($this->userWith(['core-administrators-view']));
            $this->getJson("/api/core/record-history/test_role_sysadmin/{$role->id}")->assertForbidden();
            $this->signIn($this->sysadmin());
            $this->getJson("/api/core/record-history/test_role_sysadmin/{$role->id}")->assertOk();
        } finally {
            $registry->setValue(null, []);
        }
    }

    /**
     * @description The clean-up: entries of records deleted without model events go, a trashed
     *   record keeps its history, unknown types are left alone.
     * @input Links: one deleted by a query, one in the trash, one alive; an entry of an unregistered
     *   type and of a part of a missing record; `history:prune`.
     * @output The deleted link's entries and the orphan part gone; the others stay.
     */
    public function test_prune_command(): void
    {
        $owner = $this->user();
        $gone = CoreExternalLink::create(['user_id' => $owner->id, 'name' => 'G', 'url' => 'https://g.example.com']);
        $trashed = CoreExternalLink::create(['user_id' => $owner->id, 'name' => 'T', 'url' => 'https://t.example.com']);
        $alive = CoreExternalLink::create(['user_id' => $owner->id, 'name' => 'A', 'url' => 'https://a.example.com']);
        $trashed->delete();
        DB::table('core_external_links')->where('id', $gone->id)->delete();
        $base = ['event' => 'created', 'actor_type' => 'system', 'actor_label' => 'system'];
        CoreRecordHistory::create($base + ['record_type' => 'core_attachment', 'record_id' => 1, 'parent_type' => 'core_external_link', 'parent_id' => $gone->id]);
        CoreRecordHistory::create($base + ['record_type' => 'removed_app_thing', 'record_id' => 1]);

        $this->artisan('history:prune')->expectsOutputToContain('Deleted history entries of missing records: 2.')->assertSuccessful();

        $this->assertSame([], $this->entries('core_external_link', $gone->id));
        $this->assertCount(2, $this->entries('core_external_link', $trashed->id));
        $this->assertCount(1, $this->entries('core_external_link', $alive->id));
        $this->assertSame(0, CoreRecordHistory::where('parent_id', $gone->id)->count());
        $this->assertSame(1, CoreRecordHistory::where('record_type', 'removed_app_thing')->count());
        $this->artisan('history:prune')->expectsOutputToContain(': 0.')->assertSuccessful();
    }

    /**
     * @description The request id on the audit log: every row of a request has it and the log can
     *   be filtered by it; a queued job carries the id of its dispatch, a job outside a request gets
     *   its own.
     * @input Admin creates a link (log row); GET core/logs with the condition request_id = its id;
     *   Actor::fromJob() with an id, with garbage.
     * @output The row found by its id; the job keeps the given id, garbage → a new uuid; after the
     *   job the state before it.
     */
    public function test_request_id_on_the_log_and_in_jobs(): void
    {
        $this->signIn($this->userWith(['core-external-links-view', 'core-external-links-create', 'core-logs-view']));
        $id = $this->postJson('/api/core/external_links', ['name' => 'L', 'url' => 'https://l.example.com'])->assertCreated()->json('data.id');
        $requestId = $this->entries('core_external_link', $id)[0]->request_id;

        $conditions = urlencode(json_encode([['f' => 'request_id', 'o' => 'eq', 'v' => $requestId]]));
        $rows = $this->getJson("/api/core/logs?conditions={$conditions}")->assertOk()->json('data');
        $this->assertSame([$requestId], array_values(array_unique(array_column($rows, 'request_id'))));

        $actor = app(Actor::class);
        $given = (string) Str::uuid();
        $actor->fromJob(null, $given);
        $this->assertSame($given, $actor->requestId());
        $actor->fromJob(null, 'garbage');
        $this->assertTrue(Str::isUuid($actor->requestId()));
        $this->assertNotSame($given, $actor->requestId());
        $actor->endJob();
        $this->assertSame($given, $actor->requestId());
        $actor->endJob();
        $this->assertNull($actor->requestId());
    }

    /**
     * @description The registry: every model with HasHistory is a type and every type's model has
     *   it; every part names its record; the types of the core and the applications are found;
     *   a model that is not a type writes nothing.
     * @input RecordHistory::types(), the models with HasHistory in app/; a security event saved.
     * @output Both sets equal; each part overrides historyParent(); appOf of core / of each type of
     *   every installed application its id / unknown;
     *   no entry for the security event.
     */
    public function test_registry_of_the_types(): void
    {
        $types = RecordHistory::types();
        $registered = array_map(fn ($definition) => $definition->model, $types);
        sort($registered);

        $withTrait = [];
        foreach (array_filter(explode("\n", (string) shell_exec('grep -rl "use App.Models.Concerns.HasHistory;" ' . escapeshellarg(app_path())))) as $file) {
            $source = (string) file_get_contents($file);
            preg_match('/namespace ([^;]+);/', $source, $namespace);
            preg_match('/^(?:final )?class (\w+)/m', $source, $class);
            $withTrait[] = $namespace[1] . '\\' . $class[1];
        }
        sort($withTrait);
        $this->assertSame($registered, $withTrait);
        $this->assertCount(count($types), array_unique($registered));

        foreach ($types as $type => $definition) {
            // a trait method reports the file of the trait - a part has its own
            $inherited = str_ends_with((string) (new \ReflectionMethod($definition->model, 'historyParent'))->getFileName(), 'Concerns/HasHistory.php');
            $this->assertSame($definition->record, $inherited, $type);
        }

        $this->assertSame('core', RecordHistory::appOf('user'));
        foreach (\App\Support\Apps\AppRegistry::installed() as $id => $app) {
            foreach (array_keys($app->historyModels()) as $type) {
                $this->assertSame($id, RecordHistory::appOf($type), $type);
            }
        }
        $this->assertNull(RecordHistory::appOf('no_such_type'));
        $this->assertNull(RecordHistory::typeOf(CoreSecurityEvent::class));

        $count = CoreRecordHistory::count();
        CoreSecurityEvent::record('permission_denied', 'warning', '127.0.0.1', []);
        RecordHistory::forget(new CoreSecurityEvent());
        $this->assertSame($count, CoreRecordHistory::count());
    }
}
