<?php

/**
 * @file RecordAuthorshipTest.php
 * @path api/tests/Feature/Core/RecordAuthorshipTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Tests of the author of a record (issue #82): Actor (who is changing data - an admin,
 *   the public, the system, a queued job carrying the actor of its dispatch), HasAuthorship
 *   (`created_by_*` / `updated_by_*`, a forged author thrown away, untracked attributes),
 *   WithAuthorship (only an admin gets the author), the list filter of the author and the
 *   migration helper Authorship (existing rows `unknown`).
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers); core_external_links and users as
 *   models with an author.
 */

namespace Tests\Feature\Core;

use App\Http\Resources\Core\CoreExternalLinkResource;
use App\Models\Core\CoreExternalLink;
use App\Models\User;
use App\Support\Audit\Actor;
use App\Support\Audit\Authorship;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * @description A queued job that creates a link - who created it (issue #82).
 */
class CreateLinkJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** @param int $userId Owner of the link. */
    public function __construct(public int $userId) {}

    /** @return void */
    public function handle(): void
    {
        CoreExternalLink::create(['user_id' => $this->userId, 'name' => 'From a job', 'url' => 'https://job.example.com']);
    }
}

/**
 * @description Actor, HasAuthorship, WithAuthorship, ListFilter of the author, Authorship.
 */
class RecordAuthorshipTest extends TestCase
{
    /**
     * @description The author columns of a record as stored.
     * @param \Illuminate\Database\Eloquent\Model $model
     * @return array<string, mixed>
     */
    private function authorOf($model): array
    {
        // the time of the last author has its own test (test_time_of_the_last_author)
        return array_intersect_key($model->fresh()->getAttributes(), array_flip(array_diff(Authorship::COLUMNS, ['updated_by_at'])));
    }

    /**
     * @description An admin creating a record is its author and its last author; another admin
     *   changing it becomes the last author, the author stays.
     * @input Admin A: POST core/external_links; admin B (by a test route acting as B): rename it.
     * @output created_by and updated_by = user / A's e-mail / A's id; after B: created_by A,
     *   updated_by B.
     */
    public function test_admin_is_the_author_and_the_last_author(): void
    {
        $a = $this->signIn($this->userWith(['core-external-links-view', 'core-external-links-create', 'core-external-links-update']));
        $id = $this->postJson('/api/core/external_links', ['name' => 'Docs', 'url' => 'https://docs.example.com'])->assertCreated()->json('data.id');
        $link = CoreExternalLink::findOrFail($id);
        $this->assertSame([
            'created_by_type' => 'user', 'created_by_label' => $a->user_email, 'created_by_id' => $a->id,
            'updated_by_type' => 'user', 'updated_by_label' => $a->user_email, 'updated_by_id' => $a->id,
        ], $this->authorOf($link));

        $b = $this->user();
        app(Actor::class)->runAs(Actor::ofUser($b), fn () => $link->update(['name' => 'Docs 2']));

        $author = $this->authorOf($link);
        $this->assertSame([$a->user_email, $b->user_email, $b->id], [$author['created_by_label'], $author['updated_by_label'], $author['updated_by_id']]);
    }

    /**
     * @description Without a signed-in admin a request is the public; without a request the system.
     * @input A test route without authentication creating a link; a link created by the code of
     *   a test (no request); after the request again the code of the test.
     * @output public / public / null; system; system (the request ended - endRequest()).
     */
    public function test_public_and_system(): void
    {
        $owner = $this->user();
        Route::middleware('api')->post('/api/_test/link', fn () => CoreExternalLink::create(['user_id' => $owner->id, 'name' => 'Public', 'url' => 'https://p.example.com']));

        $this->postJson('/api/_test/link')->assertCreated();
        $this->assertSame(['public', 'public', null], array_values(array_slice($this->authorOf(CoreExternalLink::where('name', 'Public')->sole()), 0, 3)));

        $after = CoreExternalLink::create(['user_id' => $owner->id, 'name' => 'Code', 'url' => 'https://c.example.com']);
        $this->assertSame('system', $after->fresh()->created_by_type);
        $this->assertSame('system', $after->fresh()->created_by_label);
    }

    /**
     * @description A queued job carries the actor that dispatched it; a sync job inside a request
     *   gives the request its own actor back after it; a job dispatched by the system is system.
     * @input An admin request dispatching CreateLinkJob (sync queue) and creating a link after it;
     *   a dispatch from the code of the test.
     * @output Both links of the request: the admin; the link of the test dispatch: system.
     */
    public function test_queued_job_carries_its_actor(): void
    {
        $admin = $this->signIn($this->user());
        Route::middleware(['api', 'auth:sanctum'])->post('/api/_test/job', function () use ($admin) {
            CreateLinkJob::dispatch($admin->id);
            CoreExternalLink::create(['user_id' => $admin->id, 'name' => 'After the job', 'url' => 'https://a.example.com']);

            return response()->noContent();
        });

        $this->postJson('/api/_test/job')->assertNoContent();
        $this->assertSame([$admin->user_email, $admin->user_email], CoreExternalLink::whereIn('name', ['From a job', 'After the job'])->orderBy('id')->pluck('created_by_label')->all());

        CoreExternalLink::query()->delete();
        CreateLinkJob::dispatch($admin->id);
        $this->assertSame('system', CoreExternalLink::sole()->created_by_type);
    }

    /**
     * @description An author cannot be forged: values sent on create are overwritten, a change of
     *   the author columns on update is thrown away; a change of only untracked attributes or of
     *   nothing does not change the last author.
     * @input A link created with a forced author; updated with a forced created_by_label and a
     *   name by B; a user whose only change is last_login_at / ui_theme (UNTRACKED) by C; a save
     *   without a change by C.
     * @output created_by system (the code of the test), not the forced one; created_by_label kept,
     *   updated_by B; the user keeps its last author.
     */
    public function test_author_cannot_be_forged_and_untracked_changes_do_not_count(): void
    {
        $link = new CoreExternalLink(['user_id' => $this->user()->id, 'name' => 'X', 'url' => 'https://x.example.com']);
        $link->forceFill(['created_by_type' => 'user', 'created_by_label' => 'boss@example.com', 'created_by_id' => 999])->save();
        $this->assertSame(['system', 'system', null], array_values(array_slice($this->authorOf($link), 0, 3)));

        $b = $this->user();
        app(Actor::class)->runAs(Actor::ofUser($b), fn () => $link->forceFill(['created_by_label' => 'boss@example.com', 'name' => 'Y'])->save());
        $this->assertSame(['system', $b->user_email], [$link->fresh()->created_by_label, $link->fresh()->updated_by_label]);

        $user = $this->user();
        $before = $user->fresh()->updated_by_label;
        $c = $this->user();
        app(Actor::class)->runAs(Actor::ofUser($c), function () use ($user) {
            $user->forceFill(['last_login_at' => now(), 'ui_theme' => 'dark'])->save();
            $user->fresh()->save();
        });
        $this->assertSame($before, $user->fresh()->updated_by_label);
        $this->assertFalse($user->fresh()->hasTrackedChanges());
    }

    /**
     * @description The time of the last author (audit 2026-12-03 #1): set with the author, kept
     *   when only an untracked attribute changes (`updated_at` moves then), moved by a tracked change;
     *   authorship() and the admin resource give it, the forged one is thrown away.
     * @input A user created at 10:00; last_login_at changed at 11:00; full_name changed at 12:00;
     *   a forced updated_by_at with a name change at 13:00.
     * @output updated_by_at 10:00 after the login (updated_at 11:00), 12:00 after the name, 13:00
     *   (not the forced value); authorship()['updated_by']['at'] = it; resource ISO time.
     */
    public function test_time_of_the_last_author(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $user = $this->user();
        $this->assertSame('10:00', $user->fresh()->updated_by_at->format('H:i'));

        $this->travelTo(now()->setTime(11, 0));
        $user->forceFill(['last_login_at' => now()])->save();
        $this->assertSame(['10:00', '11:00'], [$user->fresh()->updated_by_at->format('H:i'), $user->fresh()->updated_at->format('H:i')]);

        $this->travelTo(now()->setTime(12, 0));
        $user->update(['full_name' => 'New name']);
        $this->assertSame('12:00', $user->fresh()->updated_by_at->format('H:i'));

        $this->travelTo(now()->setTime(13, 0));
        $user->forceFill(['updated_by_at' => now()->subYear(), 'full_name' => 'Other'])->save();
        $this->assertSame('13:00', $user->fresh()->updated_by_at->format('H:i'));
        $this->assertSame('13:00', $user->fresh()->authorship()['updated_by']['at']->format('H:i'));

        $link = CoreExternalLink::create(['user_id' => $user->id, 'name' => 'T', 'url' => 'https://t.example.com']);
        $admin = Request::create('/x');
        $admin->setUserResolver(fn () => $user);
        $this->assertSame(\App\Support\Time\AppTime::api($link->fresh()->updated_by_at), (new CoreExternalLinkResource($link->fresh()))->toArray($admin)['updated_by_at']);
    }

    /**
     * @description runAs() overrides the actor for its block only (also nested and after an
     *   exception); an invalid actor is the system; authorship() describes both authors.
     * @input runAs(A) containing runAs(B); runAs(A) throwing; runAs(['type' => 'boss']); a link
     *   created in runAs(A).
     * @output B inside, A after the inner block, system after both; system after the exception;
     *   system for the invalid one; authorship(): created_by {user, A, id, at}, updated_by alike.
     */
    public function test_run_as_and_authorship_summary(): void
    {
        $actor = app(Actor::class);
        [$a, $b] = [$this->user(), $this->user()];
        $seen = [];
        $actor->runAs(Actor::ofUser($a), function () use ($actor, $b, &$seen) {
            $actor->runAs(Actor::ofUser($b), function () use ($actor, &$seen) {
                $seen[] = $actor->current()['label'];
            });
            $seen[] = $actor->current()['label'];
        });
        $seen[] = $actor->current()['type'];
        $this->assertSame([$b->user_email, $a->user_email, 'system'], $seen);

        try {
            $actor->runAs(Actor::ofUser($a), fn () => throw new \RuntimeException('x'));
        } catch (\RuntimeException) {
        }
        $this->assertSame('system', $actor->current()['type']);
        $this->assertSame('system', $actor->runAs(['type' => 'boss', 'label' => 'x', 'id' => null], fn () => $actor->current()['type']));
        $this->assertNull($actor->requestId());

        $link = $actor->runAs(Actor::ofUser($a), fn () => CoreExternalLink::create(['user_id' => $a->id, 'name' => 'S', 'url' => 'https://s.example.com']));
        $summary = $link->fresh()->authorship();
        $this->assertSame(['user', $a->user_email, $a->id], [$summary['created_by']['type'], $summary['created_by']['label'], $summary['created_by']['id']]);
        $this->assertNotNull($summary['created_by']['at']);
        $this->assertSame($a->user_email, $summary['updated_by']['label']);

        DB::table('core_external_links')->where('id', $link->id)->update(['created_by_type' => null, 'created_by_label' => null, 'created_by_id' => null]);
        $this->assertSame(['unknown', 'unknown', null], array_values(array_slice($link->fresh()->authorship()['created_by'], 0, 3)));
    }

    /**
     * @description The admin gets the author in a resource, a public answer never.
     * @input CoreExternalLinkResource of a link created by A, for a request of a signed-in user and
     *   for an anonymous request.
     * @output The six author keys with A's e-mail and the history type; none for the anonymous request.
     */
    public function test_resource_shows_the_author_only_to_an_admin(): void
    {
        $a = $this->user();
        $link = app(Actor::class)->runAs(Actor::ofUser($a), fn () => CoreExternalLink::create(['user_id' => $a->id, 'name' => 'R', 'url' => 'https://r.example.com']));

        $admin = Request::create('/api/core/external_links');
        $admin->setUserResolver(fn () => $a);
        $data = (new CoreExternalLinkResource($link->fresh()))->toArray($admin);
        $this->assertSame($a->user_email, $data['created_by_label']);
        $this->assertSame($a->id, $data['updated_by_id']);
        $this->assertSame('core_external_link', $data['history_type']);

        $anonymous = (new CoreExternalLinkResource($link->fresh()))->toArray(Request::create('/x'));
        $this->assertSame([], array_intersect_key($anonymous, array_flip(Authorship::COLUMNS)));
        $this->assertArrayNotHasKey('history_type', $anonymous);
    }

    /**
     * @description A list of a model with an author can be filtered by it without declaring it.
     * @input Links of A (created by A) and one created by the system; GET core/external_links with
     *   conditions created_by_type = user, created_by_label contains A's e-mail; created_by_type
     *   = boss.
     * @output Only A's links; 422 for an unknown type.
     */
    public function test_list_filter_by_author(): void
    {
        $a = $this->signIn($this->userWith(['core-external-links-view', 'core-external-links-create']));
        $this->postJson('/api/core/external_links', ['name' => 'Mine', 'url' => 'https://m.example.com'])->assertCreated();
        app(Actor::class)->runAs(Actor::of(Actor::SYSTEM), fn () => CoreExternalLink::create(['user_id' => $a->id, 'name' => 'System', 'url' => 'https://s.example.com']));

        $query = fn (array $conditions) => $this->getJson('/api/core/external_links?conditions=' . urlencode(json_encode($conditions)));
        $this->assertSame(['Mine'], collect($query([['f' => 'created_by_type', 'o' => 'eq', 'v' => 'user']])->assertOk()->json('data'))->pluck('name')->all());
        $this->assertSame(['Mine'], collect($query([['f' => 'created_by_label', 'o' => 'contains', 'v' => $a->user_email]])->json('data'))->pluck('name')->all());
        $this->assertSame(['System'], collect($query([['f' => 'updated_by_type', 'o' => 'eq', 'v' => 'system']])->json('data'))->pluck('name')->all());
        $query([['f' => 'created_by_type', 'o' => 'eq', 'v' => 'boss']])->assertStatus(422);
    }

    /**
     * @description The fields of the author come also for a relation (a list scoped to its owner),
     *   never for a plain query builder of a table without a model (logs).
     * @input ListFilter::apply() on a HasMany of the user (its links) with created_by_type = user; on
     *   DB::table('core_external_links') with the same condition.
     * @output The relation keeps the link created by the admin; the plain query answers 422
     *   (an unknown field).
     */
    public function test_list_filter_on_a_relation_and_a_plain_query(): void
    {
        $a = $this->user();
        app(Actor::class)->runAs(Actor::ofUser($a), fn () => CoreExternalLink::create(['user_id' => $a->id, 'name' => 'Rel', 'url' => 'https://rel.example.com']));
        $request = Request::create('/x', 'GET', ['conditions' => json_encode([['f' => 'created_by_type', 'o' => 'eq', 'v' => 'user']])]);

        $relation = $a->hasMany(CoreExternalLink::class, 'user_id');
        \App\Support\Http\ListFilter::apply($relation, $request, []);
        $this->assertSame(['Rel'], $relation->pluck('name')->all());

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        \App\Support\Http\ListFilter::apply(DB::table('core_external_links'), $request, []);
    }

    /**
     * @description The migration helper: the columns added to a table with rows mark them
     *   `unknown`; a second run changes nothing; dropFrom() removes them; a missing table is
     *   skipped.
     * @input A table with one row; addTo() twice; dropFrom() twice; addTo('missing').
     * @output The row: created_by / updated_by unknown, ids null; no columns after dropFrom.
     */
    public function test_migration_helper(): void
    {
        Schema::create('authorship_probe', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        DB::table('authorship_probe')->insert(['name' => 'old']);

        Authorship::addTo('authorship_probe');
        Authorship::addTo('authorship_probe');
        $row = (array) DB::table('authorship_probe')->first();
        $this->assertSame(['unknown', 'unknown', null, 'unknown', 'unknown', null],
            [$row['created_by_type'], $row['created_by_label'], $row['created_by_id'], $row['updated_by_type'], $row['updated_by_label'], $row['updated_by_id']]);

        Authorship::dropFrom('authorship_probe');
        Authorship::dropFrom('authorship_probe');
        $this->assertFalse(Schema::hasColumn('authorship_probe', 'created_by_type'));
        Authorship::addTo('missing_table');
        $this->assertFalse(Schema::hasTable('missing_table'));
    }

    /**
     * @description Every model of the scope carries the author and every table of the test
     *   schemas has its columns (a model without them would fail on save).
     * @input The models of the migrations (issue #82).
     * @output Each uses HasAuthorship and its table has created_by_type.
     */
    public function test_models_of_the_scope(): void
    {
        foreach ([User::class, CoreExternalLink::class, \App\Models\Core\CoreRole::class, \App\Models\Core\CoreCalendarEvent::class,
            \App\Models\Core\CoreAttachment::class, \App\Models\Legal\DocumentVersion::class] as $class) {
            $model = new $class();
            $this->assertTrue(method_exists($model, 'authorship'), $class);
            $this->assertTrue(Schema::hasColumn($model->getTable(), 'created_by_type'), $class);
        }
    }
}
