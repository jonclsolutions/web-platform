<?php
/**
 * @file RealtimeTest.php
 * @path api/tests/Feature/Core/RealtimeTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Instant updates of the administration (backlog B-02): the connection and the
 *   channel authorization of a session, the audiences (same rules as the API), the sending after
 *   the commit and after the answer, failures that never break a request, the numbers of the menu
 *   and the system check (also `php artisan realtime:check`).
 * @dependencies CoreRealtimeController, AdminAudience, RealtimeHub, RealtimeCheck, RealtimeCheckCommand, RealtimeServiceProvider;
 *   the test application RealtimeDeskApp (no installed application needed).
 */

namespace Tests\Feature\Core;

use App\Models\Core\CoreLog;
use App\Models\Core\CoreSecurityEvent;
use App\Models\RefreshToken;
use App\Models\User;
use App\Support\Apps\AppManifest;
use App\Support\Auth\UserSessions;
use App\Support\Realtime\AdminAudience;
use App\Support\Realtime\ChannelAudience;
use App\Support\Realtime\PusherPublisher;
use App\Support\Realtime\Realtime;
use App\Support\Realtime\RealtimeChannels;
use App\Support\Realtime\RealtimeHub;
use App\Support\SystemStatus\Checks\RealtimeCheck;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

class RealtimeTest extends TestCase
{
    /**
     * @description A live session of an account: a current refresh token of a family and an
     *   access token named after it (as AuthController issues them).
     * @param User $user Account.
     * @param string $family Family of the session.
     * @param array<string, mixed> $refresh Attributes of the refresh token.
     * @return string Plain access token.
     */
    private function liveSession(User $user, string $family, array $refresh = []): string
    {
        RefreshToken::create($refresh + [
            'user_id' => $user->id, 'token' => hash('sha256', $family . random_int(1, PHP_INT_MAX)), 'family' => $family,
            'expires_at' => now()->addDay(), 'session_expires_at' => now()->addDays(30),
        ]);

        return $user->createToken(UserSessions::accessTokenName($family), ['*'], now()->addHour())->plainTextToken;
    }

    /**
     * @description The browser of a session learns its channel; a token of an older version (no
     *   family) gets realtime off and keeps the polling; switched off for all.
     * @input GET /api/realtime with a token of family "fam-a"; with a token without a family;
     *   REALTIME_ENABLED off; without a sign-in.
     * @output data: enabled, key, path /realtime, channel of fam-a; enabled false (twice); 401.
     */
    public function test_configuration_of_a_session(): void
    {
        $user = $this->user();
        $token = $this->liveSession($user, 'fam-a');

        $this->withToken($token)->getJson('/api/realtime')->assertOk()->assertExactJson(['data' => [
            'enabled' => true, 'key' => config('realtime.key'), 'path' => '/realtime',
            'channel' => RealtimeChannels::forSession('admin', 'fam-a'),
        ]]);
        $this->app['auth']->forgetGuards();
        $legacy = $user->createToken('access-token')->plainTextToken;
        $this->withToken($legacy)->getJson('/api/realtime')->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.channel', null);
        $this->app['auth']->forgetGuards();
        config(['realtime.enabled' => false]);
        $this->withToken($token)->getJson('/api/realtime')->assertOk()->assertJsonPath('data.enabled', false);
        $this->app['auth']->forgetGuards();
        $this->withToken('nope')->getJson('/api/realtime')->assertUnauthorized();
    }

    /**
     * @description Only the channel of the own session is authorized; another channel is refused
     *   and recorded; a malformed socket id is invalid; switched off = refused.
     * @input POST /api/realtime/auth socket 1.2 + own channel; another session's channel;
     *   socket "abc"; realtime off.
     * @output data.auth equal to RealtimeChannels::authorize(); 403 + security event
     *   realtime_channel_denied; 422; 403.
     */
    public function test_authorization_of_the_own_channel_only(): void
    {
        $token = $this->liveSession($this->user(), 'fam-a');
        $own = RealtimeChannels::forSession('admin', 'fam-a');
        $other = RealtimeChannels::forSession('admin', 'fam-b');

        $this->withToken($token)->postJson('/api/realtime/auth', ['socket_id' => '1.2', 'channel_name' => $own])
            ->assertOk()->assertExactJson(['data' => RealtimeChannels::authorize('1.2', $own)]);
        $this->withToken($token)->postJson('/api/realtime/auth', ['socket_id' => '1.2', 'channel_name' => $other])->assertForbidden();
        $this->assertSame(1, CoreSecurityEvent::where('event_type', 'realtime_channel_denied')->count());
        $this->withToken($token)->postJson('/api/realtime/auth', ['socket_id' => 'abc', 'channel_name' => $own])
            ->assertStatus(422)->assertJsonValidationErrors(['socket_id']);
        config(['realtime.enabled' => false]);
        $this->withToken($token)->postJson('/api/realtime/auth', ['socket_id' => '1.2', 'channel_name' => $own])->assertForbidden();
    }

    /**
     * @description The audience follows the rules of the API: the page permission AND the tab of
     *   the application, the sysadmin always; only live sessions (not rotated, expired, ended by
     *   the absolute limit, without a family); blocked accounts never; one session left out.
     * @input Accounts: with page + tab of the test application desk (sessions s1, s2), page without tab (s3),
     *   sysadmin (s4), blocked with the permissions (s5); tokens rotated / expired / past the
     *   session end / without a family; a switched-off application.
     * @output permission(): s1, s2, s4; app(): s1, s2, s4 (+ the tab only account); sysadmins(): s4;
     *   users([page]): s1, s2; sessionsOf(page, except s1): s2; unknown app: none.
     */
    public function test_audiences_follow_the_rules_of_the_api(): void
    {
        config(['apps.apps' => [RealtimeDeskApp::class], 'apps.enabled' => []]);
        $tab = RealtimeDeskApp::TAB;
        $page = $this->userWith(['desk-projects-view', $tab]);
        $noTab = $this->userWith(['desk-projects-view']);
        $tabOnly = $this->userWith([$tab]);
        $sysadmin = $this->sysadmin();
        $blocked = $this->userWith(['desk-projects-view', $tab], ['is_blocked' => true]);
        foreach ([[$page, 's1'], [$page, 's2'], [$noTab, 's3'], [$sysadmin, 's4'], [$blocked, 's5'], [$tabOnly, 's6']] as [$user, $family]) {
            $this->liveSession($user, $family);
        }
        $this->liveSession($page, 'rotated', ['rotated_at' => now()]);
        $this->liveSession($page, 'expired', ['expires_at' => now()->subMinute()]);
        $this->liveSession($page, 'ended', ['session_expires_at' => now()->subMinute()]);
        RefreshToken::create(['user_id' => $page->id, 'token' => 'x', 'family' => null, 'expires_at' => now()->addDay()]);
        $ch = fn (string ...$families) => array_map(fn ($f) => RealtimeChannels::forSession('admin', $f), $families);
        $sorted = function (array $channels) { sort($channels); return $channels; };

        $this->assertSame($sorted($ch('s1', 's2', 's4')), $sorted(AdminAudience::permission('desk-projects-view', 'desk')->channels()));
        $this->assertSame($sorted($ch('s1', 's2', 's4', 's6')), $sorted(AdminAudience::app('desk')->channels()));
        $this->assertSame($ch('s4'), AdminAudience::sysadmins()->channels());
        $this->assertSame($sorted($ch('s1', 's2')), $sorted(AdminAudience::users([$page->id])->channels()));
        $this->assertSame($ch('s2'), AdminAudience::sessionsOf($page, 's1')->channels());
        $this->assertSame(6, count(AdminAudience::everyone()->channels()) + 1); // all but the blocked one
        $this->assertSame([], AdminAudience::permission('x', 'no-such-app')->channels());
        $this->assertSame([], AdminAudience::app('no-such-app')->channels());
        $this->assertSame([], AdminAudience::users([])->channels());
        $this->assertSame(['a', 'b'], (new ChannelAudience(['a', 'b', 'a']))->channels());
    }

    /**
     * @description The real hub publishes after the answer, signed, through the HTTP API of the
     *   server (path without the prefix in the signature); once per signal and channel, in chunks
     *   of 100; a rolled back transaction sends nothing; nothing without receivers or when off.
     * @input Hub with Http::fake; a signal to 150 channels + the same again; a signal in a rolled
     *   back transaction; one to an empty audience; realtime off.
     * @output 2 requests to http://realtime:8080/realtime/apps/web-platform/events (100 + 50
     *   channels, event "signal", data {v,type,ids}, valid signature); nothing more.
     */
    public function test_hub_publishes_after_the_commit(): void
    {
        Http::fake(['*' => Http::response('{}', 200)]);
        $hub = new RealtimeHub(new PusherPublisher());
        $channels = array_map(fn ($i) => "private-admin.c{$i}", range(1, 150));

        $hub->signal('core.apps.changed', ['app' => 1], new ChannelAudience($channels));
        $hub->signal('core.apps.changed', ['app' => 1], new ChannelAudience(['private-admin.c1']));
        try {
            DB::transaction(function () use ($hub) {
                $hub->signal('auth.session.ended', [], new ChannelAudience(['private-admin.x']));
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $hub->signal('core.apps.changed', [], new ChannelAudience([]));
        Http::assertNothingSent();
        $hub->flush();

        $requests = Http::recorded();
        $this->assertCount(2, $requests);
        [$first] = $requests[0];
        /** @var HttpRequest $first */
        $this->assertStringStartsWith('http://realtime:8080/realtime/apps/web-platform/events?', $first->url());
        $body = json_decode($first->body(), true);
        $this->assertSame('signal', $body['name']);
        $this->assertCount(100, $body['channels']);
        $this->assertSame(['v' => 1, 'type' => 'core.apps.changed', 'ids' => ['app' => 1]], json_decode($body['data'], true));
        parse_str((string) parse_url($first->url(), PHP_URL_QUERY), $query);
        $expected = PusherPublisher::signedQuery('POST', '/apps/web-platform/events', $first->body(), config('realtime.key'), config('realtime.secret'), (int) $query['auth_timestamp']);
        $this->assertSame($expected['auth_signature'], $query['auth_signature']);
        $this->assertCount(50, json_decode($requests[1][0]->body(), true)['channels']);

        Http::fake();
        config(['realtime.enabled' => false]);
        $hub->signal('core.apps.changed', [], new ChannelAudience(['private-admin.c1']));
        $hub->flush();
        Http::assertNothingSent();
    }

    /**
     * @description A failure never breaks the request: an unreachable server is counted for the
     *   system check; an invalid signal throws in the tests (a programming error) and is dropped
     *   with a log line elsewhere.
     * @input Hub with the server answering 401; a second signal at once (paused); 31 s later an
     *   unreachable server; an unknown type in the tests; the same outside the tests.
     * @output flush() without an exception, sendErrors() 1 and a log line with the answer
     *   ("HTTP 401"); during the pause (audit R-09) nothing is sent, the signal counts as failed
     *   (2) without a log line; after the pause a connection error logged by its class only (its
     *   message may hold the signed URL), sendErrors() 3; InvalidArgumentException; no exception.
     */
    public function test_failures_never_break_a_request(): void
    {
        Log::spy();
        Http::fake(['*' => Http::response('', 401)]);
        $hub = new RealtimeHub(new PusherPublisher());
        $hub->signal('core.apps.changed', [], new ChannelAudience(['private-admin.a']));
        $hub->flush();
        $this->assertSame(1, RealtimeHub::sendErrors());
        Log::shouldHaveReceived('warning')->with('realtime: send failed', ['type' => 'core.apps.changed', 'error' => 'The realtime server answered HTTP 401.'])->once();
        $this->assertTrue(RealtimeHub::paused());

        $hub->signal('core.apps.changed', ['app' => 1], new ChannelAudience(['private-admin.a']));
        $hub->flush();
        Http::assertSentCount(1);
        $this->assertSame(2, RealtimeHub::sendErrors());

        $this->travel(31)->seconds();
        $this->assertFalse(RealtimeHub::paused());
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 7 for http://realtime:8080/realtime/apps/x/events?auth_signature=abc'));
        $hub->signal('core.apps.changed', [], new ChannelAudience(['private-admin.a']));
        $hub->flush();
        $this->assertSame(3, RealtimeHub::sendErrors());
        Log::shouldHaveReceived('warning')->with('realtime: send failed', ['type' => 'core.apps.changed', 'error' => \Illuminate\Http\Client\ConnectionException::class])->once();

        try {
            $hub->signal('nope.unknown', [], new ChannelAudience(['private-admin.a']));
            $this->fail('An unknown type was accepted.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->app['env'] = 'production';
        $hub->signal('nope.unknown', [], new ChannelAudience(['private-admin.a']));
        $this->app['env'] = 'testing';
        $hub->flush();
        $this->assertSame(3, RealtimeHub::sendErrors());
    }

    /**
     * @description Deferred signals (the watchers of the models of the menu numbers - audit R-01):
     *   one signal per key and request, the audience resolved ONCE when the request is over
     *   (however many records were saved), nothing after a rollback; a session that appeared
     *   before the end still receives it. Not even the hub works in migrate / db:seed (R-16).
     * @input Real hub with Http::fake; 25 deferred signals with one key inside a transaction, one
     *   in a rolled back transaction with another key; the audience closure counted; flush();
     *   then argv "artisan db:seed".
     * @output Audience made once, one request with the session of the account; nothing for the
     *   rolled back key; in db:seed nothing queued, nothing sent.
     */
    public function test_deferred_signals_resolve_their_audience_once(): void
    {
        Http::fake(['*' => Http::response('{}', 200)]);
        $hub = new RealtimeHub(new PusherPublisher());
        $made = 0;
        $audience = function () use (&$made) {
            $made++;

            return AdminAudience::everyone();
        };
        DB::transaction(function () use ($hub, $audience) {
            foreach (range(1, 25) as $_) {
                $hub->signalDeferred('watch:core.notifications.changed:shop', 'core.notifications.changed', [], $audience);
            }
        });
        try {
            DB::transaction(function () use ($hub, $audience) {
                $hub->signalDeferred('watch:core.apps.changed:shop', 'core.apps.changed', [], $audience);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, $made);
        $this->liveSession($this->user(), 'late');
        $hub->flush();

        $this->assertSame(1, $made);
        Http::assertSentCount(1);
        $body = json_decode(Http::recorded()[0][0]->body(), true);
        $this->assertSame([RealtimeChannels::forSession('admin', 'late')], $body['channels']);
        $this->assertSame('core.notifications.changed', json_decode($body['data'], true)['type']);

        $argv = $_SERVER['argv'];
        $_SERVER['argv'] = ['artisan', 'db:seed'];
        try {
            $hub->signalDeferred('watch:core.notifications.changed:core', 'core.notifications.changed', [], $audience);
            $hub->signal('core.apps.changed', [], AdminAudience::everyone());
            $hub->flush();
        } finally {
            $_SERVER['argv'] = $argv;
        }
        Http::assertSentCount(1);
        $this->assertSame(1, $made);
    }

    /**
     * @description A new security event tells the admins who may see it to reload the numbers of
     *   the menu - not the others; at most once per 10 s (a scan records hundreds), the later
     *   events of the window once more when it ends (a delayed queued job - audit R-05); events
     *   without evaluation (info) never.
     * @input Sessions of an account with core-security-view and of one without; three recorded
     *   events in a row (queue faked); the queued job serialized and run; 11 s later an info
     *   event, then a warning one.
     * @output core.notifications.changed to the first session only, without ids, once; ONE
     *   closure job delayed by 10 s; running it (after a serialize round trip) signals once more;
     *   after the window once more again (not for the info event).
     */
    public function test_menu_numbers_follow_new_records(): void
    {
        Queue::fake();
        $this->liveSession($this->userWith(['core-security-view']), 'sec');
        $this->liveSession($this->userWith(['core-logs-view']), 'other');

        CoreSecurityEvent::record('permission_denied', 'warning', '10.0.0.1', []);
        CoreSecurityEvent::record('permission_denied', 'warning', '10.0.0.2', []);
        CoreSecurityEvent::record('permission_denied', 'warning', '10.0.0.5', []);

        $this->realtime->assertSent('core.notifications.changed', fn (array $s) => $s['ids'] === []
            && $s['channels'] === [RealtimeChannels::forSession('admin', 'sec')]);
        $this->assertCount(1, $this->realtime->sent('core.notifications.changed'));
        $this->assertSame([], $this->realtime->sentTo(RealtimeChannels::forSession('admin', 'other')));

        // the trailing signal of the window: one delayed job, serializable, signals when run
        Queue::assertPushed(CallQueuedClosure::class, 1);
        $job = Queue::pushed(CallQueuedClosure::class)->first();
        $this->assertSame(10, (int) round(now()->diffInSeconds($job->delay)));
        unserialize(serialize($job))->handle($this->app);
        $this->assertCount(2, $this->realtime->sent('core.notifications.changed'));
        $this->assertSame([RealtimeChannels::forSession('admin', 'sec')], $this->realtime->sent('core.notifications.changed')[1]['channels']);

        $this->travel(11)->seconds();
        CoreSecurityEvent::record('unauthenticated_access_attempt', 'info', '10.0.0.3', []);
        $this->assertCount(2, $this->realtime->sent('core.notifications.changed'));
        CoreSecurityEvent::record('permission_denied', 'warning', '10.0.0.4', []);
        $this->assertCount(3, $this->realtime->sent('core.notifications.changed'));
    }

    /**
     * @description System check `realtime`: skip when off; a warning when the server does not
     *   answer, refuses the API's signature (every signal would be lost - laravel/reverb older
     *   than 1.8.1 or another APP_KEY), is near its connection limit (audit R-10) or signals were
     *   lost; ok otherwise. It asks with a signed `GET /apps/<id>/connections` inside the network
     *   (path without the prefix, no body_md5).
     * @input off; server 500; unreachable (exception); 401; 403; 200 {connections: 3}; 800 of
     *   1000; 799; 200 with 2 failed sends.
     * @output skip disabled; warn unreachable (twice); warn signature (twice); ok with one signed
     *   GET to http://realtime:8080/realtime/apps/web-platform/connections; warn busy {800, 1000};
     *   ok; warn send_errors {count: 2}.
     */
    public function test_system_check(): void
    {
        $check = new RealtimeCheck();
        config(['realtime.enabled' => false]);
        $this->assertSame(['skip', 'disabled'], [$check->run()->status, $check->run()->code]);
        config(['realtime.enabled' => true]);

        // a fresh fake for every answer (the stubs of Http::fake() add up, the first one wins)
        $answer = function ($stub) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake($stub);
        };
        $answer(['*' => Http::response('', 500)]);
        $this->assertSame(['warn', 'unreachable'], [$check->run()->status, $check->run()->code]);
        $answer(fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));
        $this->assertSame('unreachable', $check->run()->code);
        $answer(['*' => Http::response('{"error":"Authentication signature invalid."}', 401)]);
        $this->assertSame(['warn', 'signature'], [$check->run()->status, $check->run()->code]);
        $answer(['*' => Http::response('', 403)]);
        $this->assertSame('signature', $check->run()->code);

        $answer(['http://realtime:8080/realtime/apps/web-platform/connections?*' => Http::response('{"connections":3}', 200)]);
        $result = $check->run();
        $this->assertSame(['ok', 'ok'], [$result->status, $result->code]);
        $requests = Http::recorded();
        $this->assertCount(1, $requests);
        /** @var HttpRequest $probe */
        [$probe] = $requests[0];
        $this->assertSame('GET', $probe->method());
        parse_str((string) parse_url($probe->url(), PHP_URL_QUERY), $query);
        $this->assertArrayNotHasKey('body_md5', $query);
        $expected = PusherPublisher::signedQuery('GET', '/apps/web-platform/connections', '', config('realtime.key'), config('realtime.secret'), (int) $query['auth_timestamp']);
        $this->assertSame($expected['auth_signature'], $query['auth_signature']);

        config(['reverb.apps.apps.0.max_connections' => 1000]);
        $answer(['*' => Http::response('{"connections":800}', 200)]);
        $result = $check->run();
        $this->assertSame(['warn', 'busy', ['connections' => 800, 'max' => 1000]], [$result->status, $result->code, $result->values]);
        $answer(['*' => Http::response('{"connections":799}', 200)]);
        $this->assertSame('ok', $check->run()->code);

        RealtimeHub::recordError();
        RealtimeHub::recordError();
        $result = $check->run();
        $this->assertSame(['warn', 'send_errors', 2], [$result->status, $result->code, $result->values['count']]);
        $this->assertSame('realtime', $check->key());
    }

    /**
     * @description Connection limit of the server (audit A2-01): default 800; without the PHP
     *   extension uv (Reverb's stream_select loop holds ~1024 open files) never above 900, a lower
     *   value is kept.
     * @input config/reverb.php with REVERB_APP_MAX_CONNECTIONS unset; 5000; 300 (no ext-uv here).
     * @output 800; 900; 300.
     */
    public function test_connection_limit_of_the_server(): void
    {
        $this->assertFalse(extension_loaded('uv'));
        $limit = fn () => (require base_path('config/reverb.php'))['apps']['apps'][0]['max_connections'];
        try {
            $this->setEnvironment('REVERB_APP_MAX_CONNECTIONS', null);
            $this->assertSame(800, $limit());
            $this->setEnvironment('REVERB_APP_MAX_CONNECTIONS', '5000');
            $this->assertSame(900, $limit());
            $this->setEnvironment('REVERB_APP_MAX_CONNECTIONS', '300');
            $this->assertSame(300, $limit());
        } finally {
            $this->setEnvironment('REVERB_APP_MAX_CONNECTIONS', null);
        }
    }

    /**
     * @description `php artisan realtime:check` (smoke test of deploy.sh): one line with the state
     *   and the code; exit 1 only when no signal can get through.
     * @input off; server answering 200; 200 with a failed send earlier; 401; unreachable.
     * @output 0 "SKIP realtime disabled"; 0 "OK realtime ok"; 0 "WARN realtime send_errors";
     *   1 "WARN realtime signature"; 1 "WARN realtime unreachable".
     */
    public function test_check_command(): void
    {
        $answer = function ($stub) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake($stub);
        };
        config(['realtime.enabled' => false]);
        $this->artisan('realtime:check')->expectsOutput('SKIP realtime disabled')->assertExitCode(0);
        config(['realtime.enabled' => true]);

        $answer(['*' => Http::response('{"channels":{}}', 200)]);
        $this->artisan('realtime:check')->expectsOutput('OK realtime ok')->assertExitCode(0);
        RealtimeHub::recordError();
        $this->artisan('realtime:check')->expectsOutput('WARN realtime send_errors')->assertExitCode(0);
        $answer(['*' => Http::response('', 401)]);
        $this->artisan('realtime:check')->expectsOutput('WARN realtime signature')->assertExitCode(1);
        $answer(fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));
        $this->artisan('realtime:check')->expectsOutput('WARN realtime unreachable')->assertExitCode(1);
    }

    /**
     * @description Realtime::signal() goes through the hub of the container (the fake in the tests).
     * @input Realtime::signal('core.apps.changed', ['app' => 2], everyone()) with one session.
     * @output recorded once with the ids and the channel.
     */
    public function test_entry_point_uses_the_hub(): void
    {
        $this->liveSession($this->user(), 'one');
        Realtime::signal('core.apps.changed', ['app' => 2], AdminAudience::everyone());

        $this->assertSame([['type' => 'core.apps.changed', 'ids' => ['app' => 2], 'channels' => [RealtimeChannels::forSession('admin', 'one')]]], $this->realtime->sent());
    }
}

/**
 * @description Test application `desk` (its tab permission) for the audiences of the realtime signals.
 */
final class RealtimeDeskApp extends AppManifest
{
    /** @var string Tab permission. */
    public const TAB = 'desk-tab';

    /** @description Test id. */
    public function id(): string
    {
        return 'desk';
    }

    /** @description Test tab permission. */
    public function tabPermission(): string
    {
        return self::TAB;
    }

    /** @description The core log (any log model). */
    public function logModel(): string
    {
        return CoreLog::class;
    }
}
