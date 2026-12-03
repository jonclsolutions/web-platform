<?php

/**
 * @file SecurityOverviewTest.php
 * @path api/tests/Feature/Core/SecurityOverviewTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of "who tries what" (issue #84, patch 2): the network of an IP
 *   (IpNetwork with the test databases), the detail with its hits, the actor and the overview of
 *   the security monitoring, the list preset `probing`, the own choice `notify_security_probing`
 *   with its e-mail about a repeated injection attempt, and the download of the IP databases.
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers).
 * - tests/Fixtures/ip-database (documentation address ranges: 203.0.113.0/24 = a cloud in the US,
 *   198.51.100.0/24 = a telecom in CZ, 2001:db8::/32 = a fibre network in DE).
 */

namespace Tests\Feature\Core;

use App\Mail\Core\SecurityAlertMail;
use App\Models\Core\CoreSecurityEvent;
use App\Services\Security\IpNetwork;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * @description IpNetwork, CoreSecurityEventController (show / actor / overview / preset probing),
 *   SecurityAlerts::probing(), UpdateIpDatabaseCommand.
 */
class SecurityOverviewTest extends TestCase
{
    /** @var string Folder of the test databases. */
    private string $fixtures;

    /**
     * @description Points IpNetwork at the test databases.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = base_path('tests/Fixtures/ip-database');
        config(['services.dbip.enabled' => true, 'services.dbip.path' => $this->fixtures]);
        IpNetwork::reset();
    }

    /**
     * @description Forgets the open readers.
     * @return void
     */
    protected function tearDown(): void
    {
        IpNetwork::reset();
        parent::tearDown();
    }

    /**
     * @description Records an event of an IP the way the application does (with hits).
     * @param string $type Event type.
     * @param string $ip IP address.
     * @param string $uri Request (path and query).
     * @param array $extra Extra context (note, user_id).
     * @param string $userAgent User-Agent.
     * @return void
     */
    private function hit(string $type, string $ip, string $uri, array $extra = [], string $userAgent = 'Mozilla/5.0'): void
    {
        $request = Request::create($uri, 'GET', [], [], [], ['HTTP_USER_AGENT' => $userAgent]);
        CoreSecurityEvent::record($type, 'warning', $ip, CoreSecurityEvent::contextFromRequest($request, $extra));
    }

    /**
     * @description The network of an address from the local databases: provider, country and
     *   whether it is a data centre; nothing for an unknown, private or invalid address, or when
     *   the databases are switched off or missing.
     * @input 203.0.113.7, 198.51.100.9, 2001:db8::1, 8.8.8.8, 10.0.0.1, 'x', null; then switched
     *   off; then a missing folder.
     * @output Cloud: 64500 / US / hosting; telecom: 64501 / CZ / not hosting; fibre: 64502 / DE;
     *   the rest null; available() true, then false twice.
     */
    public function test_ip_network_lookup(): void
    {
        $this->assertSame(['asn' => 64500, 'org' => 'Example Cloud Hosting Ltd', 'country' => 'US', 'hosting' => true], IpNetwork::lookup('203.0.113.7'));
        $this->assertSame(['asn' => 64501, 'org' => 'Example Telecom a.s.', 'country' => 'CZ', 'hosting' => false], IpNetwork::lookup('198.51.100.9'));
        $this->assertSame('DE', IpNetwork::lookup('2001:db8::1')['country']);
        foreach (['8.8.8.8', '10.0.0.1', 'x', null] as $ip) {
            $this->assertNull(IpNetwork::lookup($ip));
        }
        $this->assertTrue(IpNetwork::available());

        config(['services.dbip.enabled' => false]);
        IpNetwork::reset();
        $this->assertFalse(IpNetwork::available());
        $this->assertNull(IpNetwork::lookup('203.0.113.7'));

        config(['services.dbip.enabled' => true, 'services.dbip.path' => '/nonexistent']);
        IpNetwork::reset();
        $this->assertFalse(IpNetwork::available());
    }

    /**
     * @description A broken database file is only reported - no network, no error.
     * @input A folder with text files named like the databases.
     * @output lookup() null, available() false.
     */
    public function test_broken_database_is_ignored(): void
    {
        $dir = storage_path('framework/testing/ip-broken');
        File::ensureDirectoryExists($dir);
        foreach (IpNetwork::FILES as $file) {
            File::put("{$dir}/{$file}", 'not a database');
        }
        config(['services.dbip.path' => $dir]);
        IpNetwork::reset();

        $this->assertNull(IpNetwork::lookup('203.0.113.7'));
        $this->assertFalse(IpNetwork::available());
        File::deleteDirectory($dir);
    }

    /**
     * @description The detail carries the hits of the event, the metadata of its first request
     *   and the network of its IP.
     * @input scan_probe of 203.0.113.7: /wp-login.php twice, /.env?debug=1; GET the detail.
     * @output data.hits: wp-login.php (2), .env (query_keys 'debug'); data.request_meta.host;
     *   data.network.asn 64500.
     */
    public function test_detail_has_hits_meta_and_network(): void
    {
        $this->hit('scan_probe', '203.0.113.7', '/wp-login.php');
        $this->hit('scan_probe', '203.0.113.7', '/wp-login.php');
        $this->hit('scan_probe', '203.0.113.7', '/.env?debug=1');
        $this->signIn($this->userWith(['core-security-view']));

        $response = $this->getJson('/api/core/security_events/' . CoreSecurityEvent::sole()->id)->assertOk();

        $response->assertJsonPath('data.hits.0.path', 'wp-login.php')->assertJsonPath('data.hits.0.hits', 2)
            ->assertJsonPath('data.hits.1.path', '.env')->assertJsonPath('data.hits.1.query_keys', 'debug')
            ->assertJsonPath('data.request_meta.host', 'localhost')
            ->assertJsonPath('data.network.asn', 64500);
    }

    /**
     * @description Everything one IP did: its accounts, network, summary (events, occurrences,
     *   types by count, tools), the guess and the timeline; by an account its addresses.
     * @input 198.51.100.9: tool_signature (nikto) ×2, injection_attempt ×1 by account A; GET
     *   actor?ip=198.51.100.9; GET actor?user_id=A.
     * @output IP: accounts [A], network CZ, events 2, occurrences 3, types {tool_signature: 2,
     *   injection_attempt: 1}, tools ['nikto'], kind 'person' (an account), 2 timeline rows with
     *   hits_count and note; account: ips ['198.51.100.9'], 1 event.
     */
    public function test_actor(): void
    {
        $account = $this->user();
        $this->hit('tool_signature', '198.51.100.9', '/api/a', ['note' => 'tool: nikto']);
        $this->hit('tool_signature', '198.51.100.9', '/api/b', ['note' => 'tool: nikto']);
        $this->hit('injection_attempt', '198.51.100.9', '/api/c?id=1', ['note' => 'sqli: query.id', 'user_id' => $account->id]);
        CoreSecurityEvent::where('event_type', 'injection_attempt')->update(['user_id' => $account->id]);
        $this->signIn($this->userWith(['core-security-view']));

        $ip = $this->getJson('/api/core/security_events/actor?ip=198.51.100.9')->assertOk()->json('data');
        $this->assertSame([['id' => $account->id, 'full_name' => $account->full_name]], $ip['actor']['accounts']);
        $this->assertSame('CZ', $ip['actor']['network']['country']);
        $this->assertSame(2, $ip['summary']['events']);
        $this->assertSame(3, $ip['summary']['occurrences']);
        $this->assertSame(['tool_signature' => 2, 'injection_attempt' => 1], $ip['summary']['types']);
        $this->assertSame(['nikto'], $ip['summary']['tools']);
        $this->assertSame('person', $ip['summary']['kind']);
        $this->assertCount(2, $ip['events']);
        $injection = collect($ip['events'])->firstWhere('event_type', 'injection_attempt');
        $this->assertSame(['sqli: query.id', 1], [$injection['note'], $injection['hits_count']]);

        $byAccount = $this->getJson("/api/core/security_events/actor?user_id={$account->id}")->assertOk()->json('data');
        $this->assertSame(['198.51.100.9'], $byAccount['actor']['ips']);
        $this->assertNull($byAccount['actor']['network']);
        $this->assertSame(1, $byAccount['summary']['events']);
    }

    /**
     * @description The actor needs a valid IP or account and the view permission.
     * @input actor?ip=x, actor (nothing), actor?user_id=0 as a viewer; actor?ip=1.1.1.1 without
     *   the permission.
     * @output 422 INVALID_ACTOR ×3; 403.
     */
    public function test_actor_validation_and_permission(): void
    {
        $this->signIn($this->userWith(['core-security-view']));
        foreach (['?ip=x', '', '?user_id=0'] as $query) {
            $this->getJson("/api/core/security_events/actor{$query}")->assertStatus(422)->assertJsonPath('error_code', 'INVALID_ACTOR');
        }
        $this->signIn($this->user());
        $this->getJson('/api/core/security_events/actor?ip=1.1.1.1')->assertForbidden();
        $this->getJson('/api/core/security_events/overview')->assertForbidden();
    }

    /**
     * @description The guess bot / person / unclear of an actor.
     * @input Cloud IP with injection (data centre → bot); 198.51.100.20 with resource_enumeration
     *   (ordinary network, by hand → person); 192.0.2.1 (unknown network) with only scan_probe
     *   (automatic → bot); 192.0.2.2 with login_failed (unclear).
     * @output bot, person, bot, unclear.
     */
    public function test_actor_kind(): void
    {
        $this->hit('injection_attempt', '203.0.113.9', '/api/x', ['note' => 'xss: query.q']);
        $this->hit('resource_enumeration', '198.51.100.20', '/api/core/users/5', ['note' => 'not_found']);
        $this->hit('scan_probe', '192.0.2.1', '/wp-login.php');
        $this->hit('login_failed', '192.0.2.2', '/api/login');
        $this->signIn($this->userWith(['core-security-view']));

        foreach (['203.0.113.9' => 'bot', '198.51.100.20' => 'person', '192.0.2.1' => 'bot', '192.0.2.2' => 'unclear'] as $ip => $kind) {
            $this->assertSame($kind, $this->getJson("/api/core/security_events/actor?ip={$ip}")->json('data.summary.kind'), $ip);
        }
    }

    /**
     * @description The overview of the last 7 / 1 days: top actors with network and guess, tried
     *   paths, User-Agents, networks, counts by the guess; older events are left out.
     * @input Cloud IP: 3 × /wp-login.php (sqlmap); telecom IP: 1 × /.env (Mozilla); an event of 9
     *   days ago; GET overview, overview?days=1, overview?days=30.
     * @output 7 days: kinds bot 2 (a data centre; only automatic probes), actors ordered by
     *   occurrences with network and types, paths wp-login.php 3 / .env 1, agents sqlmap first,
     *   networks 2, ip_database true; days=1 → 1; days=30 → 7.
     */
    public function test_overview(): void
    {
        foreach (range(1, 3) as $i) {
            $this->hit('scan_probe', '203.0.113.7', '/wp-login.php', [], 'sqlmap/1.8');
        }
        $this->hit('scan_probe', '198.51.100.9', '/.env');
        $this->travel(-9)->days();
        $this->hit('scan_probe', '192.0.2.50', '/old.php');
        $this->travelBack();
        $this->signIn($this->userWith(['core-security-view']));

        $data = $this->getJson('/api/core/security_events/overview')->assertOk()->json('data');
        $this->assertSame(7, $data['days']);
        $this->assertSame(['bot' => 2, 'person' => 0, 'unclear' => 0], $data['kinds']);
        $this->assertSame(['203.0.113.7', '198.51.100.9'], array_column($data['actors'], 'ip'));
        $this->assertSame([3, 1], array_column($data['actors'], 'occurrences'));
        $this->assertSame(64500, $data['actors'][0]['network']['asn']);
        $this->assertSame('bot', $data['actors'][0]['kind']);
        $this->assertSame(['scan_probe' => 3], $data['actors'][0]['types']);
        $this->assertSame([['path' => 'wp-login.php', 'hits' => 3, 'actors' => 1], ['path' => '.env', 'hits' => 1, 'actors' => 1]], $data['paths']);
        $this->assertSame('sqlmap/1.8', $data['agents'][0]['user_agent']);
        $this->assertCount(2, $data['networks']);
        $this->assertTrue($data['ip_database']);

        $this->assertSame(1, $this->getJson('/api/core/security_events/overview?days=1')->json('data.days'));
        $this->assertSame(7, $this->getJson('/api/core/security_events/overview?days=30')->json('data.days'));
    }

    /**
     * @description The list preset `probing` shows only the events of exploring the server.
     * @input scan_probe, injection_attempt, login_failed; GET ?preset=probing.
     * @output 2 rows (no login_failed).
     */
    public function test_preset_probing(): void
    {
        $this->hit('scan_probe', '192.0.2.1', '/a.php');
        $this->hit('injection_attempt', '192.0.2.1', '/api/x', ['note' => 'sqli: query.id']);
        $this->hit('login_failed', '192.0.2.1', '/api/login');
        $this->signIn($this->userWith(['core-security-view']));

        $types = collect($this->getJson('/api/core/security_events?preset=probing')->assertOk()->json('data'))->pluck('event_type')->sort()->values()->all();
        $this->assertSame(['injection_attempt', 'scan_probe'], $types);
    }

    /**
     * @description The e-mails about repeated injection attempts are the own choice of the
     *   account (off by default): itself may switch them on, nobody else.
     * @input New account; own PUT {notify_security_probing: true}; a sysadmin PUT on another account.
     * @output Default false in the resource; own change 200 / true; another 403 OWN_CHOICE_ONLY.
     */
    public function test_probing_e_mails_are_an_own_choice(): void
    {
        $me = $this->signIn($this->userWith(['core-security-view']));
        $this->getJson("/api/core/users/{$me->id}")->assertJsonPath('data.notify_security_probing', false);
        $this->putJson("/api/core/users/{$me->id}", ['notify_security_probing' => true])->assertOk()->assertJsonPath('data.notify_security_probing', true);

        $other = $this->user();
        $this->signIn($this->sysadmin());
        $this->putJson("/api/core/users/{$other->id}", ['notify_security_probing' => true])
            ->assertForbidden()->assertJsonPath('error_code', 'OWN_CHOICE_ONLY');
        $this->assertFalse((bool) $other->fresh()->notify_security_probing);
    }

    /**
     * @description From the 3rd injection attempt of one IP in its window, the accounts that chose
     *   it and may see the monitoring get one e-mail per IP and hour (heading "Repeated attack
     *   attempt"); others none; another IP gets its own e-mail.
     * @input Watcher (view + choice), account with the choice but no permission, viewer without
     *   the choice; 2 attempts of IP A, then 3 more; 3 attempts of IP B.
     * @output No e-mail after 2; one to the watcher after the 3rd (none for 4 and 5); one more for
     *   B; subject 'Repeated attack attempt: Injection attempt'.
     */
    public function test_repeated_injection_e_mail(): void
    {
        Mail::fake();
        $watcher = $this->userWith(['core-security-view'], ['notify_security_probing' => true]);
        $this->userWith([], ['notify_security_probing' => true]);
        $this->userWith(['core-security-view']);

        foreach (range(1, 2) as $i) {
            $this->hit('injection_attempt', '192.0.2.10', '/api/x', ['note' => 'sqli: query.id']);
        }
        Mail::assertNothingQueued();
        foreach (range(1, 3) as $i) {
            $this->hit('injection_attempt', '192.0.2.10', '/api/x', ['note' => 'sqli: query.id']);
        }
        Mail::assertQueued(SecurityAlertMail::class, 1);
        foreach (range(1, 3) as $i) {
            $this->hit('injection_attempt', '192.0.2.11', '/api/x', ['note' => 'xss: query.q']);
        }

        Mail::assertQueued(SecurityAlertMail::class, 2);
        Mail::assertQueued(SecurityAlertMail::class, fn (SecurityAlertMail $mail) => $mail->hasTo($watcher->user_email)
            && $mail->kind === SecurityAlertMail::KIND_PROBING
            && $mail->envelope()->subject === 'Repeated attack attempt: Injection attempt');
    }

    /**
     * @description The e-mail of a repeated attempt renders its own heading and window.
     * @input SecurityAlertMail of an injection_attempt with KIND_PROBING; one of KIND_CRITICAL.
     * @output 'Repeated attack attempt' and 'from this IP address' / 'Critical security event'.
     */
    public function test_probing_e_mail_content(): void
    {
        $this->hit('injection_attempt', '192.0.2.10', '/api/x', ['note' => 'sqli: query.id']);
        $event = CoreSecurityEvent::sole();

        $probing = (new SecurityAlertMail($event, 60, SecurityAlertMail::KIND_PROBING))->render();
        $this->assertStringContainsString('Repeated attack attempt', $probing);
        $this->assertStringContainsString('from this IP address', $probing);
        $this->assertStringContainsString('Critical security event', (new SecurityAlertMail($event, 60))->render());
    }

    /**
     * @description The download of the databases: this month's edition, else the last month's;
     *   tried as a database of the right kind before it replaces the old file.
     * @input Http fake: asn of this month 404 + of the last month the test file (gzip); country of
     *   this month the test file; a folder without databases.
     * @output Exit 0, both files in place and readable; the last month's URL was asked for asn.
     */
    public function test_update_ip_database(): void
    {
        $dir = storage_path('framework/testing/ip-update');
        File::deleteDirectory($dir);
        config(['services.dbip.path' => $dir]);
        $now = now()->format('Y-m');
        $last = now()->subMonthNoOverflow()->format('Y-m');
        Http::fake([
            "*dbip-asn-lite-{$now}.mmdb.gz" => Http::response('', 404),
            "*dbip-asn-lite-{$last}.mmdb.gz" => Http::response(gzencode(File::get("{$this->fixtures}/dbip-asn-lite.mmdb"))),
            "*dbip-country-lite-{$now}.mmdb.gz" => Http::response(gzencode(File::get("{$this->fixtures}/dbip-country-lite.mmdb"))),
        ]);

        $this->artisan('security:update-ip-database')->assertExitCode(0);

        $this->assertTrue(IpNetwork::available());
        $this->assertSame('US', IpNetwork::lookup('203.0.113.7')['country']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), "dbip-asn-lite-{$last}.mmdb.gz"));
        $this->assertSame([], File::glob("{$dir}/*.download*"));
        File::deleteDirectory($dir);
    }

    /**
     * @description A damaged or wrong download never replaces the previous database; nothing
     *   downloadable is a failure; switched off does nothing.
     * @input The old (test) databases in place; asn served as text, country served as the asn
     *   database (wrong kind); then all 404; then switched off.
     * @output Exit 1 each time; the previous files still work; no temporary file is left.
     */
    public function test_update_ip_database_keeps_the_old_one(): void
    {
        $dir = storage_path('framework/testing/ip-keep');
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir);
        File::copyDirectory($this->fixtures, $dir);
        config(['services.dbip.path' => $dir]);

        Http::fake([
            '*dbip-asn-lite-*' => Http::response(gzencode('not a database')),
            '*dbip-country-lite-*' => Http::response(gzencode(File::get("{$this->fixtures}/dbip-asn-lite.mmdb"))),
        ]);
        $this->artisan('security:update-ip-database')->assertExitCode(1);
        $this->assertSame('CZ', IpNetwork::lookup('198.51.100.9')['country']);

        Http::fake(['*' => Http::response('', 404)]);
        $this->artisan('security:update-ip-database')->assertExitCode(1);
        $this->assertTrue(IpNetwork::available());

        config(['services.dbip.enabled' => false]);
        $this->artisan('security:update-ip-database')->assertExitCode(1);
        $this->assertSame([], File::glob("{$dir}/*.download*"));
        File::deleteDirectory($dir);
    }
}
