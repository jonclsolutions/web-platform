<?php

/**
 * @file RecordHistoryTest.php
 * @path api/tests/Apps/ProjectPortal/Feature/RecordHistoryTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The history of records in the project portal (issue #82): a project with its parts
 *   (client accounts, checkpoints, approvals, decisions of the client - through the approval -,
 *   threads), the client as "public"; an attachment in the history of its sales order; an
 *   attachment of a part (an approval) has no history of its own.
 * @dependencies
 * - Tests\TestCase, ProjectFixtures; the client portal (session cookie), the endpoint
 *   core/record-history/{type}/{id}.
 */

namespace Tests\Apps\ProjectPortal\Feature;

use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Support\PortalCookie;
use App\Models\Core\CoreRecordHistory;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\ProjectPortal\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * @description Project portal records in the history.
 */
class RecordHistoryTest extends TestCase
{
    use ProjectFixtures;

    /** @var Project Project with the portal of the client. */
    private Project $portal;

    /**
     * @description A project with a portal (no real e-mails).
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->portal = $this->project(['name' => 'Eshop', 'access_token' => 'portal-token']);
    }

    /**
     * @description The parts of a project and the decision of the client in its history.
     * @input A checkpoint changed, an approval with an attachment, a thread; the client decides
     *   in the portal; GET core/record-history/project_portal_project/{id} as an admin with
     *   project-portal-projects-view.
     * @output Entries of the account, the checkpoint (created, updated with its label), the approval,
     *   the thread and the decision - the decision and the approval's change by "public"; no entry of
     *   the attachment of the approval; 403 with another permission.
     */
    public function test_project_with_its_parts_and_the_client(): void
    {
        $checkpoint = $this->portal->checkpoints()->create(['label' => 'Design']);
        $checkpoint->update(['status' => 'done']);
        $approval = $this->portal->approvals()->create(['title' => 'Homepage', 'status' => 'pending', 'requested_at' => now()]);
        $approval->attachments()->create(['disk' => 'private', 'path' => 'x/a.pdf', 'original_filename' => 'a.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 1]);
        $this->thread($this->portal, ['subject' => 'Logo']);

        $session = $this->portalSession($this->portal);
        $this->withCredentials()->withUnencryptedCookie(PortalCookie::NAME, $session)
            ->postJson('/api/projects/public/portal-token/approvals/' . $approval->id . '/decision', ['decision' => 'approved'])->assertOk();

        $this->signIn($this->userWith(['project-portal-projects-view']));
        $entries = collect($this->getJson("/api/core/record-history/project_portal_project/{$this->portal->id}?per_page=100")->assertOk()->json('data'));
        $rows = $entries->map(fn ($entry) => [$entry['record']['type'], $entry['event'], $entry['record']['label']])->all();

        foreach ([
            ['project_portal_account', 'created', 'klient'],
            ['project_portal_checkpoint', 'created', 'Design'],
            ['project_portal_checkpoint', 'updated', 'Design'],
            ['project_portal_approval', 'created', 'Homepage'],
            ['project_portal_thread', 'created', 'Logo'],
            ['project_portal_approval_decision', 'created', null],
            ['project_portal_approval', 'updated', 'Homepage'],
            ['project_portal_project', 'created', null],
        ] as $row) {
            $this->assertContains($row, $rows);
        }
        $this->assertSame(['public'], $entries->whereIn('record.type', ['project_portal_approval_decision'])->pluck('actor.type')->unique()->values()->all());
        $this->assertSame(0, CoreRecordHistory::where('record_type', 'core_attachment')->count());
        $this->assertSame('project-portal', $this->getJson("/api/core/record-history/project_portal_project/{$this->portal->id}")->json('meta.log_app'));

        $this->signIn($this->userWith(['project-portal-sales-orders-view']));
        $this->getJson("/api/core/record-history/project_portal_project/{$this->portal->id}")->assertForbidden();
    }

    /**
     * @description A client account deleted for good keeps its entries in the history of the
     *   project, but without its name and its personal values (audit 2026-12-03 #24).
     * @input An account eva (Eva Nová, eva@client.cz) created and renamed; deleted.
     * @output Its entries (created, updated, deleted) have no label; display_name and email only
     *   "hidden"; other fields (username) keep their values.
     */
    public function test_deleted_client_account_is_scrubbed(): void
    {
        $account = $this->portalAccount($this->portal, 'eva', 'Eva Nová', ['email' => 'eva@client.cz']);
        $account->update(['display_name' => 'Eva Nováková']);
        $account->delete();

        $entries = CoreRecordHistory::where('record_type', 'project_portal_account')->where('record_id', $account->id)->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'deleted'], $entries->pluck('event')->all());
        $this->assertSame([null, null, null], $entries->pluck('record_label')->all());
        $created = collect($entries[0]->changes)->keyBy('field');
        $this->assertSame(['field' => 'email', 'hidden' => true], $created['email']);
        $this->assertSame('eva', $created['username']['new']);
        $this->assertSame([['field' => 'display_name', 'hidden' => true]], $entries[1]->changes);
        $this->assertStringNotContainsString('eva@client.cz', json_encode($entries->toArray()));
    }

    /**
     * @description An attachment of a sales order is a part of its history; deleting the order for
     *   good removes it with the rest.
     * @input A sales order with an attachment brief.pdf; GET its history; forceDelete the order.
     * @output The attachment created named brief.pdf beside the order (its name, type and size -
     *   not the disk and path); the attachment deleted keeps its name; nothing after the deletion
     *   of the order.
     */
    public function test_attachment_of_a_sales_order(): void
    {
        $order = $this->salesOrder();
        $order->attachments()->create(['disk' => 'private', 'path' => 'x/brief.pdf', 'original_filename' => 'brief.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 1]);
        $this->signIn($this->userWith(['project-portal-sales-orders-view']));

        $entries = $this->getJson("/api/core/record-history/project_portal_sales_order/{$order->id}")->assertOk()->json('data');
        $this->assertSame([['core_attachment', 'brief.pdf', false], ['project_portal_sales_order', null, true]],
            array_map(fn ($entry) => [$entry['record']['type'], $entry['record']['label'], $entry['record']['own']], $entries));

        // where the file is stored is not part of the history (audit #14)
        $this->assertSame(['original_filename', 'mime_type', 'size_bytes'], array_column($entries[0]['changes'], 'field'));
        // an attachment is not a person: deleted, it keeps its name in the history (3rd round #34)
        $order->attachments()->first()->delete();
        $kept = CoreRecordHistory::where('record_type', 'core_attachment')->orderBy('id')->get();
        $this->assertSame(['brief.pdf', 'brief.pdf'], $kept->pluck('record_label')->all());
        $this->assertSame('brief.pdf', $kept[0]->changes[0]['new']);

        $order->forceDelete();
        $this->assertSame(0, CoreRecordHistory::where('record_type', 'project_portal_sales_order')->orWhere('parent_type', 'project_portal_sales_order')->count());
    }
}
