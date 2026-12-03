<?php

/**
 * @file SecurityPayloadTest.php
 * @path api/tests/Feature/Core/SecurityPayloadTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the sample of a request (issue #84, patch 3): which exploring
 *   events keep one (CoreSecurityEvent::payloadSample()), what is hidden in it, which requests are
 *   never sampled (logins, public forms, a token or a cookie), the sysadmin-only endpoint with its
 *   audit log, and the 30-day removal (nightly purge, manual purge) that keeps the evidence of a
 *   confirmed attack.
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers).
 */

namespace Tests\Feature\Core;

use App\Models\Core\CoreSecurityEvent;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * @description CoreSecurityEvent::payloadSample() / expirePayloads(), GET core/security_events/{id}/payload.
 */
class SecurityPayloadTest extends TestCase
{
    /**
     * @description The stored sample of the only event of a type.
     * @param string $type Event type.
     * @return CoreSecurityEvent
     */
    private function event(string $type): CoreSecurityEvent
    {
        return CoreSecurityEvent::where('event_type', $type)->sole();
    }

    /**
     * @description A probe of a WordPress login (a form body): the sample has the method, the
     *   address and the body with the password hidden; the hash covers the whole query + body.
     * @input POST /wp-login.php?redirect_to=/wp-admin with log=admin&pwd=hunter2&rememberme=1.
     * @output scan_probe sample "POST /wp-login.php?redirect_to=/wp-admin\n\nlog=admin&pwd=[hidden]
     *   &rememberme=1"; hash = sha256(query \n body); size = length of the body; no 'hunter2'.
     */
    public function test_probe_sample_hides_the_password(): void
    {
        $body = 'log=admin&pwd=hunter2&rememberme=1';
        $this->call('POST', '/wp-login.php?redirect_to=/wp-admin', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $body);

        $event = $this->event('scan_probe');
        $this->assertSame("POST /wp-login.php?redirect_to=/wp-admin\n\nlog=admin&pwd=[hidden]&rememberme=1", $event->payload_sample);
        $this->assertSame(hash('sha256', "redirect_to=/wp-admin\n{$body}"), $event->payload_hash);
        $this->assertSame(strlen($body), $event->payload_size);
    }

    /**
     * @description A JSON body: secrets hidden at any depth; a wrong method keeps its sample too.
     * @input POST /api/version (GET only) with {"user": {"password": "p", "name": "x"},
     *   "api_key": "k", "items": [{"card_number": "4111"}]}.
     * @output method_not_allowed sample with "password":"[hidden]", "name":"x",
     *   "api_key":"[hidden]", "card_number":"[hidden]"; no 4111.
     */
    public function test_json_sample_hides_nested_secrets(): void
    {
        $this->postJson('/api/version', ['user' => ['password' => 'p', 'name' => 'x'], 'api_key' => 'k', 'items' => [['card_number' => '4111']]])
            ->assertStatus(405);

        $sample = $this->event('method_not_allowed')->payload_sample;
        $this->assertStringStartsWith("POST /api/version\n\n", $sample);
        $this->assertStringContainsString('"user":{"password":"[hidden]","name":"x"}', $sample);
        $this->assertStringContainsString('"api_key":"[hidden]"', $sample);
        $this->assertStringContainsString('"card_number":"[hidden]"', $sample);
        $this->assertStringNotContainsString('4111', $sample);
    }

    /**
     * @description Another body type (XML, text) is hidden by patterns; the sample is at most 2048
     *   characters without control characters (line breaks stay).
     * @input POST /x.php (a probe) as application/xml with
     *   <user><password>abc</password><token>t1</token></user> api_key=zz, a NUL / ESC character
     *   and 5000 × 'A'.
     * @output malformed_request sample: '<password>[hidden]', '<token>[hidden]', 'api_key=[hidden]',
     *   no abc / t1 / zz, no \0 / \e, length 2048.
     */
    public function test_text_sample_is_hidden_by_patterns_and_capped(): void
    {
        $body = "<user><password>abc</password><token>t1</token></user> api_key=zz\x00\x1B\n" . str_repeat('A', 5000);
        $this->call('POST', '/x.php', [], [], [], ['CONTENT_TYPE' => 'application/xml'], $body);

        $sample = $this->event('malformed_request')->payload_sample;
        $this->assertStringContainsString('<password>[hidden]', $sample);
        $this->assertStringContainsString('<token>[hidden]', $sample);
        $this->assertStringContainsString('api_key=[hidden]', $sample);
        foreach (['abc', 't1', 'zz', "\x00", "\x1B"] as $secret) {
            $this->assertStringNotContainsString($secret, $sample);
        }
        $this->assertSame(CoreSecurityEvent::PAYLOAD_MAX_LENGTH, mb_strlen($sample));
    }

    /**
     * @description A multipart body: the fields (secrets hidden) and the names of the files - the
     *   files themselves are never read.
     * @input POST /x.php multipart: name=Eva, password=p, file avatar (content "FILEDATA").
     * @output scan_probe sample with "name":"Eva", "password":"[hidden]", "[files]":["avatar"];
     *   no FILEDATA.
     */
    public function test_multipart_sample_lists_files_only(): void
    {
        $this->call('POST', '/x.php', ['name' => 'Eva', 'password' => 'p'], [], ['avatar' => UploadedFile::fake()->createWithContent('a.txt', 'FILEDATA')],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=x']);

        $sample = $this->event('scan_probe')->payload_sample;
        $this->assertStringContainsString('"name":"Eva"', $sample);
        $this->assertStringContainsString('"password":"[hidden]"', $sample);
        $this->assertStringContainsString('"[files]":["avatar"]', $sample);
        $this->assertStringNotContainsString('FILEDATA', $sample);
    }

    /**
     * @description Never a sample of a request that may carry data of a real person: a login, a
     *   public form, a request with a token or with a cookie; never of an event type that does not
     *   explore (a failed login).
     * @input Injection in the body of POST /api/login; of a test route with `public.form`; of
     *   /api/version?q=<script> with a Bearer token and with a cookie; login_failed recorded from
     *   a plain request.
     * @output 4 injection_attempt events (one per 5-minute window) and the login_failed, none with
     *   a sample (or hash / size); a control request of the same kind without credentials has one.
     */
    public function test_never_sampled(): void
    {
        Route::middleware(['api', 'public.form:test,email'])->post('/api/_test/form', fn () => response()->noContent());
        $requests = [
            fn () => $this->postJson('/api/login', ['email' => '<script>alert(1)</script>', 'password' => 'x']),
            fn () => $this->postJson('/api/_test/form', ['message' => '<script>alert(1)</script>']),
            fn () => $this->getJson('/api/version?q=' . urlencode('<script>a</script>'), ['Authorization' => 'Bearer 1|nothing']),
            // a JSON request of the tests sends its cookies only with credentials (like a browser)
            fn () => $this->withCredentials()->withUnencryptedCookie('consent', '1')->getJson('/api/version?q=' . urlencode('<script>b</script>')),
        ];
        // Every request in a window of its own (an event keeps the sample of its first request).
        foreach ($requests as $send) {
            $this->travel(6)->minutes();
            $send();
        }
        CoreSecurityEvent::record('login_failed', 'warning', '1.1.1.1', CoreSecurityEvent::contextFromRequest(Request::create('/x.php', 'POST', ['a' => 'b'])));

        $this->assertSame(4, CoreSecurityEvent::where('event_type', 'injection_attempt')->count());
        $this->assertSame(0, CoreSecurityEvent::whereNotNull('payload_sample')->orWhereNotNull('payload_hash')->orWhereNotNull('payload_size')->count());

        $this->travel(6)->minutes();
        $this->withCredentials = false;
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->getJson('/api/version?q=' . urlencode('<script>c</script>'));
        $this->assertSame(1, CoreSecurityEvent::whereNotNull('payload_sample')->count());
    }

    /**
     * @description Only the sysadmin reads a sample, and every view is in the audit log; the detail
     *   and the list say only whether there is one; an event without a sample is 404.
     * @input A scan_probe with a sample, a login_failed without; GET payload as an account with the
     *   monitoring permissions; as a sysadmin; the detail and the list; payload of login_failed.
     * @output 403; 200 with sample / hash / size / retention_days 30 and a core log
     *   'security_event_payload_viewed'; has_payload true / false, no sample in the detail or the
     *   list; 404 NO_PAYLOAD.
     */
    public function test_payload_endpoint_is_sysadmin_only_and_logged(): void
    {
        $this->get('/.env');
        CoreSecurityEvent::record('login_failed', 'warning', '1.1.1.1', ['route' => 'api/login']);
        $probe = $this->event('scan_probe');
        $login = $this->event('login_failed');

        $this->signIn($this->userWith(['core-security-view', 'core-security-update', 'core-security-delete']));
        $this->getJson("/api/core/security_events/{$probe->id}/payload")->assertForbidden();

        $this->signIn($this->sysadmin());
        $this->getJson("/api/core/security_events/{$probe->id}/payload")->assertOk()
            ->assertJsonPath('data.sample', 'GET /.env')
            ->assertJsonPath('data.hash', $probe->payload_hash)
            ->assertJsonPath('data.size', 0)
            ->assertJsonPath('data.retention_days', 30);
        $this->assertCoreLog('security_event_payload_viewed', "#{$probe->id}");

        $detail = $this->getJson("/api/core/security_events/{$probe->id}")->assertOk();
        $detail->assertJsonPath('data.has_payload', true)->assertJsonMissingPath('data.payload_sample');
        $this->getJson("/api/core/security_events/{$login->id}")->assertJsonPath('data.has_payload', false);
        $this->assertStringNotContainsString('GET /.env', $this->getJson('/api/core/security_events')->getContent());

        $this->getJson("/api/core/security_events/{$login->id}/payload")->assertNotFound()->assertJsonPath('error_code', 'NO_PAYLOAD');
    }

    /**
     * @description Samples go after the period of samples (30 days from the first request); a
     *   confirmed or closed attack keeps its sample as evidence; the events themselves stay; the
     *   nightly purge and the manual purge both remove them; the period comes from the config.
     * @input Samples of 31 days (new), 32 days (confirmed attack), 33 days (closed attack), 10 days;
     *   security:purge-events (retention 90 days); then a sample of 6 days, period 5 days, the
     *   manual purge.
     * @output The new one of 31 days loses its sample, the attacks and the 10-day one keep theirs,
     *   4 events stay; the 6-day sample goes after the manual purge.
     */
    public function test_samples_expire_but_evidence_stays(): void
    {
        $make = function (int $daysAgo, string $status, string $path): CoreSecurityEvent {
            $this->travel(-$daysAgo)->days();
            $this->get($path);
            $this->travelBack();
            $event = CoreSecurityEvent::where('event_type', 'scan_probe')->latest('id')->first();
            $event->update(['status' => $status]);

            return $event;
        };
        // Different days = different events (a probe of one IP is one event per 5 minutes).
        $old = $make(31, 'new', '/a.php');
        $attack = $make(32, 'confirmed_attack', '/b.php');
        $closed = $make(33, 'attack_closed', '/c.php');
        $recent = $make(10, 'new', '/d.php');

        $this->artisan('security:purge-events')->assertExitCode(0);

        $this->assertNull($old->fresh()->payload_sample);
        $this->assertNull($old->fresh()->payload_hash);
        $this->assertNotNull($attack->fresh()->payload_sample);
        $this->assertNotNull($closed->fresh()->payload_sample);
        $this->assertNotNull($recent->fresh()->payload_sample);
        $this->assertSame(4, CoreSecurityEvent::count());

        config(['security_monitoring.payload_retention_days' => 5]);
        $six = $make(6, 'new', '/e.php');
        $this->signIn($this->userWith(['core-security-view', 'core-security-delete']));
        $this->deleteJson('/api/core/security_events/purge')->assertOk();
        $this->assertNull($six->fresh()->payload_sample);
    }
}
