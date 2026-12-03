<?php

/**
 * @file SalesOrderTest.php
 * @path api/tests/Apps/ProjectPortal/Feature/SalesOrderTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the sales orders (SalesOrderController): the public order
 *   form (with or without a one-time lead link, attachments, confirmation e-mail, rate limit)
 *   and the admin list / edit / delete / trash.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\ProjectPortal\Support\ProjectFixtures; Storage / Mail fakes.
 */

namespace Tests\Apps\ProjectPortal\Feature;

use App\Apps\ProjectPortal\Mail\SalesOrderReceivedMail;
use App\Apps\ProjectPortal\Models\SalesLead;
use App\Apps\ProjectPortal\Models\SalesOrder;
use App\Apps\ProjectPortal\Models\ProjectPortalLog;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Apps\ProjectPortal\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * @description POST /api/project-portal/public/sales-orders and /api/project-portal/sales_orders.
 */
class SalesOrderTest extends TestCase
{
    use ProjectFixtures;

    /** @var string[] All sales order permissions. */
    private const ALL = ['project-portal-sales-orders-view', 'project-portal-sales-orders-update', 'project-portal-sales-orders-delete'];

    /**
     * @description Fake attachment disk.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        $this->fakeCaptcha();
    }

    /**
     * @description A valid order form body.
     * @param array<string, mixed> $overrides Field overrides.
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'client_name' => 'Acme s.r.o.', 'client_email' => 'order@acme.cz', 'order_description' => 'An e-shop',
            'dataProcessingAgreement' => '1', 'tosAgreement' => '1', 'lead_token' => $this->leadLink(),
        ] + $this->captcha(), $overrides);
    }

    /**
     * @description Token of the order-form link of a new lead (each link works once - VP-05: no
     *   order without one).
     * @param array<string, mixed> $attributes Lead attributes.
     * @return string
     */
    private function leadLink(array $attributes = []): string
    {
        static $n = 0;
        $token = 'lead-link-' . (++$n) . '-' . bin2hex(random_bytes(4));
        $this->lead(['public_token' => $token] + $attributes);

        return $token;
    }

    /**
     * @description No order without the link of a lead (VP-05): the form is refused before anything
     *   is stored. With the link the order keeps both consents with their time and the privacy
     *   policy / terms versions of the page's language (VP-13); the salesman typed by a script is
     *   ignored (the lead's); the answer is the id only (VP-23); the attachment is stored; the
     *   confirmation e-mail is queued.
     * @input POST without lead_token; GDPR + terms published in cz; POST with the link of a lead of
     *   salesman Petr, salesman_name 'Me', one attachment.
     * @output 422 lead_token, no order; 201 {id}; consent_at, both version ids, salesman Petr,
     *   1 attachment; mail queued; portal log 'create' by the order id, without a copy of the
     *   client's data or the file names (GDPR); admin detail shows the versions.
     */
    public function test_public_order_needs_a_lead_link_and_keeps_the_consents(): void
    {
        Mail::fake();
        $this->postJson('/api/project-portal/public/sales-orders', $this->payload(['lead_token' => null]))
            ->assertStatus(422)->assertJsonValidationErrors(['lead_token']);
        $this->assertSame(0, SalesOrder::count());

        $gdpr = $this->publishLegalDocument('gdpr');
        $tos = $this->publishLegalDocument('tos');
        $response = $this->post('/api/project-portal/public/sales-orders', $this->payload([
            'attachments' => [$this->upload('spec.pdf')], 'salesman_name' => 'Me', 'lead_token' => $this->leadLink(['salesman_name' => 'Petr']),
        ]), ['Accept' => 'application/json'])->assertCreated();

        $order = SalesOrder::sole();
        $this->assertSame(['data' => ['id' => $order->id]], $response->json());
        $this->assertSame(['Petr', true, true, $gdpr->id, $tos->id], [$order->salesman_name, $order->data_processing_agreement, $order->tos_agreement,
            $order->privacy_policy_version_id, $order->terms_version_id]);
        $this->assertNotNull($order->consent_at);
        $this->assertCount(1, $order->attachments);
        Mail::assertQueued(SalesOrderReceivedMail::class, fn ($mail) => $mail->hasTo('order@acme.cz'));
        $this->assertPortalLog('create', 'Created sales order ID: ' . $order->id);
        $context = ProjectPortalLog::latest('id')->first()->context_data;
        $this->assertSame([], array_values(array_intersect(array_keys($context), [...SalesOrder::AUDIT_MASKED, 'attachments'])));

        $this->signIn($this->userWith(['project-portal-sales-orders-view']));
        $this->getJson("/api/project-portal/sales_orders/{$order->id}")->assertOk()
            ->assertJsonPath('data.privacy_policy.document', 'gdpr')->assertJsonPath('data.terms.document', 'tos')
            ->assertJsonPath('data.terms.version', 1);
    }

    /**
     * @description With a lead link the order is bound to the lead, takes over its salesman,
     *   marks the link as used and moves the lead status; the link works once only.
     * @input Lead (salesman Petr) with token T; POST with lead_token T twice; POST with an unknown token.
     * @output 201 {lead_id, salesman 'Petr'}; lead status 'order_received' (a valid state that needs
     *   no follow-up, PP-04), token used;
     *   then 410 and 404 (logged as rejected).
     */
    public function test_public_order_with_one_time_lead_link(): void
    {
        Mail::fake();
        $lead = $this->lead(['public_token' => 'lead-token', 'salesman_name' => 'Petr']);

        $this->postJson('/api/project-portal/public/sales-orders', $this->payload(['lead_token' => 'lead-token']))->assertCreated();
        $this->assertSame([$lead->id, 'Petr'], [SalesOrder::sole()->lead_id, SalesOrder::sole()->salesman_name]);
        $lead->refresh();
        $this->assertSame(SalesLead::STATUS_ORDER_RECEIVED, $lead->status);
        $this->assertSame(0, SalesLead::needsFollowUp()->whereKey($lead->id)->count());
        $this->assertNotNull($lead->public_token_used_at);

        $this->postJson('/api/project-portal/public/sales-orders', $this->payload(['lead_token' => 'lead-token']))
            ->assertStatus(410)->assertJsonPath('message', 'This form has already been submitted once and the link cannot be used again.');
        $this->postJson('/api/project-portal/public/sales-orders', $this->payload(['lead_token' => 'unknown']))
            ->assertStatus(404)->assertJsonPath('message', 'The link is invalid or has expired.');
        $this->assertSame(1, SalesOrder::count());
        $this->assertPortalLog('error', 'rejected (token)');
    }

    /**
     * @description The public form ignores a `lead_id` (no existence check that could be used to
     *   probe lead ids, finding #2) - only the lead_token binds an order to a lead.
     * @input POST with the link of lead A and lead_id of another existing lead B; POST with an
     *   unknown lead_id 999999.
     * @output both 201, each order bound to the lead of its link (same answer for existing /
     *   unknown ids).
     */
    public function test_public_order_ignores_lead_id(): void
    {
        Mail::fake();
        $other = $this->lead();
        $this->postJson('/api/project-portal/public/sales-orders', $this->payload(['lead_id' => $other->id]))->assertCreated();
        $this->postJson('/api/project-portal/public/sales-orders', $this->payload(['lead_id' => 999999]))->assertCreated();
        $this->assertSame(0, SalesOrder::where('lead_id', $other->id)->count());
        $this->assertSame(2, SalesOrder::whereNotNull('lead_id')->count());
    }

    /**
     * @description Validation: agreements required, attachment type and count; SVG (it can carry a
     *   script) is not accepted any more.
     * @input POST without agreements and with an .exe attachment; valid POST with an SVG attachment.
     * @output 422 dataProcessingAgreement, tosAgreement, attachments.0; 422 attachments.0, nothing stored.
     */
    public function test_public_order_validation(): void
    {
        $this->post('/api/project-portal/public/sales-orders', [
            'client_name' => 'A', 'client_email' => 'a@b.cz', 'order_description' => 'x', 'attachments' => [$this->upload('x.exe', 1, 'application/octet-stream')],
        ] + $this->captcha(), ['Accept' => 'application/json'])->assertStatus(422)
            ->assertJsonValidationErrors(['dataProcessingAgreement', 'tosAgreement', 'attachments.0', 'lead_token']);

        $this->post('/api/project-portal/public/sales-orders', $this->payload(['attachments' => [$this->uploadWithContent('logo.svg', self::SVG_XSS)]]), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors(['attachments.0']);
        $this->assertSame(0, SalesOrder::count());
    }

    /**
     * @description A failing e-mail is logged, a database error answers 500.
     * @input Mailer broken + valid POST; then sales orders INSERT fails.
     * @output 201 + portal log 'error' "Failed to send confirmation email"; 500 "Sales order creation failed.".
     */
    public function test_public_order_mail_and_database_errors(): void
    {
        $this->breakMailer();
        $this->postJson('/api/project-portal/public/sales-orders', $this->payload())->assertCreated();
        $this->assertPortalLog('error', 'Failed to send confirmation email');

        $this->failOn('project_portal_sales_orders', 'INSERT');
        $this->postJson('/api/project-portal/public/sales-orders', $this->payload())->assertStatus(500)->assertJson(['message' => 'Sales order creation failed.']);
    }

    /**
     * @description Admin list: permission, search, filters, trash, export (logged), the lead; no
     *   project data (the project portal finds the project of an order itself).
     * @input A (lead L, ico 123, yesterday), B ('Beta', salesman Karel), C trashed.
     * @output Each filter returns the expected order; lead of A; no project_id key.
     */
    public function test_admin_index(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/project-portal/sales_orders')->assertStatus(403);

        $this->signIn($this->userWith(['project-portal-sales-orders-view']));
        $lead = $this->lead();
        $a = $this->salesOrder(['lead_id' => $lead->id, 'ico' => '123']);
        $a->forceFill(['created_at' => now()->subDay()])->save();
        $b = $this->salesOrder(['client_name' => 'Beta', 'salesman_name' => 'Karel', 'client_email' => 'x@beta.cz']);
        $this->salesOrder(['client_name' => 'Gone'])->delete();

        $ids = fn (string $q) => array_column($this->getJson("/api/project-portal/sales_orders?{$q}")->json('data'), 'id');
        $this->assertSame([$b->id, $a->id], $ids(''));
        $this->assertSame([$b->id], $ids('search=Karel'));
        $this->assertSame([$a->id], $ids("lead_id={$lead->id}"));
        $this->assertSame([$a->id], $ids('ico=123'));
        $this->assertSame([$b->id], $ids('client_email=beta'));
        $this->assertSame([$a->id], $ids('created_at=' . now()->subDay()->setTimezone(config('app.display_timezone'))->toDateString()));
        $this->assertSame(['Gone'], array_column($this->getJson('/api/project-portal/sales_orders?only_trashed=1')->json('data'), 'client_name'));
        $this->getJson("/api/project-portal/sales_orders?id={$a->id}")->assertJsonPath('data.0.lead.id', $lead->id)->assertJsonPath('data.0.project_id', null);
        $project = $this->project(['order_id' => $a->id]);
        $this->getJson("/api/project-portal/sales_orders?id={$a->id}")->assertJsonPath('data.0.project_id', $project->id);
        $this->assertCount(2, $this->getJson('/api/project-portal/sales_orders?no_pagination=1')->json('data'));
        // A full list is not an export (PP-08); page size capped, wildcards literal (PP-07).
        $this->assertSame(0, ProjectPortalLog::where('event_type', 'export')->count());
        $this->getJson('/api/project-portal/sales_orders?per_page=500')->assertJsonPath('meta.per_page', 100);
        $this->assertSame([], $ids('search=%25'));
    }

    /**
     * @description Detail, edit (attachments added), 404s, database errors. What the client ordered
     *   stays as sent (PP-11): the description, the consents, the language and the lead are ignored;
     *   the contact data, the salesman and the internal note change; the log names the changed
     *   fields without their values.
     * @input Order: GET; PUT {client_name, internal_note, order_description, data_processing_agreement,
     *   lead_id, lang, attachments: [a.pdf]}; PUT invalid e-mail; PUT /999; failing UPDATE.
     * @output 200; 200 with the new name, note and attachment, description / consent / lead / language
     *   unchanged, log "(client_name, internal_note)" without the values; 422; 404; 500.
     */
    public function test_show_and_update(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $order = $this->salesOrder();

        $this->getJson("/api/project-portal/sales_orders/{$order->id}")->assertOk()->assertJsonPath('data.client_name', 'Acme s.r.o.');
        $this->getJson('/api/project-portal/sales_orders/999')->assertStatus(404);
        $before = $order->fresh();
        $lead = $this->lead();
        $this->post("/api/project-portal/sales_orders/{$order->id}", ['_method' => 'PUT', 'client_name' => 'Acme 2', 'internal_note' => 'Call first',
            'order_description' => 'Changed', 'data_processing_agreement' => '0', 'lead_id' => $lead->id, 'lang' => 'en', 'attachments' => [$this->upload('a.pdf')]], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.client_name', 'Acme 2')->assertJsonPath('data.internal_note', 'Call first')->assertJsonCount(1, 'data.attachments');
        $after = $order->fresh();
        $this->assertSame([$before->order_description, $before->data_processing_agreement, $before->lead_id, $before->lang],
            [$after->order_description, $after->data_processing_agreement, $after->lead_id, $after->lang]);
        $this->assertPortalLog('update', "Updated sales order ID: {$order->id} (client_name, internal_note)");
        $this->assertStringNotContainsString('Call first', json_encode(ProjectPortalLog::latest('id')->first()->context_data));
        $this->putJson("/api/project-portal/sales_orders/{$order->id}", ['client_email' => 'nope'])->assertStatus(422)->assertJsonValidationErrors(['client_email']);
        $this->putJson('/api/project-portal/sales_orders/999', ['client_name' => 'x'])->assertStatus(404);

        $this->failOn('project_portal_sales_orders', 'UPDATE');
        $this->putJson("/api/project-portal/sales_orders/{$order->id}", ['client_name' => 'Boom'])->assertStatus(500)->assertJson(['message' => 'Sales order update failed.']);
    }

    /**
     * @description Delete (permanent removes files - only from the trash, PP-06), bulk delete,
     *   restore, empty trash, 404s and database errors.
     * @input Orders A, B (attachment), C, D (attachment, trashed); actions in sequence (force of an
     *   active order refused / skipped, files kept); failures.
     * @output As expected; files deleted.
     */
    public function test_delete_restore_and_trash(): void
    {
        $this->signIn($this->userWith(self::ALL));
        [$a, $b, $c, $d] = [$this->salesOrder(), $this->salesOrder(), $this->salesOrder(), $this->salesOrder()];
        $this->attach($b, 'web/sales_orders/b.pdf');
        $this->attach($c, 'web/sales_orders/c.pdf');
        $this->attach($d, 'web/sales_orders/d.pdf');

        $this->deleteJson("/api/project-portal/sales_orders/{$a->id}")->assertNoContent();
        $this->deleteJson("/api/project-portal/sales_orders/{$b->id}?force_delete=1")->assertStatus(422)->assertJsonPath('error_code', 'MOVE_TO_TRASH_FIRST');
        Storage::disk('private')->assertExists('web/sales_orders/b.pdf');
        $b->delete();
        $this->deleteJson("/api/project-portal/sales_orders/{$b->id}?force_delete=1")->assertNoContent();
        Storage::disk('private')->assertMissing('web/sales_orders/b.pdf');
        $this->deleteJson('/api/project-portal/sales_orders/999')->assertStatus(404);
        $this->postJson("/api/project-portal/sales_orders/{$a->id}/restore")->assertOk();
        $this->postJson('/api/project-portal/sales_orders/999/restore')->assertStatus(404);
        $this->postJson('/api/project-portal/sales_orders/bulk-delete', ['ids' => [$a->id, 999]])->assertOk()->assertJsonPath('data.deleted_count', 1);
        $this->postJson('/api/project-portal/sales_orders/bulk-delete', ['ids' => [$c->id], 'force_delete' => true])->assertOk()->assertJsonPath('data.deleted_count', 0);
        Storage::disk('private')->assertExists('web/sales_orders/c.pdf');
        $c->delete();
        $this->postJson('/api/project-portal/sales_orders/bulk-delete', ['ids' => array_merge([$c->id], range(3000, 3060)), 'force_delete' => true])->assertOk()->assertJsonPath('data.deleted_count', 1);
        Storage::disk('private')->assertMissing('web/sales_orders/c.pdf');
        $this->postJson('/api/project-portal/sales_orders/bulk-delete', [])->assertStatus(422);
        $d->delete();
        $this->deleteJson('/api/project-portal/sales_orders/force-delete-all')->assertNoContent();
        Storage::disk('private')->assertMissing('web/sales_orders/d.pdf');
        $this->assertSame(0, SalesOrder::onlyTrashed()->count());

        $e = $this->salesOrder();
        $f = $this->salesOrder();
        $f->delete();
        $this->failOn('project_portal_sales_orders', 'UPDATE');
        $this->deleteJson("/api/project-portal/sales_orders/{$e->id}")->assertStatus(500);
        $this->postJson('/api/project-portal/sales_orders/bulk-delete', ['ids' => [$e->id]])->assertStatus(500);
        $this->postJson("/api/project-portal/sales_orders/{$f->id}/restore")->assertStatus(500);
        $this->failOn('project_portal_sales_orders', 'DELETE');
        $this->deleteJson('/api/project-portal/sales_orders/force-delete-all')->assertStatus(500);
    }

    /**
     * @description The reminder of orders without a project needs the project view AND the
     *   orders; a project of an order removes the order from it.
     * @input Orders A, B; project of A; account with the projects only; account with the projects
     *   and the orders.
     * @output Projects only: no reminder; with the orders: count 1, link of the orders (preset without_project).
     */
    public function test_orders_without_a_project(): void
    {
        $a = $this->salesOrder();
        $this->salesOrder(['client_name' => 'Beta']);
        $this->project(['order_id' => $a->id]);
        $range = '/api/core/agenda?from=' . now()->setTimezone(config('app.display_timezone'))->toDateString() . '&to=' . now()->addDays(10)->setTimezone(config('app.display_timezone'))->toDateString();

        $this->signIn($this->userWith(['view-project-portal', 'project-portal-projects-view']));
        $this->assertSame([], $this->getJson($range)->assertOk()->json('data.reminders'));

        $this->signIn($this->userWith(['view-project-portal', 'project-portal-projects-view', 'project-portal-sales-orders-view']));
        $reminder = collect($this->getJson($range)->assertOk()->json('data.reminders'))->firstWhere('type', 'orders_without_project');
        $this->assertSame([1, 'project-portal', '/admin/project-portal/sales-orders?preset=without_project'], [$reminder['count'], $reminder['module'], $reminder['link']]);
    }

    /**
     * @description The project of an order: the list filters by the order and names the lead and
     *   the order; an order belongs to one project only; unknown ids are refused.
     * @input Lead + order; project A of the order, project B; PUT B with the order of A; PUT A
     *   with its own order; POST with unknown ids.
     * @output order_id filter = [A]; lead_id / order_id of A; 422 order_id; 200; 422 order_id + lead_id.
     */
    public function test_project_of_an_order(): void
    {
        $this->signIn($this->userWith(['project-portal-projects-view', 'project-portal-projects-create', 'project-portal-projects-update']));
        $lead = $this->lead();
        $order = $this->salesOrder(['lead_id' => $lead->id]);
        $a = $this->project(['lead_id' => $lead->id, 'order_id' => $order->id]);
        $b = $this->project();

        $this->assertSame([$a->id], array_column($this->getJson("/api/project-portal/projects?order_id={$order->id}")->json('data'), 'id'));
        $this->getJson("/api/project-portal/projects?id={$a->id}")
            ->assertJsonPath('data.0.lead_id', $lead->id)
            ->assertJsonPath('data.0.order_id', $order->id);
        $this->putJson("/api/project-portal/projects/{$b->id}", ['order_id' => $order->id])->assertStatus(422)->assertJsonValidationErrors(['order_id']);
        $this->putJson("/api/project-portal/projects/{$a->id}", ['order_id' => $order->id])->assertOk();
        $this->postJson('/api/project-portal/projects', ['name' => 'X', 'visibility' => 'public', 'order_id' => 999, 'lead_id' => 999])
            ->assertStatus(422)->assertJsonValidationErrors(['order_id', 'lead_id']);
    }
}
