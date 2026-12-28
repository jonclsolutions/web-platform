<?php

/**
 * @file TicketApiTest.php
 * @path api/tests/Apps/Helpdesk/Feature/TicketApiTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of handling the reports: the administration (TicketController - access,
 *   list, state, priority, answers, notes, deletion, own e-mails), the side of the client (own
 *   reports, the link of a report, answers), the e-mails and the retention.
 * @dependencies Tests\TestCase, CommonFixtures.
 */

namespace Tests\Apps\Helpdesk\Feature;

use App\Apps\Helpdesk\Mail\HelpdeskTeamMail;
use App\Apps\Helpdesk\Mail\HelpdeskTicketMail;
use App\Apps\Helpdesk\Models\HelpdeskLog;
use App\Apps\Helpdesk\Models\HelpdeskMessage;
use App\Apps\Helpdesk\Models\HelpdeskProject;
use App\Apps\Helpdesk\Models\HelpdeskSession;
use App\Apps\Helpdesk\Models\HelpdeskTicket;
use App\Apps\Helpdesk\Services\HelpdeskRetentionSource;
use App\Apps\Helpdesk\Support\HelpdeskCookie;
use App\Models\Core\CoreAttachment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description /api/helpdesk/tickets and /api/helpdesk/public/tickets.
 */
class TicketApiTest extends TestCase
{
    use CommonFixtures;

    private const MANAGER = ['view-helpdesk', 'helpdesk-tickets-view', 'helpdesk-tickets-manage'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'app.frontend_url' => 'https://central.example']);
        $this->app->forgetInstance('encrypter');
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->fakeCaptcha();
        Mail::fake();
        Storage::fake('private');
    }

    /**
     * @description A project with one contact (jana@firma.cz).
     * @param string $name Name.
     * @param string $email Address of the contact.
     * @return HelpdeskProject
     */
    private function project(string $name = 'E-shop', string $email = 'jana@firma.cz'): HelpdeskProject
    {
        $project = HelpdeskProject::create(['name' => $name, 'client' => 'Firma', 'type' => 'web']);
        $project->contacts()->create(['name' => 'Jana Nová', 'email' => $email]);

        return $project;
    }

    /**
     * @description A stored report.
     * @param array<string, mixed> $values Overrides.
     * @return HelpdeskTicket
     */
    private function ticket(array $values = []): HelpdeskTicket
    {
        return HelpdeskTicket::create($values + [
            'number' => HelpdeskTicket::nextNumber(), 'project_id' => null, 'source' => 'email', 'is_verified' => true, 'type' => 'bug', 'impact' => 'limited', 'status' => 'new',
            'description' => "Košík se\nnevyprázdní.", 'reporter_name' => 'Jana Nová', 'reporter_email' => 'jana@firma.cz', 'browser' => 'Firefox', 'lang' => 'cz', 'priority' => 'normal',
        ])->fresh();
    }

    /**
     * @description A request of the public page with the cookie of a session.
     * @param string $token Token of the session ('' = none).
     * @param string $method Method.
     * @param string $path Path below helpdesk/public.
     * @param array<string, mixed> $body Body.
     * @return TestResponse
     */
    private function client(string $token, string $method, string $path, array $body = []): TestResponse
    {
        return $this->call($method, "/api/helpdesk/public{$path}", array_diff_key($body, ['attachments' => 1]), $token === '' ? [] : [HelpdeskCookie::NAME => $token],
            ['attachments' => $body['attachments'] ?? []], ['HTTP_ACCEPT' => 'application/json']);
    }

    /**
     * @description A session of a contact.
     * @param string $email Address.
     * @return string Token of the cookie.
     */
    private function contact(string $email = 'jana@firma.cz'): string
    {
        return HelpdeskSession::openLink(HelpdeskSession::newLink($email, 'cz'))[1];
    }

    /**
     * @description Every endpoint: signed out 401, without the permission 403; a reader reads and
     *   switches his own e-mails, the rest is refused; deletion has its own permission.
     * @input The 7 endpoints as a guest, an account with the projects only, a reader, a manager.
     * @output 401 ×7; 403 ×7; the reader 200 ×4 and 403 ×3; the manager 403 on the deletion.
     */
    public function test_access(): void
    {
        $id = $this->ticket()->id;
        $read = [['GET', 'tickets'], ['GET', "tickets/{$id}"], ['GET', 'my-mail'], ['PUT', 'my-mail']];
        $write = [['PUT', "tickets/{$id}"], ['POST', "tickets/{$id}/messages"], ['DELETE', "tickets/{$id}"]];
        $call = fn (array $e) => $this->json($e[0], "/api/helpdesk/{$e[1]}", ['email' => true, 'body' => 'x', 'is_internal' => true, 'priority' => 'high']);
        foreach ([...$read, ...$write] as $endpoint) {
            $call($endpoint)->assertStatus(401);
        }
        $this->signIn($this->userWith(['view-helpdesk', 'helpdesk-projects-manage']));
        foreach ([...$read, ...$write] as $endpoint) {
            $call($endpoint)->assertStatus(403);
        }
        $this->signIn($this->userWith(['helpdesk-tickets-view']));
        foreach ($read as $endpoint) {
            $call($endpoint)->assertOk();
        }
        foreach ($write as $endpoint) {
            $call($endpoint)->assertStatus(403);
        }
        $this->signIn($this->userWith(self::MANAGER));
        $call($write[2])->assertStatus(403);
        $this->getJson('/api/helpdesk/tickets/999')->assertNotFound();
    }

    /**
     * @description The list: the views, the search over the report and its project, the filters; the
     *   row has a short one-line summary and no messages.
     * @input A new bug of E-shop, a resolved question without a project.
     * @output Each query returns the expected number.
     */
    public function test_list(): void
    {
        $open = $this->ticket(['project_id' => $this->project()->id]);
        $done = $this->ticket(['type' => 'question', 'impact' => null, 'status' => 'resolved', 'resolved_at' => now(), 'reporter_name' => 'Petr', 'description' => 'Kolik to stojí?']);
        $this->signIn($this->userWith(self::MANAGER));
        $numbers = fn (string $query) => array_column($this->getJson("/api/helpdesk/tickets?sort_by=number&sort_direction=asc&{$query}")->assertOk()->json('data'), 'number');
        $where = fn (string $f, string $v) => 'conditions=' . urlencode((string) json_encode([['f' => $f, 'o' => 'eq', 'v' => $v]]));

        $this->assertSame([$open->number, $done->number], $numbers(''));
        $this->assertSame([$open->number], $numbers('preset=open'));
        $this->assertSame([$done->number], $numbers('preset=resolved'));
        $this->assertSame([$open->number], $numbers('search=e-shop'));
        $this->assertSame([$done->number], $numbers('search=petr'));
        $this->assertSame([], $numbers('search=petr&preset=open'));
        $this->assertSame([$open->number], $numbers("project_id={$open->project_id}"));
        $this->assertSame([$open->number], $numbers($where('impact', 'limited')));
        $this->getJson('/api/helpdesk/tickets?preset=open')->assertJsonPath('data.0.summary', 'Košík se nevyprázdní.')
            ->assertJsonPath('data.0.project_name', 'E-shop')->assertJsonMissingPath('data.0.messages');
    }

    /**
     * @description The state and the priority: the solution sets its day and tells the reporter once;
     *   the priority, another state and the same state again send nothing; opening clears the day.
     * @input priority high; resolved ×2; in_progress; an unknown state.
     * @output One e-mail RESOLVED to the reporter; resolved_at set, then null; 422; 3 log rows without the text.
     */
    public function test_state_and_priority(): void
    {
        $ticket = $this->ticket();
        $this->signIn($this->userWith(self::MANAGER));
        $put = fn (array $body) => $this->putJson("/api/helpdesk/tickets/{$ticket->id}", $body);

        $put(['priority' => 'high'])->assertOk()->assertJsonPath('data.priority', 'high')->assertJsonPath('data.status', 'new');
        Mail::assertNothingQueued();
        $this->assertNotNull($put(['status' => 'resolved'])->assertOk()->json('data.resolved_at'));
        $put(['status' => 'resolved'])->assertOk();
        Mail::assertQueuedCount(1);
        Mail::assertQueued(HelpdeskTicketMail::class, fn (HelpdeskTicketMail $mail) => $mail->hasTo('jana@firma.cz') && $mail->kind === HelpdeskTicketMail::RESOLVED
            && $mail->envelope()->subject === "Hlášení {$ticket->number} je vyřešené");
        $put(['status' => 'in_progress'])->assertOk()->assertJsonPath('data.resolved_at', null);
        $put(['status' => 'x'])->assertStatus(422);
        $put(['priority' => null])->assertStatus(422);
        $this->assertSame(['ticket_updated', 'ticket_updated', 'ticket_updated'], HelpdeskLog::pluck('event_type')->all());
    }

    /**
     * @description An answer takes a new report over and goes to the reporter with its text; with the
     *   state resolved one e-mail only; an internal note sends nothing, changes no state and the client
     *   never sees it. The log has no text.
     * @input A note, an answer with a PNG, an answer with the state resolved; the detail of the client.
     * @output new → in_progress → resolved; 2 e-mails; the client sees 2 answers of the team without the name.
     */
    public function test_answers_and_notes(): void
    {
        $ticket = $this->ticket(['project_id' => $this->project()->id]);
        $user = $this->signIn($this->userWith(self::MANAGER));
        $post = fn (array $body) => $this->post("/api/helpdesk/tickets/{$ticket->id}/messages", $body, ['Accept' => 'application/json']);

        $post(['body' => 'TAJNÉ interní', 'is_internal' => '1', 'status' => 'resolved'])->assertCreated()->assertJsonPath('data.status', 'new');
        Mail::assertNothingQueued();
        $post(['body' => "Díváme se.\nDruhý řádek <b>", 'is_internal' => '0', 'attachments' => [UploadedFile::fake()->image('a.png')]])->assertCreated()->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.messages.1.author_name', $user->full_name)->assertJsonCount(1, 'data.messages.1.attachments');
        Mail::assertQueued(HelpdeskTicketMail::class, function (HelpdeskTicketMail $mail) use ($ticket) {
            $html = $mail->render();

            return $mail->kind === HelpdeskTicketMail::REPLY && str_contains($html, 'Druhý řádek &lt;b&gt;') && str_contains($html, "https://central.example/cs/helpdesk#{$ticket->linkToken()}");
        });
        $post(['body' => 'Opraveno.', 'is_internal' => '0', 'status' => 'resolved'])->assertCreated()->assertJsonPath('data.status', 'resolved');
        Mail::assertQueuedCount(2);
        $post(['body' => '', 'is_internal' => '0'])->assertStatus(422);
        $post(['body' => 'x'])->assertStatus(422);

        $seen = $this->client($this->contact(), 'GET', "/tickets/{$ticket->number}")->assertOk();
        $this->assertSame([['team', '', "Díváme se.\nDruhý řádek <b>"], ['team', '', 'Opraveno.']], array_map(fn (array $m) => [$m['author'], $m['author_name'], $m['body']], $seen->json('data.messages')));
        foreach (['TAJNÉ', $user->full_name, 'priority', 'browser'] as $hidden) {
            $this->assertStringNotContainsString($hidden, (string) json_encode($seen->json(), JSON_UNESCAPED_UNICODE));
        }
        $logs = (string) json_encode(HelpdeskLog::all(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Díváme', $logs);
        $this->assertStringNotContainsString('jana@firma.cz', $logs);
    }

    /**
     * @description A contact sees the reports of his projects (also of a colleague and with the code)
     *   and his own general questions, nothing else; the code sees none.
     * @input Reports: his project by a colleague, his general question, somebody's general question, another client's.
     * @output 2 in the list; 404 for the other two (detail and answer); [] and 404 for the code.
     */
    public function test_what_a_client_sees(): void
    {
        $mine = $this->project();
        $foreign = $this->project('Cizí', 'jiny@jinde.cz');
        $colleague = $this->ticket(['project_id' => $mine->id, 'reporter_email' => 'petr@firma.cz', 'source' => 'code', 'is_verified' => false]);
        $own = $this->ticket();
        $strangers = [$this->ticket(['reporter_email' => 'jiny@jinde.cz']), $this->ticket(['project_id' => $foreign->id, 'reporter_email' => 'jiny@jinde.cz'])];
        $token = $this->contact();

        $this->assertEqualsCanonicalizing([$colleague->number, $own->number], array_column($this->client($token, 'GET', '/tickets')->assertOk()->json('data'), 'number'));
        foreach ($strangers as $ticket) {
            $this->client($token, 'GET', "/tickets/{$ticket->number}")->assertNotFound();
            $this->client($token, 'POST', "/tickets/{$ticket->number}/messages", ['body' => 'x'])->assertNotFound();
        }
        [, $code] = HelpdeskSession::ofCode($mine, 'petr@firma.cz', 'cz');
        $this->client($code, 'GET', '/tickets')->assertOk()->assertExactJson(['data' => []]);
        $this->client($code, 'GET', "/tickets/{$colleague->number}")->assertNotFound();
        $this->client('', 'GET', '/tickets')->assertStatus(401);
        $this->assertSame(0, HelpdeskMessage::count());
    }

    /**
     * @description The link of a report (e-mail): opens only that report and does not end by use; it
     *   cannot send a new report; a changed token, another number and a removed contact are refused; a
     *   contact who is in stays in as he is.
     * @input The link of a report with the code; its session; broken links; the link of a contact's report before / after he is removed.
     * @output 200 with the number, can_report false; the other report 404; 403; 422 ×3; the same session without a new cookie; 422.
     */
    public function test_link_of_a_report(): void
    {
        $project = $this->project();
        $ticket = $this->ticket(['project_id' => $project->id, 'source' => 'code', 'is_verified' => false, 'reporter_email' => 'petr@firma.cz', 'reporter_name' => 'Petr']);
        $other = $this->ticket(['project_id' => $project->id]);
        $open = fn (string $token, string $cookie = '') => $this->client($cookie, 'POST', '/open', ['token' => $token]);

        $entered = $open($ticket->linkToken())->assertOk()->assertJsonPath('data.ticket', $ticket->number)->assertJsonPath('data.can_report', false)->assertJsonPath('data.projects', []);
        $cookie = $entered->getCookie(HelpdeskCookie::NAME, false)->getValue();
        $open($ticket->linkToken())->assertOk();
        $this->client($cookie, 'GET', '/session')->assertOk()->assertJsonPath('data.ticket', $ticket->number);
        $this->client($cookie, 'GET', "/tickets/{$ticket->number}")->assertOk();
        $this->client($cookie, 'GET', "/tickets/{$other->number}")->assertNotFound();
        $this->client($cookie, 'POST', '/tickets', ['type' => 'question', 'description' => 'Další hlášení tady', 'name' => 'Petr'])->assertStatus(403);

        [, $hash] = explode('.', $ticket->linkToken());
        foreach (["{$other->number}.{$hash}", $ticket->number . '.' . str_repeat('0', 64), 'HD-2026-9999.' . $hash] as $broken) {
            $open($broken)->assertStatus(422)->assertJsonPath('error_code', 'LINK_INVALID');
        }

        $contact = $this->contact();
        $kept = $open($other->linkToken(), $contact)->assertOk()->assertJsonPath('data.is_verified', true)->assertJsonPath('data.ticket', $other->number);
        $this->assertNull($kept->getCookie(HelpdeskCookie::NAME, false));
        $session = $open($other->linkToken())->assertOk()->getCookie(HelpdeskCookie::NAME, false)->getValue();
        $project->contacts()->delete();
        $open($other->linkToken())->assertStatus(422);
        $this->client($session, 'GET', '/session')->assertStatus(401);
    }

    /**
     * @description An answer of the client opens a waiting / resolved report again and is signed by
     *   who wrote it; an unread new report stays new; the attachments are stored.
     * @input The reporter in a resolved report with a PNG; a colleague in a new one; an empty text.
     * @output in_progress, resolved_at null, 'Petr Reportér', 1 attachment; new, 'Jana Nová'; 422.
     */
    public function test_answer_of_the_client(): void
    {
        $project = $this->project();
        $resolved = $this->ticket(['project_id' => $project->id, 'status' => 'resolved', 'resolved_at' => now(), 'reporter_email' => 'petr@firma.cz', 'reporter_name' => 'Petr Reportér', 'is_verified' => false, 'source' => 'code']);
        $new = $this->ticket(['project_id' => $project->id, 'reporter_email' => 'petr@firma.cz', 'reporter_name' => 'Petr Reportér']);
        [, $link] = HelpdeskSession::ofTicket($resolved);

        $this->client($link, 'POST', "/tickets/{$resolved->number}/messages", ['body' => 'Pořád nejde.', 'attachments' => [UploadedFile::fake()->image('a.png')]])->assertCreated()
            ->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.messages.0.author_name', 'Petr Reportér')->assertJsonCount(1, 'data.messages.0.attachments');
        $this->assertNull($resolved->fresh()->resolved_at);
        $this->client($this->contact(), 'POST', "/tickets/{$new->number}/messages", ['body' => 'Mně taky.'])->assertCreated()
            ->assertJsonPath('data.status', 'new')->assertJsonPath('data.messages.0.author_name', 'Jana Nová');
        $this->client($link, 'POST', "/tickets/{$resolved->number}/messages", ['body' => ' '])->assertStatus(422);
    }

    /**
     * @description SECURITY: a closed project takes no answer, not even by the link of an e-mail; its
     *   report can still be read.
     * @input A resolved report of a project closed since; reading; an answer; the project open again.
     * @output can_answer false; 409 PROJECT_CLOSED, still resolved, no message; 201.
     */
    public function test_a_closed_project_takes_no_answer(): void
    {
        $project = $this->project();
        $ticket = $this->ticket(['project_id' => $project->id, 'status' => 'resolved', 'resolved_at' => now(), 'source' => 'code']);
        [, $link] = HelpdeskSession::ofTicket($ticket);
        $answer = fn () => $this->client($link, 'POST', "/tickets/{$ticket->number}/messages", ['body' => 'Ještě něco.']);

        $project->forceFill(['is_closed' => true])->save();
        $this->client($link, 'GET', "/tickets/{$ticket->number}")->assertOk()->assertJsonPath('data.can_answer', false);
        $answer()->assertStatus(409)->assertJsonPath('error_code', 'PROJECT_CLOSED');
        $this->assertSame(['resolved', 0], [$ticket->fresh()->status, $ticket->messages()->count()]);
        $project->forceFill(['is_closed' => false])->save();
        $answer()->assertCreated()->assertJsonPath('data.can_answer', true);
    }

    /**
     * @description The e-mails to the team are off until an account switches them on; then a new
     *   report and an answer of the client come to it, without the text and the person; not to a
     *   blocked account or one without the permission. The reporter always gets the confirmation.
     * @input A report with nobody; my-mail on; a blocking report; an answer; the permission lost.
     * @output 1 e-mail (reporter); delivered true; subjects 'New report… – cannot work', 'Answer of the client…'; none after.
     */
    public function test_emails_to_the_team(): void
    {
        $project = $this->project();
        $token = $this->contact();
        $send = fn () => $this->client($token, 'POST', '/tickets', ['project' => $project->public_id, 'type' => 'bug', 'impact' => 'blocked', 'description' => 'TAJNÝ popis chyby', 'name' => 'Jana Nová'])->assertCreated()->json('data.number');
        $first = $send();
        Mail::assertQueuedCount(1);
        Mail::assertQueued(HelpdeskTicketMail::class, fn (HelpdeskTicketMail $mail) => $mail->kind === HelpdeskTicketMail::RECEIVED && $mail->hasTo('jana@firma.cz')
            && str_contains($mail->envelope()->subject, $first) && !str_contains($mail->render(), 'TAJNÝ'));

        $user = $this->signIn($this->userWith(self::MANAGER));
        $this->getJson('/api/helpdesk/my-mail')->assertExactJson(['data' => ['email' => false, 'delivered' => false]]);
        $this->putJson('/api/helpdesk/my-mail', ['email' => true])->assertExactJson(['data' => ['email' => true, 'delivered' => true]]);
        $this->putJson('/api/helpdesk/my-mail', ['email' => true])->assertOk();
        $this->assertSame(['mail_on'], HelpdeskLog::pluck('event_type')->all());
        $second = $send();
        Mail::assertQueued(HelpdeskTeamMail::class, function (HelpdeskTeamMail $mail) use ($user, $second) {
            $html = $mail->render();

            return $mail->hasTo($user->user_email) && $mail->envelope()->subject === "New report: {$second} – cannot work" && str_contains($html, "https://central.example/admin/helpdesk/tickets/{$mail->ticket->id}")
                && !str_contains($html, 'TAJNÝ') && !str_contains($html, 'Jana');
        });
        $this->client($token, 'POST', "/tickets/{$second}/messages", ['body' => 'Doplnění'])->assertCreated();
        Mail::assertQueued(HelpdeskTeamMail::class, 2);

        $user->roles()->first()->permissions()->detach();
        $send();
        $user->forceFill(['is_blocked' => true])->save();
        $send();
        Mail::assertQueued(HelpdeskTeamMail::class, 2);
    }

    /**
     * @description Deletion (own password) and the retention remove the report with its messages and
     *   files; the retention only reports resolved before the cut-off, never an open one.
     * @input DELETE without / with the password; reports resolved 3 years ago, yesterday, open for 5 years.
     * @output 403, 204, no files; 1 deleted, 2 left; 730 days by default; an unknown key refused.
     */
    public function test_deletion_and_retention(): void
    {
        $user = $this->signIn($this->userWith([...self::MANAGER, 'helpdesk-tickets-delete']));
        $withFiles = function (array $values) use ($user): HelpdeskTicket {
            $ticket = $this->ticket($values);
            $this->attach($ticket, "helpdesk/tickets/{$ticket->id}.pdf");
            $this->attach($ticket->messages()->create(['author' => 'team', 'author_name' => $user->full_name, 'body' => 'x']), "helpdesk/tickets/{$ticket->id}-m.pdf");

            return $ticket;
        };
        $ticket = $withFiles([]);
        $this->deleteJson("/api/helpdesk/tickets/{$ticket->id}")->assertStatus(403)->assertJsonPath('error_code', 'PASSWORD_CONFIRMATION_REQUIRED');
        $this->confirmPassword("helpdesk-ticket:{$ticket->id}");
        $this->deleteJson("/api/helpdesk/tickets/{$ticket->id}")->assertNoContent();
        $this->assertSame([0, 0, 0, []], [HelpdeskTicket::count(), HelpdeskMessage::count(), CoreAttachment::count(), Storage::disk('private')->allFiles()]);

        $withFiles(['status' => 'resolved', 'resolved_at' => now()->subYears(3)]);
        $recent = $withFiles(['status' => 'resolved', 'resolved_at' => now()->subDay()]);
        $open = $withFiles([]);
        HelpdeskTicket::whereKey($open->id)->update(['created_at' => now()->subYears(5), 'updated_at' => now()->subYears(5)]);
        $source = new HelpdeskRetentionSource();
        $this->assertSame(['helpdesk_tickets' => 730], $source->defaults());
        $this->assertSame(1, $source->purge('helpdesk_tickets', now()->subDays(730)));
        $this->assertSame([[$recent->id, $open->id], 4], [HelpdeskTicket::orderBy('id')->pluck('id')->all(), count(Storage::disk('private')->allFiles())]);
        $this->expectException(\InvalidArgumentException::class);
        $source->purge('x', now());
    }
}
