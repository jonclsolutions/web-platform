<?php

/**
 * @file ButtonTest.php
 * @path api/tests/Apps/Helpdesk/Feature/ButtonTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the button of the client's administration (HelpdeskButtonController):
 *   the real request of the core (SupportLink) accepted, the filled-in entry, the refusals, the end of
 *   the entry with a new key.
 * @dependencies Tests\TestCase, SupportLink, CoreSupportSetting.
 */

namespace Tests\Apps\Helpdesk\Feature;

use App\Apps\Helpdesk\Models\HelpdeskProject;
use App\Apps\Helpdesk\Models\HelpdeskSession;
use App\Apps\Helpdesk\Models\HelpdeskTicket;
use App\Apps\Helpdesk\Support\HelpdeskCookie;
use App\Models\Core\CoreSupportSetting;
use App\Support\Support\SupportLink;
use App\Support\SystemStatus\StatusReporter;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * @description POST /api/helpdesk/button.
 */
class ButtonTest extends TestCase
{
    private HelpdeskProject $project;
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'app.version' => '2026.12.9', 'app.frontend_url' => 'https://central.example',
            'support.page_url' => 'https://central.example/helpdesk', 'support.link_url' => 'https://central.example/api/helpdesk/button']);
        $this->app->forgetInstance('encrypter');
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Mail::fake();
        $this->project = HelpdeskProject::create(['name' => 'E-shop', 'client' => 'Firma', 'type' => 'admin']);
        $this->key = $this->project->renewKey();
        $this->project->save();
    }

    /**
     * @description Sends a signed request.
     * @param array<string, mixed> $values Body.
     * @param array<string, string> $headers Overrides of the headers.
     * @param string|null $secret Another secret.
     * @return TestResponse
     */
    private function button(array $values = [], array $headers = [], ?string $secret = null): TestResponse
    {
        $body = (string) json_encode($values + ['format' => 1, 'email' => 'eva@firma.cz', 'name' => 'Eva Malá', 'page' => '/admin/shop/orders', 'version' => '2026.12.9', 'lang' => 'cz']);
        $timestamp = $headers['Timestamp'] ?? (string) now()->getTimestamp();
        $nonce = $headers['Nonce'] ?? bin2hex(random_bytes(16));
        $signature = 'sha256=' . StatusReporter::sign($secret ?? substr($this->key, -64), $timestamp, $nonce, $body);

        return $this->call('POST', '/api/helpdesk/button', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_SUPPORT_ID' => $headers['Id'] ?? $this->project->public_id,
            'HTTP_X_SUPPORT_TIMESTAMP' => $timestamp, 'HTTP_X_SUPPORT_NONCE' => $nonce, 'HTTP_X_SUPPORT_SIGNATURE' => $headers['Signature'] ?? $signature], $body);
    }

    /**
     * @description A request of an entry.
     * @param string $token Token of the session.
     * @param string $method Method.
     * @param string $path Path.
     * @param array<string, mixed> $body Body.
     * @return TestResponse
     */
    private function client(string $token, string $method, string $path, array $body = []): TestResponse
    {
        return $this->call($method, "/api/helpdesk/public{$path}", $body, [HelpdeskCookie::NAME => $token], [], ['HTTP_ACCEPT' => 'application/json']);
    }

    /**
     * @description The two sides speak together: the core of a client asks with its stored key, the
     *   address it gets opens the page with everything filled in; the test names the project.
     * @input SupportLink::test() and open() with the request handed over to the real endpoint; the token opened twice.
     * @output ok + 'E-shop'; https://central.example/cs/helpdesk#<token>; the filled-in entry; then LINK_INVALID; the last use noted.
     */
    public function test_the_core_and_the_helpdesk_together(): void
    {
        CoreSupportSetting::create(['secret' => $this->key, 'secret_changed_at' => now()]);
        Http::fake(function (ClientRequest $request) {
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
            foreach (['Id', 'Timestamp', 'Nonce', 'Signature'] as $name) {
                $server['HTTP_X_SUPPORT_' . strtoupper($name)] = $request->header("X-Support-{$name}")[0];
            }
            $answer = $this->call('POST', '/api/helpdesk/button', [], [], [], $server, $request->body());

            return Http::response($answer->json(), $answer->status());
        });

        $this->assertSame(['result' => 'ok', 'project' => 'E-shop'], SupportLink::test());
        $this->assertNull($this->project->fresh()->secret_used_at);
        $opened = SupportLink::open(['email' => 'Eva@Firma.cz', 'name' => 'Eva Malá', 'page' => '/admin/shop/orders', 'lang' => 'cz']);
        $this->assertTrue($opened['is_direct']);
        $this->assertSame(1, preg_match('~^https://central\.example/cs/helpdesk#([0-9a-f]{64})$~', $opened['url'], $match));
        $this->assertNotNull($this->project->fresh()->secret_used_at);

        $this->postJson('/api/helpdesk/public/open', ['token' => $match[1]])->assertOk()->assertJson(['data' => [
            'is_verified' => true, 'can_report' => true, 'has_general' => false, 'email' => 'eva@firma.cz', 'name' => 'Eva Malá', 'place' => '/admin/shop/orders', 'version' => '2026.12.9',
            'projects' => [['id' => $this->project->public_id, 'name' => 'E-shop']],
        ]]);
        $this->postJson('/api/helpdesk/public/open', ['token' => $match[1]])->assertStatus(422);
    }

    /**
     * @description Every wrong request is the same 401: a changed signature, an unknown / closed project,
     *   one without a key, an old time, a repeated nonce, a missing header, a large body.
     * @input Each case alone.
     * @output 401 with the same message; no entry stored but the one of the first use of the nonce.
     */
    public function test_refusals(): void
    {
        $other = HelpdeskProject::create(['name' => 'Bez klíče', 'client' => 'B', 'type' => 'web']);
        $nonce = bin2hex(random_bytes(16));
        $this->button([], ['Nonce' => $nonce])->assertOk();
        $answers = [
            $this->button([], ['Nonce' => $nonce]),
            $this->button([], [], str_repeat('a', 64)),
            $this->button([], ['Id' => 'hdp_' . str_repeat('0', 24)]),
            $this->button([], ['Id' => $other->public_id]),
            $this->button([], ['Timestamp' => (string) (now()->getTimestamp() - 301)]),
            $this->button([], ['Signature' => 'x']),
            $this->button(['name' => str_repeat('a', 9000)]),
        ];
        $this->project->forceFill(['is_closed' => true])->save();
        $answers[] = $this->button();
        foreach ($answers as $answer) {
            $answer->assertStatus(401)->assertExactJson(['message' => 'The request is not valid.']);
        }
        $this->assertSame(1, HelpdeskSession::count());
    }

    /**
     * @description Wrong values of a signed request are 422; one project gets at most 30 links a minute.
     * @input A look-alike address, no name, a line break in the page; 31 requests.
     * @output 422 ×3; 429 for the last one.
     */
    public function test_values_and_limit(): void
    {
        foreach ([['email' => 'jána@firma.cz'], ['name' => ''], ['page' => "a\nb"]] as $values) {
            $this->button($values)->assertStatus(422);
        }
        for ($i = 0; $i < 27; $i++) {
            $this->button(['test' => true])->assertOk();
        }
        $this->button(['test' => true])->assertStatus(429);
    }

    /**
     * @description The entry of the button: reports only about its project (whatever is sent), sees all
     *   its reports, not of another project; the link of its report works for its author although he is no
     *   contact; a new key ends the entry; the link is valid 5 minutes.
     * @input A report with a foreign project; the lists; the link of the report; a new key; a link after 6 minutes.
     * @output source button, verified, its project; 2 reports; 200; 401; 422.
     */
    public function test_entry_of_the_button(): void
    {
        $foreign = HelpdeskProject::create(['name' => 'Cizí', 'client' => 'C', 'type' => 'web']);
        $values = ['email' => 'eva@firma.cz', 'reporter_name' => 'Eva Malá', 'place' => null, 'version' => null, 'lang' => 'cz'];
        [, $token] = HelpdeskSession::openLink(HelpdeskSession::newButtonLink($this->project, $values));
        $report = ['type' => 'question', 'description' => 'Jak exportuji objednávky?', 'name' => 'Eva Malá'];
        $this->client($token, 'POST', '/tickets', $report + ['project' => $foreign->public_id])->assertCreated();
        $ticket = HelpdeskTicket::sole();
        $this->assertSame([$this->project->id, 'button', true, 'eva@firma.cz'], [$ticket->project_id, $ticket->source, $ticket->is_verified, $ticket->reporter_email]);
        $base = $ticket->only($ticket->getFillable());
        HelpdeskTicket::create(['number' => 'HD-2026-0100', 'reporter_email' => 'kolega@firma.cz'] + $base);
        HelpdeskTicket::create(['number' => 'HD-2026-0101', 'project_id' => $foreign->id] + $base);
        $this->client($token, 'GET', '/tickets')->assertOk()->assertJsonCount(2, 'data');
        $this->client($token, 'GET', '/tickets/HD-2026-0101')->assertNotFound();
        $this->postJson('/api/helpdesk/public/open', ['token' => $ticket->linkToken()])->assertOk();

        $late = HelpdeskSession::newButtonLink($this->project, $values);
        $this->travel(2)->seconds();
        $this->client($token, 'GET', '/session')->assertOk();
        $this->project->renewKey();
        $this->project->save();
        $this->client($token, 'GET', '/session')->assertStatus(401);
        $this->travel(6)->minutes();
        $this->postJson('/api/helpdesk/public/open', ['token' => $late])->assertStatus(422);
    }
}
