<?php
/**
 * @file RealtimeTest.php
 * @path api/tests/Apps/ProjectPortal/Feature/RealtimeTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Instant updates of the project portal (backlog B-02, zadání 4.1 / 4.2 / 4.6): the
 *   connection of a client session (background request), the authorization of its channel only,
 *   the signals of the conversations to both sides - never an internal note to a client, never
 *   anything of another project - and ended client sessions.
 * @dependencies ProjectPortalRealtimeController, PortalSignals, PortalAudience, RealtimeFake
 */

namespace Tests\Apps\ProjectPortal\Feature;

use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Models\ProjectSession;
use App\Apps\ProjectPortal\Support\PortalAudience;
use App\Apps\ProjectPortal\Support\PortalCookie;
use App\Models\Core\CoreSecurityEvent;
use App\Models\RefreshToken;
use App\Support\Realtime\RealtimeChannels;
use Tests\Apps\ProjectPortal\Support\ProjectFixtures;
use Tests\TestCase;

class RealtimeTest extends TestCase
{
    use ProjectFixtures;

    /**
     * @description A request of a client session (cookie) as a background request.
     * @param string $session Raw session token.
     * @param string $method HTTP method.
     * @param string $path Path after /api/projects/public/{token}.
     * @param Project $project Project.
     * @param array<string, mixed> $data Body.
     * @return \Illuminate\Testing\TestResponse
     */
    private function portal(string $session, string $method, string $path, Project $project, array $data = []): \Illuminate\Testing\TestResponse
    {
        $this->unencryptedCookies = [];

        return $this->withCredentials()->withUnencryptedCookie(PortalCookie::NAME, $session)
            ->withHeader(ProjectSession::BACKGROUND_HEADER, '1')
            ->json($method, "/api/projects/public/{$project->access_token}{$path}", $data);
    }

    /**
     * @description A client session learns its channel and gets it authorized - only its own; the
     *   background requests do not extend the session; realtime off answers disabled.
     * @input Session of project A: GET realtime; POST realtime/auth own channel; another session's
     *   channel; realtime off.
     * @output data {enabled, key, path, channel of the session}; expiry unchanged; {auth}; 403 +
     *   security event; enabled false.
     */
    public function test_connection_of_a_client_session(): void
    {
        $project = $this->project();
        $token = $this->portalSession($project);
        $session = ProjectSession::latest('id')->first();
        $expires = $session->expires_at->toIso8601String();
        $own = PortalAudience::channelOf($session);

        $this->travel(5)->minutes();
        $this->portal($token, 'GET', '/realtime', $project)->assertOk()->assertExactJson(['data' => [
            'enabled' => true, 'key' => config('realtime.key'), 'path' => '/realtime', 'channel' => $own,
        ]]);
        $this->assertSame($expires, $session->fresh()->expires_at->toIso8601String());
        $this->portal($token, 'POST', '/realtime/auth', $project, ['socket_id' => '3.4', 'channel_name' => $own])
            ->assertOk()->assertExactJson(['data' => RealtimeChannels::authorize('3.4', $own)]);
        $this->portal($token, 'POST', '/realtime/auth', $project, ['socket_id' => '3.4', 'channel_name' => PortalAudience::channelOf(999)])
            ->assertForbidden();
        $this->assertSame(1, CoreSecurityEvent::where('event_type', 'realtime_channel_denied')->count());
        config(['realtime.enabled' => false]);
        $this->portal($token, 'GET', '/realtime', $project)->assertOk()->assertJsonPath('data.enabled', false);
        $this->portal($token, 'POST', '/realtime/auth', $project, ['socket_id' => '3.4', 'channel_name' => $own])->assertForbidden();
    }

    /**
     * @description Messages and threads reach both sides of THEIR project: the admins of the
     *   projects page and the client sessions of the project; an internal note the admins only;
     *   another project's clients nothing.
     * @input Admin with the projects page + tab (session adm), admin without the page (session x);
     *   client sessions of project A and of project B; a new thread of A, a public message, an
     *   internal note.
     * @output portal.thread.created to adm and A; portal.thread.message to adm and A (ids project,
     *   thread, message); the note to adm only; nothing to x or B.
     */
    public function test_conversation_signals_reach_the_right_sessions(): void
    {
        $tab = \App\Support\Apps\AppRegistry::app('project-portal')->tabPermission();
        RefreshToken::create(['user_id' => $this->userWith(['project-portal-projects-view', $tab])->id, 'token' => 'a', 'family' => 'adm', 'expires_at' => now()->addDay()]);
        RefreshToken::create(['user_id' => $this->userWith([$tab])->id, 'token' => 'b', 'family' => 'x', 'expires_at' => now()->addDay()]);
        $admin = RealtimeChannels::forSession('admin', 'adm');
        $a = $this->project();
        $b = $this->project();
        $this->portalSession($a);
        $this->portalSession($b);
        $clientA = PortalAudience::channelOf(ProjectSession::where('project_id', $a->id)->first());
        $clientB = PortalAudience::channelOf(ProjectSession::where('project_id', $b->id)->first());

        $thread = $this->thread($a);
        $public = $thread->messages()->create(['author_type' => 'admin', 'author_label' => 'pm', 'body' => 'Hi']);
        $note = $thread->messages()->create(['author_type' => 'admin', 'author_label' => 'pm', 'body' => 'Secret', 'is_internal' => true]);

        $created = $this->realtime->sent('portal.thread.created');
        $this->assertSame([[$admin], [$clientA]], array_column($created, 'channels'));
        $this->assertSame(['project' => $a->id, 'thread' => $thread->id], $created[0]['ids']);
        $messages = $this->realtime->sent('portal.thread.message');
        $this->assertSame([
            ['ids' => ['project' => $a->id, 'thread' => $thread->id, 'message' => $public->id], 'channels' => [$admin]],
            ['ids' => ['project' => $a->id, 'thread' => $thread->id, 'message' => $public->id], 'channels' => [$clientA]],
            ['ids' => ['project' => $a->id, 'thread' => $thread->id, 'message' => $note->id], 'channels' => [$admin]],
        ], array_map(fn ($s) => ['ids' => $s['ids'], 'channels' => $s['channels']], $messages));
        $this->assertSame([], $this->realtime->sentTo($clientB));
        $this->assertSame([], $this->realtime->sentTo(RealtimeChannels::forSession('admin', 'x')));
    }

    /**
     * @description Changes of a thread: its state (both sides), its assignee (admins only), read
     *   by the client (both - "přečteno klientem", the other client tabs), read by an admin
     *   (admins); the time of the last message alone sends nothing.
     * @input Thread of a project with an admin and a client session; status closed; assignee;
     *   customer_last_read_at; admin_last_read_at; last_message_at.
     * @output updated → admin + client; updated → admin; read → admin + client; read → admin; nothing.
     */
    public function test_thread_changes(): void
    {
        RefreshToken::create(['user_id' => $this->sysadmin()->id, 'token' => 's', 'family' => 'sys', 'expires_at' => now()->addDay()]);
        $admin = RealtimeChannels::forSession('admin', 'sys');
        $project = $this->project();
        $this->portalSession($project);
        $client = PortalAudience::channelOf(ProjectSession::first());
        $thread = $this->thread($project);
        $channels = function (string $type) {
            $list = array_column($this->realtime->sent($type), 'channels');
            $this->realtime->reset();

            return $list;
        };
        $this->realtime->reset();

        $thread->update(['status' => 'closed']);
        $this->assertSame([[$admin], [$client]], $channels('portal.thread.updated'));
        $thread->update(['assignee_id' => $this->user()->id]);
        $this->assertSame([[$admin]], $channels('portal.thread.updated'));
        $thread->update(['customer_last_read_at' => now()]);
        $this->assertSame([[$admin], [$client]], $channels('portal.thread.read'));
        $thread->update(['admin_last_read_at' => now()]);
        $this->assertSame([[$admin]], $channels('portal.thread.read'));
        $thread->update(['last_message_at' => now()->addMinute()]);
        $this->realtime->assertNothingSent();
    }

    /**
     * @description Ending client sessions tells the open portals before the sessions go: a reset
     *   password / ended sessions / a removed account (that account), a private project and a new
     *   address of the project (all its accounts).
     * @input Sysadmin; project with accounts Klient (session k) and Petr (session p): reset
     *   Petr's password; end Klient's sessions; project made private.
     * @output portal.session.ended to p; to k; then (new sessions of both) to both.
     */
    public function test_ended_client_sessions_are_told(): void
    {
        $this->signIn($this->sysadmin());
        $project = $this->project();
        $klient = $project->accounts()->first();
        $petr = $this->portalAccount($project, 'petr', 'Petr');
        $this->portalSession($project, $klient);
        $this->portalSession($project, $petr);
        $k = PortalAudience::channelOf(ProjectSession::where('account_id', $klient->id)->first());
        $p = PortalAudience::channelOf(ProjectSession::where('account_id', $petr->id)->first());

        $this->postJson("/api/project-portal/projects/{$project->id}/accounts/{$petr->id}/password", [])->assertOk();
        $this->realtime->assertSent('portal.session.ended', fn (array $s) => $s['channels'] === [$p]);
        $this->realtime->reset();
        $this->postJson("/api/project-portal/projects/{$project->id}/accounts/{$klient->id}/sessions/end")->assertOk();
        $this->realtime->assertSent('portal.session.ended', fn (array $s) => $s['channels'] === [$k]);

        $this->realtime->reset();
        $this->portalSession($project, $klient);
        $this->portalSession($project, $petr);
        $both = array_map(fn ($s) => PortalAudience::channelOf($s), ProjectSession::where('project_id', $project->id)->get()->all());
        $this->putJson("/api/project-portal/projects/{$project->id}", ['name' => $project->name, 'visibility' => 'private'])->assertOk();
        $sent = $this->realtime->sent('portal.session.ended');
        $this->assertCount(1, $sent);
        $this->assertEqualsCanonicalizing($both, $sent[0]['channels']);
    }

    /**
     * @description A logout in the portal tells the other tabs of the same session (same
     *   browser) at once - only that session (audit R-03).
     * @input Project with sessions of Klient (logging out) and Petr; POST logout with Klient's.
     * @output portal.session.ended to Klient's channel only; the session is gone.
     */
    public function test_logout_tells_the_other_tabs(): void
    {
        $project = $this->project();
        $token = $this->portalSession($project);
        $this->portalSession($project, $this->portalAccount($project, 'petr', 'Petr'));
        $own = ProjectSession::where('account_id', $project->accounts()->first()->id)->firstOrFail();

        $this->portal($token, 'POST', '/logout', $project)->assertOk();

        $sent = $this->realtime->sent('portal.session.ended');
        $this->assertCount(1, $sent);
        $this->assertSame([PortalAudience::channelOf($own)], $sent[0]['channels']);
        $this->assertNull(ProjectSession::find($own->id));
    }

    /**
     * @description The signal types of the portal use its own prefix "portal" (shorter than the
     *   id) - every type starts with it (the core test checks the rule for all applications).
     * @input ProjectPortalApp manifest.
     * @output realtimePrefix() "portal"; every realtimeSignals() type starts with "portal.".
     */
    public function test_signal_types_use_the_prefix_of_the_portal(): void
    {
        $app = \App\Support\Apps\AppRegistry::installed()['project-portal'];
        $this->assertSame('portal', $app->realtimePrefix());
        foreach ($app->realtimeSignals() as $type) {
            $this->assertStringStartsWith('portal.', $type);
        }
    }
}
