<?php
/**
 * @file RealtimeSignalsTest.php
 * @path api/tests/Feature/Core/RealtimeSignalsTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Signals of the core (backlog B-02, stage 2): ended sessions are told before their
 *   tokens go (block, new e-mail / password, other login, e-mail policy), changed permissions
 *   reach the accounts concerned, a kind seen in one tab clears the others.
 * @dependencies UserSessions, UserController, CoreRoleController, CoreNotificationController,
 *   AdminAudience, RealtimeFake (Tests\TestCase)
 */

namespace Tests\Feature\Core;

use App\Models\RefreshToken;
use App\Models\User;
use App\Support\Auth\UserSessions;
use App\Support\Realtime\AdminAudience;
use App\Support\Realtime\RealtimeChannels;
use Tests\TestCase;

class RealtimeSignalsTest extends TestCase
{
    /**
     * @description A live session (current refresh token of a family).
     * @param User $user Account.
     * @param string $family Family.
     * @return string Its channel.
     */
    private function liveSession(User $user, string $family): string
    {
        RefreshToken::create([
            'user_id' => $user->id, 'token' => hash('sha256', $family), 'family' => $family,
            'expires_at' => now()->addDay(), 'session_expires_at' => now()->addDays(30),
        ]);

        return RealtimeChannels::forSession('admin', $family);
    }

    /**
     * @description Ending sessions tells exactly those sessions: all of them, or all but the
     *   current one; a blocked or deleted account still gets the signal (personal audience).
     * @input Account with sessions a, b; endOthers() from a token of family a; endAll(); a
     *   blocked account with session c (users()); a soft-deleted account with session d.
     * @output auth.session.ended to b only (a stays); endAll() to a (b ended already), no refresh
     *   token left; users([blocked]) = c; sessionsOf(deleted) = d.
     */
    public function test_ended_sessions_are_told(): void
    {
        $user = $this->user();
        $a = $this->liveSession($user, 'a');
        $b = $this->liveSession($user, 'b');
        $token = $user->createToken(UserSessions::accessTokenName('a'))->plainTextToken;

        $request = \Illuminate\Http\Request::create('/');
        $request->headers->set('Authorization', "Bearer {$token}");
        $request->setUserResolver(fn () => \Laravel\Sanctum\PersonalAccessToken::findToken($token)->tokenable->withAccessToken(\Laravel\Sanctum\PersonalAccessToken::findToken($token)));
        UserSessions::endOthers($user, $request);
        $this->assertSame([['type' => 'auth.session.ended', 'ids' => [], 'channels' => [$b]]], $this->realtime->sent());

        $this->realtime->reset();
        UserSessions::endAll($user);
        $this->assertSame([$a], $this->realtime->sent('auth.session.ended')[0]['channels']);
        $this->assertSame(0, RefreshToken::where('user_id', $user->id)->count());

        $blocked = $this->user(['is_blocked' => true]);
        $c = $this->liveSession($blocked, 'c');
        $this->assertSame([$c], AdminAudience::users([$blocked->id])->channels());
        $deleted = $this->user();
        $d = $this->liveSession($deleted, 'd');
        $deleted->delete();
        $this->assertSame([$d], AdminAudience::sessionsOf($deleted)->channels());
    }

    /**
     * @description Blocking an account through the API ends its sessions and tells them.
     * @input Sysadmin blocks an account with session x (PUT is_blocked true).
     * @output 200; auth.session.ended to x; no refresh token left.
     */
    public function test_blocking_tells_the_sessions(): void
    {
        $this->signIn($this->sysadmin());
        $target = $this->user();
        $x = $this->liveSession($target, 'x');

        $this->putJson("/api/core/users/{$target->id}", ['is_blocked' => true])->assertOk();

        $this->realtime->assertSent('auth.session.ended', fn (array $s) => $s['channels'] === [$x]);
        $this->assertSame(0, RefreshToken::where('user_id', $target->id)->count());
    }

    /**
     * @description Changed permissions reach the accounts concerned: the accounts of a role whose
     *   permissions changed; an account whose role changed. Saving the same permissions sends nothing.
     * @input Role with two accounts (sessions r1, r2) and one other account (s3); PUT permissions
     *   of the role (changed, then the same); PUT role_id of the other account.
     * @output auth.permissions.changed to r1 + r2; nothing for the unchanged save; then to s3.
     */
    public function test_changed_permissions_are_told(): void
    {
        $this->signIn($this->sysadmin());
        $this->permission('core-security-view');
        $role = $this->role('editor', ['core-logs-view']);
        $one = $this->user([], $role);
        $two = $this->user([], $role);
        $other = $this->userWith(['core-logs-view']);
        $r1 = $this->liveSession($one, 'r1');
        $r2 = $this->liveSession($two, 'r2');
        $s3 = $this->liveSession($other, 's3');

        $this->confirmPassword("role:{$role->id}");
        $this->putJson("/api/core/roles/{$role->id}/permissions", ['permission_keys' => ['core-logs-view', 'core-security-view']])->assertOk();
        $sent = $this->realtime->sent('auth.permissions.changed');
        $this->assertCount(1, $sent);
        $channels = $sent[0]['channels'];
        sort($channels);
        $expected = [$r1, $r2];
        sort($expected);
        $this->assertSame($expected, $channels);

        $this->realtime->reset();
        $this->confirmPassword("role:{$role->id}");
        $this->putJson("/api/core/roles/{$role->id}/permissions", ['permission_keys' => ['core-security-view', 'core-logs-view']])->assertOk();
        $this->realtime->assertNotSent('auth.permissions.changed');

        $this->confirmPassword("user:{$other->id}");
        $this->putJson("/api/core/users/{$other->id}", ['role_id' => $role->id])->assertOk();
        $this->realtime->assertSent('auth.permissions.changed', fn (array $s) => $s['channels'] === [$s3]);
    }

    /**
     * @description A kind opened in one tab clears the numbers in the other tabs of the account;
     *   nothing is sent when no kind was marked.
     * @input Account with core-security-view (and the core tab) and session n; POST notifications/seen with its
     *   kind; with an unknown kind.
     * @output core.notifications.seen to n; then nothing more.
     */
    public function test_seen_kinds_reach_the_other_tabs(): void
    {
        $user = $this->userWith(['core-security-view', 'view-core']);
        $n = $this->liveSession($user, 'n');
        $this->signIn($user);
        $this->getJson('/api/core/notifications')->assertOk();

        $this->postJson('/api/core/notifications/seen', ['kinds' => ['core_security_events']])->assertOk();
        $this->realtime->assertSent('core.notifications.seen', fn (array $s) => $s['channels'] === [$n]);

        $this->realtime->reset();
        $this->postJson('/api/core/notifications/seen', ['kinds' => ['web_inquiries']])->assertOk();
        $this->realtime->assertNotSent('core.notifications.seen');
    }
}
