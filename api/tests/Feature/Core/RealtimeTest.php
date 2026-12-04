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
 *   and the system check.
 * @dependencies CoreRealtimeController, AdminAudience, RealtimeHub, RealtimeCheck, RealtimeServiceProvider
 */

namespace Tests\Feature\Core;

use App\Models\Core\CoreSecurityEvent;
use App\Models\RefreshToken;
use App\Models\User;
use App\Support\Auth\UserSessions;
use App\Support\Realtime\AdminAudience;
use App\Support\Realtime\ChannelAudience;
use App\Support\Realtime\PusherPublisher;
use App\Support\Realtime\Realtime;
use App\Support\Realtime\RealtimeChannels;
use App\Support\Realtime\RealtimeHub;
use App\Support\SystemStatus\Checks\RealtimeCheck;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
     * @input Accounts: with page + tab of project-portal (sessions s1, s2), page without tab (s3),
     *   sysadmin (s4), blocked with the permissions (s5); tokens rotated / expired / past the
     *   session end / without a family; a switched-off application.
     * @output permission(): s1, s2, s4; app(): s1, s2, s4 (+ the tab only account); sysadmins(): s4;
     *   users([page]): s1, s2; sessionsOf(page, except s1): s2; unknown app: none.
     */
    public function test_audiences_follow_the_rules_of_the_api(): void
    {
        $tab = \App\Support\Apps\AppRegistry::app('project-portal')->tabPermission();
        $page = $this->userWith(['project-portal-projects-view', $tab]);
        $noTab = $this->userWith(['project-portal-projects-view']);
        $tabOnly = $this->userWith([$tab]);
        $sysadmin = $this->sysadmin();
        $blocked = $this->userWith(['project-portal-projects-view', $tab], ['is_blocked' => true]);
        foreach ([[$page, 's1'], [$page, 's2'], [$noTab, 's3'], [$sysadmin, 's4'], [$blocked, 's5'], [$tabOnly, 's6']] as [$user, $family]) {
            $this->liveSession($user, $family);
        }
        $this->liveSession($page, 'rotated', ['rotated_at' => now()]);
        $this->liveSession($page, 'expired', ['expires_at' => now()->subMinute()]);
        $this->liveSession($page, 'ended', ['session_expires_at' => now()->subMinute()]);
        RefreshToken::create(['user_id' => $page->id, 'token' => 'x', 'family' => null, 'expires_at' => now()->addDay()]);
        $ch = fn (string ...$families) => array_map(fn ($f) => RealtimeChannels::forSession('admin', $f), $families);
        $sorted = function (array $channels) { sort($channels); return $channels; };

        $this->assertSame($sorted($ch('s1', 's2', 's4')), $sorted(AdminAudience::permission('project-portal-projects-view', 'project-portal')->channels()));
        $this->assertSame($sorted($ch('s1', 's2', 's4', 's6')), $sorted(AdminAudience::app('project-portal')->channels()));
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
     * @input Hub with the server answering 500; an unknown type in the tests; the same outside the tests.
     * @output flush() without an exception and sendErrors() 1; InvalidArgumentException; no exception.
     */
    public function test_failures_never_break_a_request(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        $hub = new RealtimeHub(new PusherPublisher());
        $hub->signal('core.apps.changed', [], new ChannelAudience(['private-admin.a']));
        $hub->flush();
        $this->assertSame(1, RealtimeHub::sendErrors());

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
        $this->assertSame(1, RealtimeHub::sendErrors());
    }

    /**
     * @description A new security event tells the admins who may see it to reload the numbers of
     *   the menu - not the others; at most once per 10 s (a scan records hundreds); events
     *   without evaluation (info) never.
     * @input Sessions of an account with core-security-view and of one without; two recorded
     *   events in a row; 11 s later an info event, then a warning one.
     * @output core.notifications.changed to the first session only, without ids, once; once more
     *   after the window (not for the info event).
     */
    public function test_menu_numbers_follow_new_records(): void
    {
        $this->liveSession($this->userWith(['core-security-view']), 'sec');
        $this->liveSession($this->userWith(['core-logs-view']), 'other');

        CoreSecurityEvent::record('permission_denied', 'warning', '10.0.0.1', []);
        CoreSecurityEvent::record('permission_denied', 'warning', '10.0.0.2', []);

        $this->realtime->assertSent('core.notifications.changed', fn (array $s) => $s['ids'] === []
            && $s['channels'] === [RealtimeChannels::forSession('admin', 'sec')]);
        $this->assertCount(1, $this->realtime->sent('core.notifications.changed'));
        $this->assertSame([], $this->realtime->sentTo(RealtimeChannels::forSession('admin', 'other')));
        $this->travel(11)->seconds();
        CoreSecurityEvent::record('unauthenticated_access_attempt', 'info', '10.0.0.3', []);
        $this->assertCount(1, $this->realtime->sent('core.notifications.changed'));
        CoreSecurityEvent::record('permission_denied', 'warning', '10.0.0.4', []);
        $this->assertCount(2, $this->realtime->sent('core.notifications.changed'));
    }

    /**
     * @description System check `realtime`: skip when off, warning when the server does not answer
     *   or signals were lost, ok otherwise; the health address inside the network.
     * @input off; server 500; server unreachable (exception); server 200; 200 with 2 failed sends.
     * @output skip disabled; warn unreachable (twice); ok; warn send_errors {count: 2}.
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
        $answer(['http://realtime:8080/realtime/up' => Http::response('{}', 200)]);
        $this->assertSame(['ok', 'ok'], [$check->run()->status, $check->run()->code]);
        RealtimeHub::recordError();
        RealtimeHub::recordError();
        $result = $check->run();
        $this->assertSame(['warn', 'send_errors', 2], [$result->status, $result->code, $result->values['count']]);
        $this->assertSame('realtime', $check->key());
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
