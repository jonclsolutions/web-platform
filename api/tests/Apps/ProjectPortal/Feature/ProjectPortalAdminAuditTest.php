<?php

/**
 * @file ProjectPortalAdminAuditTest.php
 * @path api/tests/Apps/ProjectPortal/Feature/ProjectPortalAdminAuditTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the audit of the project portal admin (2026-11, PP-01 … PP-22):
 *   team e-mails never go to the client's contact, a private project sends its clients nothing,
 *   switching to private / a new portal address ends the client sessions, signing one account out
 *   of every device, a thread opened by the team, the order options of the create form, the
 *   "needs attention" counts of the dashboard, no admin order creation, the data migration and the
 *   retention of projects with recent activity.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\ProjectPortal\Support\ProjectFixtures, Mail / Storage fakes.
 */

namespace Tests\Apps\ProjectPortal\Feature;

use App\Apps\ProjectPortal\Mail\ProjectClientUpdateMail;
use App\Apps\ProjectPortal\Mail\ProjectTeamNotificationMail;
use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Models\ProjectAccount;
use App\Apps\ProjectPortal\Models\ProjectApproval;
use App\Apps\ProjectPortal\Models\ProjectPortalLog;
use App\Apps\ProjectPortal\Models\ProjectSession;
use App\Apps\ProjectPortal\Models\ProjectThread;
use App\Apps\ProjectPortal\Models\SalesLead;
use App\Apps\ProjectPortal\Models\SalesOrder;
use App\Apps\ProjectPortal\Services\ProjectNotifier;
use App\Apps\ProjectPortal\Services\ProjectPortalRetentionSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Apps\ProjectPortal\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * @description Admin API of the project portal after the audit of 2026-11.
 */
class ProjectPortalAdminAuditTest extends TestCase
{
    use ProjectFixtures;

    /** @description Permissions of an administrator who manages projects. */
    private const PROJECTS = ['project-portal-projects-view', 'project-portal-projects-create', 'project-portal-projects-update'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        Mail::fake();
    }

    /**
     * @description A client decision on an approval goes to the team - without an assignee to every
     *   administrator who can answer, never to the project's contact e-mail (PP-01).
     * @input Project without assignee (contact pm@example.com); one administrator with the update
     *   permission; notifyApprovalDecided(); then the project gets the administrator as assignee.
     * @output ProjectTeamNotificationMail to the administrator only, none to pm@example.com; true.
     */
    public function test_approval_decision_goes_to_the_team_not_the_client(): void
    {
        $project = $this->project();
        $admin = $this->userWith(['project-portal-projects-update']);
        $approval = $project->approvals()->create(['title' => 'Design', 'status' => 'approved', 'requested_at' => now()]);

        $this->assertTrue(app(ProjectNotifier::class)->notifyApprovalDecided($project, $approval, 'approved'));

        Mail::assertQueued(ProjectTeamNotificationMail::class, fn ($mail) => $mail->hasTo($admin->user_email));
        Mail::assertNotQueued(ProjectTeamNotificationMail::class, fn ($mail) => $mail->hasTo('pm@example.com'));
    }

    /**
     * @description A private project sends its clients nothing (PP-03): no update e-mail of a reply,
     *   no invitation (422 PROJECT_PRIVATE, also when adding an account with an invitation - nothing
     *   stored); an account without an invitation can still be prepared. Public again → e-mails.
     * @input Private project, account with e-mail and replies on; admin reply; POST invite; POST
     *   account with send_invitation; POST account with a password; project public; admin reply.
     * @output No ProjectClientUpdateMail; 422 PROJECT_PRIVATE ×2 and no new account; 201; one
     *   ProjectClientUpdateMail to the account.
     */
    public function test_private_project_sends_clients_nothing(): void
    {
        $this->signIn($this->userWith(self::PROJECTS));
        $project = $this->project(['visibility' => 'private']);
        $account = $this->portalAccount($project, 'anna', 'Anna', ['email' => 'anna@client.cz', 'notify_replies' => true]);
        $thread = $this->thread($project, [], [['customer', 'Hi']]);

        $this->postJson("/api/project-portal/project-threads/{$thread->id}/reply", ['body' => 'Hello'])->assertCreated();
        Mail::assertNotQueued(ProjectClientUpdateMail::class);

        $this->postJson("/api/project-portal/projects/{$project->id}/accounts/{$account->id}/invite")
            ->assertStatus(422)->assertJsonPath('error_code', 'PROJECT_PRIVATE');
        $this->postJson("/api/project-portal/projects/{$project->id}/accounts", ['username' => 'petr', 'display_name' => 'Petr', 'email' => 'petr@client.cz', 'send_invitation' => true, 'with_password' => false])
            ->assertStatus(422)->assertJsonPath('error_code', 'PROJECT_PRIVATE');
        $this->assertSame(0, ProjectAccount::where('username', 'petr')->count());
        $this->postJson("/api/project-portal/projects/{$project->id}/accounts", ['username' => 'petr', 'display_name' => 'Petr'])->assertCreated();

        $project->update(['visibility' => 'public']);
        $this->postJson("/api/project-portal/project-threads/{$thread->id}/reply", ['body' => 'Again'])->assertCreated();
        Mail::assertQueued(ProjectClientUpdateMail::class, fn ($mail) => $mail->hasTo('anna@client.cz'));
    }

    /**
     * @description Switching a project to private ends the sessions of its clients at once, so a
     *   later switch back does not bring them back signed in; other projects keep theirs (PP-03).
     * @input Project A with 2 sessions, project B with 1; PUT A private; PUT A private again.
     * @output meta.ended_sessions 2, A has no session, B keeps 1, log "(2 client sessions ended)";
     *   then ended_sessions 0.
     */
    public function test_switching_to_private_ends_client_sessions(): void
    {
        $this->signIn($this->userWith(self::PROJECTS));
        [$a, $b] = [$this->project(), $this->project()];
        $this->portalSession($a);
        $this->portalSession($a, $this->portalAccount($a, 'anna', 'Anna'));
        $this->portalSession($b);

        $this->putJson("/api/project-portal/projects/{$a->id}", ['visibility' => 'private'])->assertOk()->assertJsonPath('meta.ended_sessions', 2);
        $this->assertSame([0, 1], [ProjectSession::where('project_id', $a->id)->count(), ProjectSession::where('project_id', $b->id)->count()]);
        $this->assertPortalLog('update', '(2 client sessions ended)');
        $this->putJson("/api/project-portal/projects/{$a->id}", ['visibility' => 'private'])->assertOk()->assertJsonPath('meta.ended_sessions', 0);
    }

    /**
     * @description New address of the portal (PP-13): a new token, every session of the project
     *   ends, the old address answers 404; another project is not touched; permission, 404, log.
     * @input Project A (2 accounts signed in), project B (1 session); viewer POST; POST A; GET old
     *   address with the old session; POST unknown project.
     * @output 403; 200 with a new access_token and public_url, meta.ended_sessions 2, B keeps 1
     *   session, log access_token_rotate; old address 404; 404.
     */
    public function test_new_portal_address(): void
    {
        [$a, $b] = [$this->project(), $this->project()];
        $old = $a->access_token;
        $session = $this->portalSession($a);
        $this->portalSession($a, $this->portalAccount($a, 'anna', 'Anna'));
        $this->portalSession($b);

        $this->signIn($this->userWith(['project-portal-projects-view']));
        $this->postJson("/api/project-portal/projects/{$a->id}/access-token")->assertForbidden();

        $this->signIn($this->userWith(self::PROJECTS));
        $data = $this->postJson("/api/project-portal/projects/{$a->id}/access-token")->assertOk()->assertJsonPath('meta.ended_sessions', 2)->json('data');
        $this->assertNotSame($old, $data['access_token']);
        $this->assertStringEndsWith('/projects/' . $data['access_token'], $data['public_url']);
        $this->assertSame([0, 1], [ProjectSession::where('project_id', $a->id)->count(), ProjectSession::where('project_id', $b->id)->count()]);
        $this->assertPortalLog('access_token_rotate', '(2 client sessions ended)');

        $this->withCredentials()->withUnencryptedCookie(\App\Apps\ProjectPortal\Support\PortalCookie::NAME, $session)
            ->getJson("/api/projects/public/{$old}")->assertNotFound();
        $this->postJson('/api/project-portal/projects/999/access-token')->assertNotFound();
    }

    /**
     * @description Signing one account out of every device (PP-13): only its sessions end - another
     *   account of the same project (e.g. signed in in the same browser) keeps its session; the
     *   password stays; IDOR guard; permission; log.
     * @input Accounts klient (2 sessions) and anna (1 session) of one project; viewer POST; POST for
     *   klient; POST for klient through another project.
     * @output 403; meta.ended_sessions 2, active_sessions 0, anna keeps 1, password hash unchanged,
     *   log account_sessions_end; 404.
     */
    public function test_sign_one_account_out_of_every_device(): void
    {
        $project = $this->project();
        $klient = $project->accounts()->sole();
        $anna = $this->portalAccount($project, 'anna', 'Anna');
        $this->portalSession($project, $klient);
        $this->portalSession($project, $klient);
        $this->portalSession($project, $anna);
        $hash = $klient->password_hash;
        $url = "/api/project-portal/projects/{$project->id}/accounts/{$klient->id}/sessions/end";

        $this->signIn($this->userWith(['project-portal-projects-view']));
        $this->postJson($url)->assertForbidden();

        $this->signIn($this->userWith(self::PROJECTS));
        $this->postJson($url)->assertOk()->assertJsonPath('meta.ended_sessions', 2)->assertJsonPath('data.active_sessions', 0);
        $this->assertSame([0, 1], [$klient->sessions()->count(), $anna->sessions()->count()]);
        $this->assertSame($hash, $klient->fresh()->password_hash);
        $this->assertPortalLog('account_sessions_end', '(2 sessions ended)');

        $other = $this->project();
        $this->postJson("/api/project-portal/projects/{$other->id}/accounts/{$klient->id}/sessions/end")->assertNotFound();
    }

    /**
     * @description The team opens a thread with the client (PP-14): it waits for the client, the
     *   creator is its assignee, the client accounts that want replies get an e-mail (none for a
     *   private project), the client sees it in the portal; validation, permission, 404, log
     *   without the text.
     * @input Account anna (e-mail, replies on); viewer POST; POST {subject, priority, body, file};
     *   POST invalid; private project POST; unknown project.
     * @output 403; 201 {opened_by admin, waiting_on customer, assignee = creator, 1 admin message
     *   with 1 file}; ProjectClientUpdateMail (kind thread) to anna; log thread_create without the
     *   body; 422 subject / priority / body; private 201 and no more e-mail; 404.
     */
    public function test_team_opens_a_thread(): void
    {
        $project = $this->project();
        $this->portalAccount($project, 'anna', 'Anna', ['email' => 'anna@client.cz', 'notify_replies' => true]);
        $url = "/api/project-portal/projects/{$project->id}/threads";
        $payload = ['subject' => 'Hosting', 'priority' => 'medium', 'body' => 'Secret hosting details'];

        $this->signIn($this->userWith(['project-portal-projects-view']));
        $this->postJson($url, $payload)->assertForbidden();

        $admin = $this->signIn($this->userWith(self::PROJECTS, ['full_name' => 'Jana Správce']));
        $this->post($url, $payload + ['attachments' => [$this->upload('plan.pdf')]], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.opened_by', 'admin')->assertJsonPath('data.waiting_on', 'customer')
            ->assertJsonPath('data.assignee_id', $admin->id)->assertJsonPath('data.messages.0.author_type', 'admin')
            ->assertJsonPath('data.messages.0.author_label', 'Jana Správce')->assertJsonCount(1, 'data.messages.0.attachments');
        Mail::assertQueued(ProjectClientUpdateMail::class, fn ($mail) => $mail->hasTo('anna@client.cz') && $mail->kind === ProjectClientUpdateMail::KIND_THREAD);
        $this->assertPortalLog('thread_create', '(1 client e-mails)');
        $this->assertStringNotContainsString('Secret hosting', json_encode(ProjectPortalLog::latest('id')->first()->context_data));
        $this->assertSame('Hosting', ProjectThread::sole()->subject);

        $this->postJson($url, ['priority' => 'urgent'])->assertStatus(422)->assertJsonValidationErrors(['subject', 'priority', 'body']);
        $project->update(['visibility' => 'private']);
        $this->postJson($url, $payload)->assertCreated();
        Mail::assertQueuedCount(1);
        $this->postJson('/api/project-portal/projects/999/threads', $payload)->assertNotFound();
    }

    /**
     * @description Orders of the create form (PP-09): id, client, created and the project of the
     *   order - no contact data, no description; no export log (PP-08); needs the create
     *   permission of projects (not the orders' view).
     * @input Orders A (with a project) and B; viewer of projects; creator of projects.
     * @output 403; [B, A] newest first with exactly {id, client_name, created_at, project_id}, A's
     *   project id, B null; no portal log row.
     */
    public function test_order_options_of_the_create_form(): void
    {
        $a = $this->salesOrder(['client_name' => 'Acme']);
        $b = $this->salesOrder(['client_name' => 'Beta']);
        $project = $this->project(['order_id' => $a->id]);

        $this->signIn($this->userWith(['project-portal-projects-view']));
        $this->getJson('/api/project-portal/projects/order-options')->assertForbidden();

        $this->signIn($this->userWith(['project-portal-projects-create']));
        $data = $this->getJson('/api/project-portal/projects/order-options')->assertOk()->json('data');
        $this->assertSame([$b->id, $a->id], array_column($data, 'id'));
        $this->assertSame(['id', 'client_name', 'created_at', 'project_id'], array_keys($data[0]));
        $this->assertSame([null, $project->id], array_column($data, 'project_id'));
        $this->assertSame(0, ProjectPortalLog::count());
    }

    /**
     * @description "Needs attention" of the dashboard (PP-18, the shared endpoint
     *   core/dashboard/attention with module=project-portal - ProjectPortalDashboardSource): the
     *   counts the administrator may see, each with the link of the list preset that shows the same
     *   records; the presets of the project list filter accordingly.
     * @input Project W (thread waiting on the team), P (pending approval), C (overdue step), O
     *   (overdue completion), F (finished, overdue step); open lead without contact 20 days; order
     *   without project; user with all views; user with the leads only; GET projects?preset=….
     * @output 6 items [waiting 1, approvals_pending 1, checkpoints_overdue 1, projects_overdue 1,
     *   leads_follow_up 1, orders_without_project 1] with their links; leads only → 1 item;
     *   without the dashboard permission no item; presets list W / P / C.
     */
    public function test_attention_counts_of_the_dashboard(): void
    {
        $w = $this->project(['name' => 'W']);
        $this->thread($w, [], [['customer', 'Hello?']]);
        $p = $this->project(['name' => 'P']);
        $p->approvals()->create(['title' => 'Design', 'status' => ProjectApproval::STATUS_PENDING, 'requested_at' => now()]);
        $c = $this->project(['name' => 'C']);
        $c->checkpoints()->create(['label' => 'Design', 'status' => 'active', 'due_date' => now()->subDay()->toDateString()]);
        $this->project(['name' => 'O', 'estimated_completion_to' => now()->subDays(3)->toDateString()]);
        $f = $this->project(['name' => 'F', 'status' => 'finished']);
        $f->checkpoints()->create(['label' => 'Late', 'status' => 'new', 'due_date' => now()->subDay()->toDateString()]);
        $lead = $this->lead(['status' => 'new']);
        $lead->forceFill(['created_at' => now()->subDays(20), 'last_contact_date' => null])->save();
        $this->salesOrder();

        $this->signIn($this->userWith(['view-project-portal', 'project-portal-view-dashboard', 'project-portal-projects-view', 'project-portal-sales-leads-view', 'project-portal-sales-orders-view']));
        $items = $this->getJson('/api/core/dashboard/attention?module=project-portal')->assertOk()->json('data.items');
        $this->assertSame(['waiting', 'approvals_pending', 'checkpoints_overdue', 'projects_overdue', 'leads_follow_up', 'orders_without_project'], array_column($items, 'key'));
        $this->assertSame([1, 1, 1, 1, 1, 1], array_column($items, 'count'));
        $this->assertSame('/admin/project-portal/projects?preset=checkpoints_overdue', $items[2]['link']);
        $this->assertSame('/admin/project-portal/sales-orders?preset=without_project', $items[5]['link']);

        $names = fn (string $preset) => array_column($this->getJson("/api/project-portal/projects?preset={$preset}")->json('data'), 'name');
        $this->assertSame(['W'], $names('waiting'));
        $this->assertSame(['P'], $names('approvals_pending'));
        $this->assertSame(['C'], $names('checkpoints_overdue'));

        $this->signIn($this->userWith(['view-project-portal', 'project-portal-view-dashboard', 'project-portal-sales-leads-view']));
        $this->assertSame(['leads_follow_up'], array_column($this->getJson('/api/core/dashboard/attention?module=project-portal')->json('data.items'), 'key'));
        $this->signIn($this->userWith(['view-project-portal', 'project-portal-projects-view']));
        $this->getJson('/api/core/dashboard/attention?module=project-portal')->assertOk()->assertJsonPath('data.items', []);
    }

    /**
     * @description Only the client creates an order (PP-10): the administration has no create route.
     * @input Sysadmin POST /api/project-portal/sales_orders with a valid order.
     * @output 405, no order stored.
     */
    public function test_administration_cannot_create_orders(): void
    {
        $this->signIn($this->sysadmin());
        $this->postJson('/api/project-portal/sales_orders', [
            'client_name' => 'Acme', 'client_email' => 'jan@acme.cz', 'order_description' => 'Shop',
            'dataProcessingAgreement' => true, 'tosAgreement' => true,
        ])->assertStatus(405);
        $this->assertSame(0, SalesOrder::count());
    }

    /**
     * @description The data migration (PP-04 / PP-10): the old lead text becomes `order_received`,
     *   the English salesman text of an order without a lead becomes null, the create permission of
     *   orders goes with its role / account assignments; other data untouched.
     * @input Lead "Inquiry form submitted", lead "new"; order "Order without a lead", order "Petr";
     *   permission granted by a role and to an account; run the migration.
     * @output order_received / new; null / Petr; no permission row, no assignment.
     */
    public function test_data_migration(): void
    {
        $old = $this->lead();
        DB::table('project_portal_sales_leads')->where('id', $old->id)->update(['status' => 'Inquiry form submitted']);
        $open = $this->lead(['status' => 'new']);
        $without = $this->salesOrder(['salesman_name' => 'Order without a lead']);
        $with = $this->salesOrder();
        $user = $this->userWith(['project-portal-sales-orders-create']);
        $permission = $this->permission('project-portal-sales-orders-create');
        $user->explicitPermissions()->attach($permission->id);

        $migration = require base_path('app/Apps/ProjectPortal/Database/Migrations/2026_11_30_000009_project_portal_orders_and_leads_audit.php');
        $migration->up();

        $this->assertSame([SalesLead::STATUS_ORDER_RECEIVED, 'new'], [$old->fresh()->status, $open->fresh()->status]);
        $this->assertSame([null, 'Petr'], [$without->fresh()->salesman_name, $with->fresh()->salesman_name]);
        $this->assertFalse(DB::table('core_permissions')->where('permission_key', 'project-portal-sales-orders-create')->exists());
        $this->assertSame(0, DB::table('core_role_permissions')->where('permission_id', $permission->id)->count()
            + DB::table('user_permissions')->where('permission_id', $permission->id)->count());
    }

    /**
     * @description Retention of projects (PP-22): a project idle by its own change and its messages
     *   is kept while an approval, a client decision, an update or a step changed after the cut-off.
     * @input Five projects changed 12 years ago: one idle, one with a recent approval change, one
     *   with a recent client decision, one with a recent update, one with a recent step change;
     *   purge('projects', 10 years ago).
     * @output 1 project deleted (the idle one), the four others kept.
     */
    public function test_retention_counts_every_activity(): void
    {
        $long = now()->subYears(12);
        $make = function (string $name) use ($long): Project {
            $project = $this->project(['name' => $name]);
            Project::whereKey($project->id)->update(['updated_at' => $long]);

            return $project;
        };
        $idle = $make('Idle');
        $approval = $make('Approval')->approvals()->create(['title' => 'A', 'status' => 'pending', 'requested_at' => $long]);
        $decided = $make('Decision')->approvals()->create(['title' => 'B', 'status' => 'approved', 'requested_at' => $long]);
        ProjectApproval::whereKey($decided->id)->update(['updated_at' => $long]);
        $decided->decisions()->create(['decision' => 'approved', 'author_label' => 'Anna']);
        $make('Update')->updates()->create(['title' => 'U', 'body' => 'x']);
        $make('Step')->checkpoints()->create(['label' => 'S']);

        $deleted = app(ProjectPortalRetentionSource::class)->purge('projects', now()->subYears(10));

        $this->assertSame(1, $deleted);
        $this->assertNull(Project::withTrashed()->find($idle->id));
        $this->assertSame(['Approval', 'Decision', 'Update', 'Step'], Project::orderBy('id')->pluck('name')->all());
        $this->assertNotNull($approval->fresh());
    }
}
