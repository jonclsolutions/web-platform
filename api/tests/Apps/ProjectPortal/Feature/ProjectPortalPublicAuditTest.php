<?php

/**
 * @file ProjectPortalPublicAuditTest.php
 * @path api/tests/Apps/ProjectPortal/Feature/ProjectPortalPublicAuditTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the audit of the public part of the project portal (2026-11,
 *   VP-09 … VP-27): a new e-mail of a client is used only after its confirmation (code / link,
 *   never a sign-in), the session ends 24 h after the client's last action and 30 days after the
 *   sign-in, wrong passwords of one login name lock it for a while, the list of threads carries
 *   no messages and searches on the server, paging and the approval decision are robust, the team
 *   e-mails pause per thread and each user can switch them off, the "what is new" feed groups the
 *   messages of a thread.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\ProjectPortal\Support\ProjectFixtures, Mail / Storage fakes.
 */

namespace Tests\Apps\ProjectPortal\Feature;

use App\Apps\ProjectPortal\Mail\ProjectAccessMail;
use App\Apps\ProjectPortal\Mail\ProjectTeamNotificationMail;
use App\Apps\ProjectPortal\Mail\ProjectThreadActivityMail;
use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Models\ProjectAccount;
use App\Apps\ProjectPortal\Models\ProjectApproval;
use App\Apps\ProjectPortal\Models\ProjectLoginCode;
use App\Apps\ProjectPortal\Models\ProjectPortalLog;
use App\Apps\ProjectPortal\Models\ProjectPortalUserPreference;
use App\Apps\ProjectPortal\Models\ProjectSession;
use App\Apps\ProjectPortal\Services\ProjectNotifier;
use App\Apps\ProjectPortal\Support\PortalCookie;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Apps\ProjectPortal\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * @description Public API of the project portal after the audit of the public part.
 */
class ProjectPortalPublicAuditTest extends TestCase
{
    use ProjectFixtures;

    /** @var Project Public project `portal-token` with the account `klient`. */
    private Project $portal;

    /** @var ProjectAccount The account `klient`. */
    private ProjectAccount $account;

    /** @var string Raw session token of `klient`. */
    private string $session;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        Mail::fake();
        $this->portal = $this->project(['access_token' => 'portal-token']);
        $this->account = $this->portal->accounts()->sole();
        $this->account->forceFill(['email' => 'old@client.cz', 'email_verified_at' => now()])->save();
        $this->session = $this->portalSession($this->portal);
    }

    /**
     * @description A portal request of the signed-in client.
     * @param string $method HTTP method.
     * @param string $path Path below the project.
     * @param array<string, mixed> $data Body.
     * @param array<string, string> $headers Extra headers.
     * @return \Illuminate\Testing\TestResponse
     */
    private function portal(string $method, string $path = '', array $data = [], array $headers = []): \Illuminate\Testing\TestResponse
    {
        $this->unencryptedCookies = [];

        return $this->withCredentials()->withUnencryptedCookie(PortalCookie::NAME, $this->session)
            ->json($method, "/api/projects/public/portal-token{$path}", $data, $headers);
    }

    /**
     * @description Code and link of the last confirmation e-mail of a new address.
     * @return array{code: string|null, link: string, to: string}
     */
    private function lastConfirmation(): array
    {
        $found = null;
        Mail::assertSent(ProjectAccessMail::class, function (ProjectAccessMail $mail) use (&$found) {
            if ($mail->kind === ProjectAccessMail::KIND_EMAIL_CHANGE) {
                $found = ['code' => $mail->code, 'link' => $mail->link, 'to' => $mail->to[0]['address'] ?? ''];
            }
            return true;
        });

        return $found ?? $this->fail('No confirmation e-mail');
    }

    /**
     * @description A new address waits for its confirmation (VP-09): the address in use and its
     *   notifications stay, the code + link go to the NEW address only; a wrong code is refused;
     *   the right code moves it into use (proven), the previous address gets a notice with the new
     *   one masked; the log names no address.
     * @input Account with old@client.cz; POST account {email new@client.cz}; confirm '000000' (if
     *   not the code); confirm with the code.
     * @output email still old, pending new, e-mail KIND_EMAIL_CHANGE to new@ (code + link to
     *   "My account"); 422 EMAIL_CODE_INVALID; 200 email new@, verified, pending null; notice
     *   KIND_EMAIL_CHANGED queued to old@ with n***@client.cz; no address in the portal log.
     */
    public function test_new_email_waits_for_the_code(): void
    {
        $this->portal('POST', '/account', ['email' => 'new@client.cz'])->assertOk()
            ->assertJsonPath('data.account.email', 'old@client.cz')->assertJsonPath('data.account.pending_email', 'new@client.cz')
            ->assertJsonPath('meta.email_confirmation_sent', true);
        $sent = $this->lastConfirmation();
        $this->assertSame('new@client.cz', $sent['to']);
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $sent['code']);
        Mail::assertSent(ProjectAccessMail::class, fn (ProjectAccessMail $mail) => $mail->kind === ProjectAccessMail::KIND_EMAIL_CHANGE
            && str_contains($mail->render(), '/projects/portal-token/account?confirm-email='));

        $wrong = $sent['code'] === '000000' ? '111111' : '000000';
        $this->portal('POST', '/account/email/confirm', ['code' => $wrong])->assertStatus(422)->assertJsonPath('error_code', 'EMAIL_CODE_INVALID');
        $this->assertSame('old@client.cz', $this->account->fresh()->email);

        $this->portal('POST', '/account/email/confirm', ['code' => $sent['code']])->assertOk()
            ->assertJsonPath('data.account.email', 'new@client.cz')->assertJsonPath('data.account.email_verified', true)
            ->assertJsonPath('data.account.pending_email', null);
        Mail::assertQueued(ProjectAccessMail::class, fn (ProjectAccessMail $mail) => $mail->kind === ProjectAccessMail::KIND_EMAIL_CHANGED
            && $mail->hasTo('old@client.cz') && $mail->detail === 'n***@client.cz');
        $logs = ProjectPortalLog::whereIn('event_type', ['portal_account_settings', 'portal_email_changed'])->get();
        $this->assertCount(2, $logs);
        $this->assertStringNotContainsString('client.cz', $logs->toJson());
    }

    /**
     * @description The link of the confirmation e-mail confirms without a session (another device)
     *   but is never a sign-in link; a used link is refused; a link of another project is refused.
     * @input POST account {email new@}; the link as a sign-in link; confirm-link without a cookie;
     *   the same link again; a link of another project's account.
     * @output login/link 401; confirm-link 200 {email_confirmed} and the address in use; 410
     *   EMAIL_LINK_INVALID twice.
     */
    public function test_confirmation_link_confirms_but_never_signs_in(): void
    {
        $this->portal('POST', '/account', ['email' => 'new@client.cz'])->assertOk();
        $link = $this->lastConfirmation()['link'];

        $this->postJson('/api/projects/public/portal-token/login/link', ['link' => $link])->assertStatus(401);
        $this->postJson('/api/projects/public/portal-token/account/email/confirm-link', ['link' => $link])->assertOk()
            ->assertJsonPath('data.email_confirmed', true);
        $this->assertSame(['new@client.cz', null], [$this->account->fresh()->email, $this->account->fresh()->pending_email]);
        $this->postJson('/api/projects/public/portal-token/account/email/confirm-link', ['link' => $link])->assertStatus(410)
            ->assertJsonPath('error_code', 'EMAIL_LINK_INVALID');

        $other = $this->project(['access_token' => 'other-token']);
        $foreign = $other->accounts()->sole();
        $foreign->forceFill(['pending_email' => 'x@y.cz'])->save();
        $issued = ProjectLoginCode::issue($foreign, ProjectLoginCode::PURPOSE_EMAIL);
        $this->postJson('/api/projects/public/portal-token/account/email/confirm-link', ['link' => $issued['link']])->assertStatus(410);
        $this->assertNull($foreign->fresh()->email);
    }

    /**
     * @description Cancel, typing the address in use again, removing the address, a failing e-mail
     *   and the limit of requests; an address changed by the administration drops the waiting one.
     * @input pending new@ → cancel; pending again → POST the old address; pending again → POST ''
     *   (removal); mailer broken → POST new@; 5 requests within an hour → 6th; admin sets another
     *   address while one waits.
     * @output pending null each time (codes expired); removal: email null at once; send failure 503
     *   EMAIL_SEND_FAILED and nothing waiting; 6th 429 EMAIL_CHANGE_LIMIT; admin change clears pending.
     */
    public function test_cancel_remove_failure_and_limit(): void
    {
        $this->portal('POST', '/account', ['email' => 'new@client.cz'])->assertOk();
        $this->portal('POST', '/account/email/cancel')->assertOk()->assertJsonPath('data.account.pending_email', null);
        $this->assertSame(0, ProjectLoginCode::where('purpose', 'email')->where('expires_at', '>', now())->count());

        $this->portal('POST', '/account', ['email' => 'new2@client.cz'])->assertOk();
        $this->portal('POST', '/account', ['email' => 'OLD@client.cz'])->assertOk()
            ->assertJsonPath('data.account.pending_email', null)->assertJsonPath('data.account.email', 'old@client.cz');

        $this->portal('POST', '/account', ['email' => 'new3@client.cz'])->assertOk();
        $this->portal('POST', '/account', ['email' => ''])->assertOk()
            ->assertJsonPath('data.account.email', null)->assertJsonPath('data.account.pending_email', null);
        $this->account->forceFill(['email' => 'old@client.cz'])->save();

        $this->portal('POST', '/account/email/resend')->assertStatus(422)->assertJsonPath('error_code', 'NO_PENDING_EMAIL');
        $this->travel(2)->hours();
        $this->breakMailer();
        Mail::swap(new \Illuminate\Mail\MailManager(app()));
        $this->portal('POST', '/account', ['email' => 'typo@client.cz'])->assertStatus(503)->assertJsonPath('error_code', 'EMAIL_SEND_FAILED');
        $this->assertNull($this->account->fresh()->pending_email);

        Mail::fake();
        $this->travel(2)->hours();
        foreach (range(1, ProjectLoginCode::MAX_REQUESTS_PER_HOUR) as $i) {
            $this->portal('POST', '/account', ['email' => "n{$i}@client.cz"])->assertOk();
        }
        $this->portal('POST', '/account', ['email' => 'n9@client.cz'])->assertStatus(429)->assertJsonPath('error_code', 'EMAIL_CHANGE_LIMIT');

        $account = $this->account->fresh();
        $this->assertNotNull($account->pending_email);
        $account->update(['email' => 'set-by-admin@client.cz']);
        $this->assertNull($account->fresh()->pending_email);
    }

    /**
     * @description The automatic refreshes of the page do not extend the session; no session lives
     *   longer than 30 days from the sign-in (VP-10).
     * @input A session; a background request (X-Portal-Background: 1) 1 h later; a normal one;
     *   29 days of normal requests every 12 h; then one more day.
     * @output Background: expires_at and the cookie unchanged; normal: extended + cookie; the
     *   expiry never passes created_at + 30 days; after 30 days 401.
     */
    public function test_session_slides_only_with_the_client_and_ends_after_30_days(): void
    {
        $session = ProjectSession::sole();
        $expires = $session->expires_at->toDateTimeString();

        $this->travel(1)->hours();
        $background = $this->portal('GET', '', [], [ProjectSession::BACKGROUND_HEADER => '1'])->assertOk();
        $this->assertSame($expires, $session->fresh()->expires_at->toDateTimeString());
        $this->assertNull(collect($background->headers->getCookies())->first(fn ($c) => $c->getName() === PortalCookie::NAME));

        $this->portal('GET')->assertOk()->assertCookie(PortalCookie::NAME);
        $this->assertTrue($session->fresh()->expires_at->greaterThan($expires));

        for ($i = 0; $i < 58; $i++) {
            $this->travel(12)->hours();
            $this->portal('GET')->assertOk();
        }
        $this->assertTrue($session->fresh()->expires_at->lessThanOrEqualTo($session->created_at->copy()->addDays(ProjectSession::MAX_AGE_DAYS)));
        $this->travel(1)->days();
        $this->portal('GET')->assertStatus(401);
    }

    /**
     * @description Wrong passwords of one login name lock it for 15 minutes, whatever the address
     *   (VP-14); another login name is not affected; the lock ends.
     * @input 5 wrong passwords of `klient` (the per-IP limit of the route switched off); the right
     *   password; a wrong password of `eva`; 15 minutes later the right password of `klient`.
     * @output 401 ×5; 429 with retry_after; eva 401; then 200.
     */
    public function test_wrong_passwords_lock_the_login_name(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->portalAccount($this->portal, 'eva', 'Eva');
        foreach (range(1, 5) as $i) {
            $this->postJson('/api/projects/public/portal-token/login', ['username' => 'klient', 'password' => 'wrong'])->assertStatus(401);
        }
        $this->postJson('/api/projects/public/portal-token/login', ['username' => 'Klient', 'password' => $this->projectPassword])
            ->assertStatus(429)->assertJsonStructure(['retry_after']);
        $this->postJson('/api/projects/public/portal-token/login', ['username' => 'eva', 'password' => 'wrong'])->assertStatus(401);

        $this->travel(16)->minutes();
        $this->postJson('/api/projects/public/portal-token/login', ['username' => 'klient', 'password' => $this->projectPassword])->assertOk();
    }

    /**
     * @description The list of threads carries no messages and searches on the server - subjects
     *   and client-visible messages only (VP-10); paging of older messages takes 1-100 (VP-27).
     * @input Thread A 'Logo' (customer 'blue please', admin 'ok', internal 'secret plan'), thread B
     *   'Invoice'; GET threads; ?q=blue; ?q=Invo; ?q=secret; older messages with limit -5 / 0.
     * @output no `messages` key, B before A (threads of the same second by the newer one), unread counts; [A]; [B]; []; 1 message each (has_more true).
     */
    public function test_thread_list_and_paging(): void
    {
        $a = $this->thread($this->portal, ['subject' => 'Logo'], [['customer', 'blue please'], ['admin', 'ok']]);
        $a->messages()->create(['author_type' => 'admin', 'author_label' => 'Dev', 'body' => 'secret plan', 'is_internal' => true]);
        $this->thread($this->portal, ['subject' => 'Invoice']);

        $list = $this->portal('GET', '/threads')->assertOk()->assertJsonCount(2, 'data')->json('data');
        foreach ($list as $thread) {
            $this->assertArrayNotHasKey('messages', $thread);
        }
        $this->assertSame(['Invoice' => 0, 'Logo' => 1], array_column($list, 'unread_count', 'subject'));
        $subjects = fn (string $q) => array_column($this->portal('GET', '/threads?q=' . urlencode($q))->json('data'), 'subject');
        $this->assertSame(['Logo'], $subjects('blue'));
        $this->assertSame(['Invoice'], $subjects('Invo'));
        $this->assertSame([], $subjects('secret'));
        $this->assertSame([], $subjects('%'));

        foreach (['-5', '0'] as $limit) {
            $this->portal('GET', "/threads/{$a->id}/messages?limit={$limit}")->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('meta.has_more_older_messages', true);
        }
    }

    /**
     * @description A decided approval refuses a second decision (also two at the same moment -
     *   the row is read again under a lock, VP-27).
     * @input A pending approval; approve; request changes.
     * @output 200; 422 decision; one decision stored.
     */
    public function test_an_approval_is_decided_once(): void
    {
        $approval = $this->portal->approvals()->create(['title' => 'Design', 'status' => ProjectApproval::STATUS_PENDING, 'requested_at' => now()]);

        $this->portal('POST', "/approvals/{$approval->id}/decision", ['decision' => 'approved'])->assertOk();
        $this->portal('POST', "/approvals/{$approval->id}/decision", ['decision' => 'changes_requested', 'comment' => 'No'])
            ->assertStatus(422)->assertJsonValidationErrors(['decision']);
        $this->assertSame(1, $approval->decisions()->count());
    }

    /**
     * @description Team e-mails about a thread pause for 10 minutes per recipient; a user who
     *   switched them off gets none and nobody gets it instead (VP-16); approval decisions have
     *   their own switch; only the people who answer clients may change their switches.
     * @input Two administrators A and B; 3 client messages within a minute; A switches the messages
     *   off (PUT my-notifications); 11 minutes later a message; a decision with A's approvals off;
     *   GET / PUT as a user without the permission.
     * @output 2 e-mails (one per admin); then only B's; the decision e-mail to B only; log
     *   'team_email_preferences'; GET shows the switches; 403 without the permission.
     */
    public function test_team_emails_pause_and_can_be_switched_off(): void
    {
        $a = $this->userWith(['project-portal-projects-update']);
        $b = $this->userWith(['project-portal-projects-update']);
        $thread = $this->thread($this->portal);
        foreach (range(1, 3) as $i) {
            $this->portal('POST', "/threads/{$thread->id}/messages", ['body' => "Message {$i}"])->assertCreated();
        }
        Mail::assertQueued(ProjectThreadActivityMail::class, 2);

        $this->signIn($a);
        $this->getJson('/api/project-portal/my-notifications')->assertOk()
            ->assertExactJson(['data' => ['notify_client_messages' => true, 'notify_approval_decisions' => true]]);
        $this->putJson('/api/project-portal/my-notifications', ['notify_client_messages' => false, 'notify_approval_decisions' => false])->assertOk()
            ->assertJsonPath('data.notify_client_messages', false);
        $this->assertStringContainsString('notify_client_messages off', ProjectPortalLog::where('event_type', 'team_email_preferences')->sole()->description);

        Mail::fake();
        $this->travel(ProjectNotifier::TEAM_MAIL_COOLDOWN_SECONDS + 60)->seconds();
        $this->portal('POST', "/threads/{$thread->id}/messages", ['body' => 'Later'])->assertCreated();
        Mail::assertQueued(ProjectThreadActivityMail::class, 1);
        Mail::assertQueued(ProjectThreadActivityMail::class, fn ($mail) => $mail->hasTo($b->user_email));
        $approval = $this->portal->approvals()->create(['title' => 'Design', 'status' => ProjectApproval::STATUS_PENDING, 'requested_at' => now()]);
        $this->portal('POST', "/approvals/{$approval->id}/decision", ['decision' => 'approved'])->assertOk();
        Mail::assertQueued(ProjectTeamNotificationMail::class, fn ($mail) => $mail->hasTo($b->user_email));
        Mail::assertNotQueued(ProjectTeamNotificationMail::class, fn ($mail) => $mail->hasTo($a->user_email));

        $this->signIn($this->userWith(['project-portal-projects-view']));
        $this->getJson('/api/project-portal/my-notifications')->assertStatus(403);
        $this->assertFalse(ProjectPortalUserPreference::find($a->id)->notify_client_messages);
    }

    /**
     * @description "What is new" shows the messages of a thread of one day as ONE item with the
     *   count (VP-15) - other news is not pushed out.
     * @input 30 supplier replies today in one thread, 2 yesterday; a published update.
     * @output activity: one reply item with count 30, one with count 2, the update.
     */
    public function test_activity_groups_the_messages_of_a_thread(): void
    {
        $thread = $this->thread($this->portal, ['subject' => 'Logo']);
        foreach (range(1, 2) as $i) {
            $thread->messages()->create(['author_type' => 'admin', 'author_label' => 'Dev', 'body' => "Old {$i}"])
                ->forceFill(['created_at' => now()->subDay()])->save();
        }
        foreach (range(1, 30) as $i) {
            $thread->messages()->create(['author_type' => 'admin', 'author_label' => 'Dev', 'body' => "Reply {$i}"]);
        }
        $this->portal->updates()->create(['title' => 'Analysis done', 'body' => 'Done', 'published_at' => now(), 'first_published_at' => now()]);

        $items = collect($this->portal('GET', '/activity')->assertOk()->json('data'));
        $replies = $items->where('type', 'reply')->values();
        $this->assertSame([30, 2], $replies->pluck('count')->all());
        $this->assertTrue($items->contains(fn ($item) => $item['type'] === 'update'));
    }

    /**
     * @description The client sets the colour mode of the portal for its own account: the answer
     *   and the next session answer bring it, nothing else changes, no line in the portal log; only
     *   light / dark.
     * @input POST account {ui_theme: dark}; GET the portal; POST {ui_theme: 'blue'}.
     * @output account.ui_theme dark twice, e-mail unchanged, no portal_account_settings log; 422.
     */
    public function test_client_sets_the_colour_mode(): void
    {
        $this->portal('GET')->assertOk()->assertJsonPath('data.account.ui_theme', 'light');
        $this->portal('POST', '/account', ['ui_theme' => 'dark'])->assertOk()
            ->assertJsonPath('data.account.ui_theme', 'dark')
            ->assertJsonPath('data.account.email', 'old@client.cz');
        $this->portal('GET')->assertJsonPath('data.account.ui_theme', 'dark');
        $this->assertSame('dark', $this->account->fresh()->ui_theme);
        $this->assertFalse(ProjectPortalLog::where('event_type', 'portal_account_settings')->exists());

        $this->portal('POST', '/account', ['ui_theme' => 'blue'])->assertStatus(422)->assertJsonValidationErrors('ui_theme');
    }
}
