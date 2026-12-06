<?php

/**
 * @file ServerApiTest.php
 * @path api/tests/Apps/JsServers/Feature/ServerApiTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The registered servers of JS Servery (ServerController): sysadmin only (an account
 *   with every permission, a look-alike permission or a blocked sysadmin is refused and the refusal
 *   is a security event); adding (a new id and key shown once, `no-store`, the `.env` block, the key
 *   encrypted at rest and never in another answer or the log), validation of the name and the
 *   domain, editing, blocking, a new key and deleting (both with the own password), the limit of
 *   servers, the log rows, and the traces in the core log hidden from other accounts.
 * @dependencies Tests\TestCase.
 */

namespace Tests\Apps\JsServers\Feature;

use App\Apps\JsServers\Models\JsServersLog;
use App\Apps\JsServers\Models\JsServersServer;
use App\Models\Core\CoreSecurityEvent;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * @description /api/js-servers/servers.
 */
class ServerApiTest extends TestCase
{
    /** @description Every permission key an account could have - also look-alikes of the role and the tab. */
    private const EVERYTHING = ['view-core', 'view-web', 'core-logs-view', 'core-security-view', 'sysadmin', 'view-js-servers', 'js-servers-view-logs'];

    protected function setUp(): void
    {
        parent::setUp();
        // the keys are encrypted with APP_KEY (empty in the test environment)
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        $this->app->forgetInstance('encrypter');
    }

    /**
     * @description Adds a server as the signed-in account.
     * @param string $name Name.
     * @param string $domain Domain.
     * @return array<string, mixed> `data` of the answer (server + credentials).
     */
    private function add(string $name = 'Klient A', string $domain = 'klient-a.cz'): array
    {
        return $this->postJson('/api/js-servers/servers', ['name' => $name, 'domain' => $domain])->assertCreated()->json('data');
    }

    /**
     * @description Every endpoint is the sysadmin's only: signed out 401; an account with every
     *   permission (also `sysadmin` and `view-js-servers` as keys) 403 with a security event
     *   `permission_denied` (required sysadmin); a blocked sysadmin 403.
     * @input The 9 endpoints as a guest, as an account with everything, as a blocked sysadmin.
     * @output 401 ×9; 403 ×9 + 9 security events; 403 ×9; no server created.
     */
    public function test_only_the_sysadmin(): void
    {
        $endpoints = [['GET', 'servers'], ['POST', 'servers'], ['GET', 'servers/1'], ['PUT', 'servers/1'], ['PUT', 'servers/1/block'],
            ['POST', 'servers/1/key'], ['DELETE', 'servers/1'], ['GET', 'logs'], ['GET', 'logs/1']];
        $call = fn (string $method, string $path) => $this->json($method, "/api/js-servers/{$path}", ['name' => 'X', 'domain' => 'x.cz', 'blocked' => true]);

        foreach ($endpoints as [$method, $path]) {
            $call($method, $path)->assertStatus(401);
        }
        $this->signIn($this->userWith(self::EVERYTHING));
        foreach ($endpoints as [$method, $path]) {
            $call($method, $path)->assertStatus(403);
        }
        $this->assertSame(9, (int) CoreSecurityEvent::where('event_type', 'permission_denied')->sum('occurrences'));
        $this->signIn($this->sysadmin(['is_blocked' => true]));
        foreach ($endpoints as [$method, $path]) {
            $call($method, $path)->assertStatus(403);
        }
        $this->assertSame(0, JsServersServer::count());
    }

    /**
     * @description Adding a server: a new public id and a 64-hex key shown once with the address
     *   of the endpoint and the `.env` block, not cached; the key stored encrypted, hidden in every
     *   other answer and never in the log; the domain normalised.
     * @input POST { name ' Klient A ', domain ' Klient-A.CZ ' }; GET list; GET one; the stored row.
     * @output 201, no-store; data without key, name 'Klient A', domain 'klient-a.cz'; credentials:
     *   srv_ id, key, url https://api.example.com/api/js-servers/report, env with the 3 lines;
     *   the column is not the key, decrypts to it; list / one / log without the key; log row create.
     */
    public function test_adding_shows_the_key_once(): void
    {
        config(['app.url' => 'https://api.example.com/']);
        $this->signIn($this->sysadmin());

        $response = $this->postJson('/api/js-servers/servers', ['name' => ' Klient A ', 'domain' => ' Klient-A.CZ ']);
        $response->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Pragma', 'no-cache');
        $data = $response->json('data.server');
        $credentials = $response->json('data.credentials');

        $this->assertSame(['Klient A', 'klient-a.cz', false, 'never'], [$data['name'], $data['domain'], $data['is_blocked'], $data['state']]);
        $this->assertArrayNotHasKey('secret', $data);
        $this->assertArrayNotHasKey('key', $data);
        $this->assertMatchesRegularExpression(JsServersServer::REPORT_ID_PATTERN, $credentials['report_id']);
        $this->assertSame($data['report_id'], $credentials['report_id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $credentials['key']);
        $this->assertSame('https://api.example.com/api/js-servers/report', $credentials['url']);
        $this->assertSame("STATUS_REPORT_URL=https://api.example.com/api/js-servers/report\nSTATUS_REPORT_ID={$credentials['report_id']}\nSTATUS_REPORT_KEY={$credentials['key']}\n", $credentials['env']);

        $stored = (string) DB::table('js_servers_servers')->value('secret');
        $this->assertStringNotContainsString($credentials['key'], $stored);
        $this->assertSame($credentials['key'], Crypt::decryptString($stored));
        $this->assertStringNotContainsString($credentials['key'], $this->getJson('/api/js-servers/servers')->assertOk()->getContent());
        $this->assertStringNotContainsString($credentials['key'], $this->getJson("/api/js-servers/servers/{$data['id']}")->assertOk()->getContent());
        $this->assertStringNotContainsString($credentials['key'], (string) JsServersLog::all()->toJson());
        $this->assertSame(['create'], JsServersLog::pluck('event_type')->all());
        $this->assertStringContainsString('Server added: Klient A (klient-a.cz)', JsServersLog::value('description'));
    }

    /**
     * @description The name and the domain are checked: required; a name without control
     *   characters up to 120; a host name only (no scheme, port, path, IP address, single label,
     *   dashes at the ends, empty label) - an international domain in punycode is fine; unique.
     * @input Valid: example.cz, www.jonclsolutions.com, xn--hkyrky-ptac70bc.cz, a.b.c.example.eu;
     *   invalid domains and names; the same domain again.
     * @output 201 ×4; 422 with the field for each invalid; 422 domain for the duplicate.
     */
    public function test_the_name_and_domain_are_checked(): void
    {
        // more attempts than the limit of adding (20 a minute) - the limit is not under test here
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->signIn($this->sysadmin());
        foreach (['example.cz', 'www.jonclsolutions.com', 'xn--hkyrky-ptac70bc.cz', 'a.b.c.example.eu'] as $i => $domain) {
            $this->add("Server {$i}", $domain);
        }
        foreach (['', 'localhost', 'https://x.cz', 'x.cz:443', 'x.cz/path', '1.2.3.4', '-a.cz', 'a-.cz', 'a..cz', 'a.cz.', 'á.cz', 'a b.cz', str_repeat('a', 64) . '.cz'] as $domain) {
            $this->postJson('/api/js-servers/servers', ['name' => 'X', 'domain' => $domain])->assertStatus(422)->assertJsonValidationErrors('domain');
        }
        foreach (['', '   ', "two\nlines", str_repeat('n', 121), ['array']] as $name) {
            $this->postJson('/api/js-servers/servers', ['name' => $name, 'domain' => 'new.cz'])->assertStatus(422)->assertJsonValidationErrors('name');
        }
        $this->postJson('/api/js-servers/servers', ['name' => 'Again', 'domain' => 'EXAMPLE.cz'])->assertStatus(422)->assertJsonValidationErrors('domain');
        $this->assertSame(4, JsServersServer::count());
    }

    /**
     * @description Editing changes the name and the domain (the id and the key stay; its own domain
     *   is not a duplicate; another server's is); the log row names the old and the new values; no
     *   change = no log row; unknown ids 404.
     * @input Two servers; PUT the first with a new name and its domain; the same again; with the
     *   domain of the second; ids 999, abc, 19 digits.
     * @output 200 new name; one update row; 422 domain; 404 ×3; id and key unchanged.
     */
    public function test_editing(): void
    {
        $this->signIn($this->sysadmin());
        $first = $this->add('A', 'a.cz');
        $this->add('B', 'b.cz');

        $this->putJson("/api/js-servers/servers/{$first['server']['id']}", ['name' => 'A renamed', 'domain' => 'a.cz'])->assertOk()->assertJsonPath('data.name', 'A renamed');
        $this->putJson("/api/js-servers/servers/{$first['server']['id']}", ['name' => 'A renamed', 'domain' => 'a.cz'])->assertOk();
        $this->assertSame(1, JsServersLog::where('event_type', 'update')->count());
        $this->assertSame('Server changed: A (a.cz) → A renamed (a.cz)', JsServersLog::where('event_type', 'update')->value('description'));
        $this->putJson("/api/js-servers/servers/{$first['server']['id']}", ['name' => 'A', 'domain' => 'b.cz'])->assertStatus(422)->assertJsonValidationErrors('domain');
        foreach (['999', 'abc', str_repeat('9', 19)] as $id) {
            $this->getJson("/api/js-servers/servers/{$id}")->assertNotFound();
            $this->putJson("/api/js-servers/servers/{$id}", ['name' => 'A', 'domain' => 'z.cz'])->assertNotFound();
        }
        $server = JsServersServer::find($first['server']['id']);
        $this->assertSame([$first['credentials']['report_id'], $first['credentials']['key']], [$server->report_id, $server->secret]);
    }

    /**
     * @description The own note of a server (issue #89): stored with adding, changed alone (one log
     *   row without its text), kept when the request has no note, an empty one is null; too long
     *   or with a control character refused; lines allowed.
     * @input Add with a note; PUT a new note only; PUT without the key note; PUT name + note;
     *   PUT note '  '; 1001 characters; a NUL character; two lines.
     * @output note in the answers; log 'Note of the server changed: A (a.cz)' without the text;
     *   kept; 'Server changed: A (a.cz) → B (a.cz), note changed'; null; 422 ×2; the two lines.
     */
    public function test_the_note(): void
    {
        $this->signIn($this->sysadmin());
        $created = $this->postJson('/api/js-servers/servers', ['name' => 'A', 'domain' => 'a.cz', 'note' => ' Hosting Wedos '])
            ->assertCreated()->assertJsonPath('data.server.note', 'Hosting Wedos')->json('data.server');
        $url = "/api/js-servers/servers/{$created['id']}";

        $this->putJson($url, ['name' => 'A', 'domain' => 'a.cz', 'note' => 'Hosting Forpsi'])->assertOk()->assertJsonPath('data.note', 'Hosting Forpsi');
        $this->assertSame('Note of the server changed: A (a.cz)', JsServersLog::where('event_type', 'update')->latest('id')->value('description'));
        $this->putJson($url, ['name' => 'A', 'domain' => 'a.cz'])->assertOk()->assertJsonPath('data.note', 'Hosting Forpsi');
        $this->putJson($url, ['name' => 'B', 'domain' => 'a.cz', 'note' => 'x'])->assertOk();
        $this->assertSame('Server changed: A (a.cz) → B (a.cz), note changed', JsServersLog::where('event_type', 'update')->latest('id')->value('description'));
        $this->assertSame(2, JsServersLog::where('event_type', 'update')->count());
        $this->putJson($url, ['name' => 'B', 'domain' => 'a.cz', 'note' => '  '])->assertOk()->assertJsonPath('data.note', null);

        $this->putJson($url, ['name' => 'B', 'domain' => 'a.cz', 'note' => str_repeat('a', 1001)])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->putJson($url, ['name' => 'B', 'domain' => 'a.cz', 'note' => "a\u{0000}b"])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->putJson($url, ['name' => 'B', 'domain' => 'a.cz', 'note' => "Line 1\nLine 2"])->assertOk()->assertJsonPath('data.note', "Line 1\nLine 2");
        $this->assertStringNotContainsString('Forpsi', (string) JsServersLog::query()->pluck('description')->implode(' '));
    }

    /**
     * @description Blocking needs the own password (it stops watching the server), unblocking does
     *   not; blocked_at is set / cleared; logged once per change; a value that is not a boolean is
     *   refused.
     * @input PUT block true without a confirmation; confirm js-servers-block:<id>; true; true
     *   again; false; 'maybe'.
     * @output 403 scope js-servers-block:<id>, still unblocked; is_blocked true with blocked_at,
     *   true (no password needed - no change), false without blocked_at; 2 log rows; 422.
     */
    public function test_blocking(): void
    {
        $this->freezeSecond();
        $this->signIn($this->sysadmin());
        $id = $this->add()['server']['id'];

        $this->putJson("/api/js-servers/servers/{$id}/block", ['blocked' => true])->assertStatus(403)
            ->assertJsonPath('error_code', 'PASSWORD_CONFIRMATION_REQUIRED')->assertJsonPath('scope', "js-servers-block:{$id}");
        $this->assertFalse(JsServersServer::find($id)->is_blocked);
        $this->confirmPassword("js-servers-block:{$id}");
        $this->putJson("/api/js-servers/servers/{$id}/block", ['blocked' => true])->assertOk()->assertJsonPath('data.is_blocked', true)
            ->assertJsonPath('data.blocked_at', \App\Support\Time\AppTime::api(now()));
        $this->putJson("/api/js-servers/servers/{$id}/block", ['blocked' => true])->assertOk();
        $this->putJson("/api/js-servers/servers/{$id}/block", ['blocked' => false])->assertOk()->assertJsonPath('data.is_blocked', false)
            ->assertJsonPath('data.blocked_at', null);
        $this->putJson("/api/js-servers/servers/{$id}/block", ['blocked' => 'maybe'])->assertStatus(422);
        $this->assertSame(['block', 'unblock'], JsServersLog::whereIn('event_type', ['block', 'unblock'])->orderBy('id')->pluck('event_type')->all());
    }

    /**
     * @description A new key needs the own password (single use): without it 403 with the scope;
     *   with it a new key shown once (no-store), the old one replaced, the time stored, logged
     *   without the key; the confirmation is used up.
     * @input POST key without a confirmation; confirm js-servers-key:<id>; POST; POST again.
     * @output 403 PASSWORD_CONFIRMATION_REQUIRED scope js-servers-key:<id>; 200 with a different
     *   key = the stored one, secret_rotated_at set; log key_rotated without the key; 403.
     */
    public function test_a_new_key(): void
    {
        $this->signIn($this->sysadmin());
        $added = $this->add();
        $id = $added['server']['id'];

        $this->postJson("/api/js-servers/servers/{$id}/key")->assertStatus(403)
            ->assertJsonPath('error_code', 'PASSWORD_CONFIRMATION_REQUIRED')->assertJsonPath('scope', "js-servers-key:{$id}");
        $this->confirmPassword("js-servers-key:{$id}");
        $response = $this->postJson("/api/js-servers/servers/{$id}/key")->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $key = $response->json('data.credentials.key');

        $this->assertNotSame($added['credentials']['key'], $key);
        $this->assertSame($key, JsServersServer::find($id)->secret);
        $this->assertNotNull($response->json('data.server.secret_rotated_at'));
        $this->assertStringNotContainsString($key, (string) JsServersLog::all()->toJson());
        $this->assertSame(1, JsServersLog::where('event_type', 'key_rotated')->count());
        $this->postJson("/api/js-servers/servers/{$id}/key")->assertStatus(403);
    }

    /**
     * @description Deleting needs the own password: without it 403; with it the server is gone
     *   and logged; then 404.
     * @input DELETE without / with the confirmation js-servers-delete:<id>; DELETE again.
     * @output 403 scope js-servers-delete:<id>; 204, no server, log hard_delete; 404.
     */
    public function test_deleting(): void
    {
        $this->signIn($this->sysadmin());
        $id = $this->add()['server']['id'];

        $this->deleteJson("/api/js-servers/servers/{$id}")->assertStatus(403)->assertJsonPath('scope', "js-servers-delete:{$id}");
        $this->confirmPassword("js-servers-delete:{$id}");
        $this->deleteJson("/api/js-servers/servers/{$id}")->assertNoContent();
        $this->assertSame(0, JsServersServer::count());
        $this->assertSame(1, JsServersLog::where('event_type', 'hard_delete')->count());
        $this->deleteJson("/api/js-servers/servers/{$id}")->assertNotFound();
    }

    /**
     * @description The list by name; the limit of servers refuses one more.
     * @input max_servers 2; add B, A; a third.
     * @output names [A, B]; 422 SERVER_LIMIT.
     */
    public function test_the_list_and_the_limit(): void
    {
        config(['js-servers.max_servers' => 2]);
        $this->signIn($this->sysadmin());
        $this->add('B', 'b.cz');
        $this->add('A', 'a.cz');

        $this->assertSame(['A', 'B'], array_column($this->getJson('/api/js-servers/servers')->json('data'), 'name'));
        $this->postJson('/api/js-servers/servers', ['name' => 'C', 'domain' => 'c.cz'])->assertStatus(422)->assertJsonPath('error_code', 'SERVER_LIMIT');
    }

    /**
     * @description The traces of JS Servery in the core log (the password confirmations of its
     *   operations) are the sysadmin's only; other password confirmations stay visible.
     * @input Sysadmin confirms js-servers-key:<id> and user:5; an account with core-logs-view lists
     *   the core log; the sysadmin lists it.
     * @output The account: the user:5 row only; the sysadmin: both.
     */
    public function test_its_traces_in_the_core_log_are_hidden(): void
    {
        $sysadmin = $this->signIn($this->sysadmin());
        $id = $this->add()['server']['id'];
        $this->confirmPassword("js-servers-key:{$id}");
        $this->confirmPassword('user:5');
        $confirmed = fn () => array_values(array_filter(array_column($this->getJson('/api/core/logs?no_pagination=1')->json('data'), 'description'),
            fn (string $text) => str_starts_with($text, 'Password confirmed')));

        $this->signIn($this->userWith(['view-core', 'core-logs-view']));
        $this->assertCount(1, $confirmed());
        $this->assertStringContainsString("'user:5'", $confirmed()[0]);
        $this->signIn($sysadmin);
        $this->assertCount(2, $confirmed());
    }
}
