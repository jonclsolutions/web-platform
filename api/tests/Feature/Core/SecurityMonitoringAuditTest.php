<?php

/**
 * @file SecurityMonitoringAuditTest.php
 * @path api/tests/Feature/Core/SecurityMonitoringAuditTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the security monitoring audit 2026-11-29 (SE-01 - SE-08): attacks
 *   are kept as evidence (states, purge, deleting), a shorter retention needs the delete permission
 *   and the password, the impact of a retention, the e-mail alerts of critical events (own choice,
 *   permission, one per type and hour), informative events need no triage, who evaluated an event,
 *   evaluating the similar events, an event that goes on after the triage, the limits of the list.
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers).
 */

namespace Tests\Feature\Core;

use App\Mail\Core\SecurityAlertMail;
use App\Models\Core\CoreSecurityEvent;
use App\Models\Core\CoreSecuritySetting;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SecurityMonitoringAuditTest extends TestCase
{
    /** Every permission of the monitoring. */
    private const ALL = ['core-security-view', 'core-security-update', 'core-security-delete'];

    /**
     * @description Inserts an event row directly (bypassing the bucketing).
     * @param array<string, mixed> $attributes Column overrides.
     * @return CoreSecurityEvent
     */
    private function event(array $attributes = []): CoreSecurityEvent
    {
        static $n = 0;
        $n++;

        return CoreSecurityEvent::create(array_merge([
            'fingerprint' => hash('sha256', "audit-event-{$n}"), 'event_type' => 'login_failed', 'severity' => 'warning',
            'ip_address' => '10.0.0.1', 'occurrences' => 1, 'first_seen_at' => now(), 'last_seen_at' => now(), 'status' => 'new',
        ], $attributes));
    }

    /**
     * @description SE-02: a confirmed attack only goes on to "closed", a closed attack keeps its
     *   state, only a confirmed attack can be closed; who and when is stored.
     * @input PUT status: confirmed_attack → reviewed; → attack_closed; closed → new; new event → attack_closed.
     * @output 422 ATTACK_STATUS_LOCKED; 200 with reviewed_by / reviewed_at; 422 LOCKED; 422 ATTACK_NOT_CONFIRMED.
     */
    public function test_an_attack_stays_evidence(): void
    {
        $me = $this->signIn($this->userWith(self::ALL));
        $attack = $this->event(['status' => 'confirmed_attack']);

        $this->putJson("/api/core/security_events/{$attack->id}", ['status' => 'reviewed'])
            ->assertStatus(422)->assertJsonPath('error_code', 'ATTACK_STATUS_LOCKED');
        $this->putJson("/api/core/security_events/{$attack->id}", ['status' => 'attack_closed', 'notes' => 'Blocked at the firewall'])
            ->assertOk()->assertJsonPath('data.status', 'attack_closed')
            ->assertJsonPath('data.reviewed_by.id', $me->id)
            ->assertJsonPath('data.deletable', false);
        $this->assertNotNull($attack->fresh()->reviewed_at);
        $this->putJson("/api/core/security_events/{$attack->id}", ['status' => 'new'])
            ->assertStatus(422)->assertJsonPath('error_code', 'ATTACK_STATUS_LOCKED');
        $this->putJson("/api/core/security_events/{$attack->id}", ['notes' => 'Reported to the hosting'])->assertOk();

        $other = $this->event();
        $this->putJson("/api/core/security_events/{$other->id}", ['status' => 'attack_closed'])
            ->assertStatus(422)->assertJsonPath('error_code', 'ATTACK_NOT_CONFIRMED');
    }

    /**
     * @description SE-04: one by one only a reviewed event or a false positive is deleted.
     * @input DELETE a new, a confirmed, a closed, a false positive event.
     * @output 422 EVENT_NOT_DELETABLE ×3 (rows stay); 200 (row gone).
     */
    public function test_only_evaluated_harmless_events_are_deleted(): void
    {
        $this->signIn($this->userWith(self::ALL));

        foreach (['new', 'confirmed_attack', 'attack_closed'] as $status) {
            $event = $this->event(['status' => $status]);
            $this->deleteJson("/api/core/security_events/{$event->id}")
                ->assertStatus(422)->assertJsonPath('error_code', 'EVENT_NOT_DELETABLE');
            $this->assertNotNull($event->fresh());
        }
        $harmless = $this->event(['status' => 'false_positive']);
        $this->deleteJson("/api/core/security_events/{$harmless->id}")->assertOk();
        $this->assertNull($harmless->fresh());
    }

    /**
     * @description SE-02: the nightly and the manual purge keep the confirmed attacks; a closed
     *   attack counts its retention from the closing.
     * @input Retention 30; events 40 days old: reviewed, confirmed, closed 40 days ago, closed 5 days
     *   ago; the command; then the same rows again and the manual purge.
     * @output Gone: reviewed and the attack closed 40 days ago; kept: confirmed and closed 5 days ago.
     */
    public function test_the_purge_keeps_attacks(): void
    {
        CoreSecuritySetting::current()->update(['retention_days' => 30]);
        $old = now()->subDays(40);
        $make = fn () => [
            'reviewed' => $this->event(['status' => 'reviewed', 'last_seen_at' => $old]),
            'confirmed' => $this->event(['status' => 'confirmed_attack', 'last_seen_at' => $old]),
            'closed_long_ago' => $this->event(['status' => 'attack_closed', 'last_seen_at' => $old, 'reviewed_at' => $old]),
            'closed_lately' => $this->event(['status' => 'attack_closed', 'last_seen_at' => $old, 'reviewed_at' => now()->subDays(5)]),
        ];
        $check = function (array $rows) {
            $this->assertNull($rows['reviewed']->fresh());
            $this->assertNull($rows['closed_long_ago']->fresh());
            $this->assertNotNull($rows['confirmed']->fresh());
            $this->assertNotNull($rows['closed_lately']->fresh());
        };

        $rows = $make();
        Artisan::call('security:purge-events');
        $check($rows);

        CoreSecurityEvent::query()->delete();
        $rows = $make();
        $this->signIn($this->userWith(self::ALL));
        $this->deleteJson('/api/core/security_events/purge')->assertOk()->assertJsonPath('data.deleted', 2);
        $check($rows);
    }

    /**
     * @description SE-01: a shorter retention needs the delete permission and the password and the
     *   impact tells beforehand what it deletes; a longer one needs neither.
     * @input Retention 90; events 20 / 50 days old and an old confirmed attack. Account without
     *   delete: GET impact 30, PUT 30, PUT 180; account with delete: PUT 30, confirm, PUT 30.
     * @output impact {deleted_count 1, kept_attacks 1}; 403 RETENTION_NEEDS_DELETE; 200; 403
     *   PASSWORD_CONFIRMATION_REQUIRED; 200 30.
     */
    public function test_a_shorter_retention_needs_delete_and_the_password(): void
    {
        CoreSecuritySetting::current()->update(['retention_days' => 90]);
        $this->event(['last_seen_at' => now()->subDays(20)]);
        $this->event(['last_seen_at' => now()->subDays(50)]);
        $this->event(['status' => 'confirmed_attack', 'last_seen_at' => now()->subDays(50)]);

        $this->signIn($this->userWith(['core-security-view', 'core-security-update']));
        $this->getJson('/api/core/security_settings/impact?retention_days=30')->assertOk()
            ->assertJsonPath('data.deleted_count', 1)->assertJsonPath('data.kept_attacks', 1);
        $this->putJson('/api/core/security_settings', ['retention_days' => 30])
            ->assertForbidden()->assertJsonPath('error_code', 'RETENTION_NEEDS_DELETE');
        $this->putJson('/api/core/security_settings', ['retention_days' => 180])->assertOk();
        $this->assertCoreLog('security_retention_denied', 'from 90 to 30');

        $this->signIn($this->userWith(self::ALL));
        $this->putJson('/api/core/security_settings', ['retention_days' => 30])
            ->assertForbidden()->assertJsonPath('error_code', 'PASSWORD_CONFIRMATION_REQUIRED');
        $this->confirmPassword('security-retention');
        $this->putJson('/api/core/security_settings', ['retention_days' => 30])->assertOk()->assertJsonPath('data.retention_days', 30);
    }

    /**
     * @description SE-03: a critical event e-mails the accounts that switched it on and may see the
     *   monitoring - once per type and hour; not blocked accounts, not without the permission.
     * @input Accounts: on + view, on + no view, off + view, on + view but blocked, sysadmin on. Two
     *   critical events of one type, one of another type, one warning.
     * @output SecurityAlertMail to the first account and the sysadmin, twice each (two types), to nobody else.
     */
    public function test_critical_events_e_mail_the_accounts_that_want_it(): void
    {
        Mail::fake();
        $watcher = $this->userWith(['core-security-view'], ['notify_security_alerts' => true]);
        $this->userWith(['core-logs-view'], ['notify_security_alerts' => true]);
        $this->userWith(['core-security-view'], ['notify_security_alerts' => false]);
        $this->userWith(['core-security-view'], ['notify_security_alerts' => true, 'is_blocked' => true]);
        $sysadmin = $this->sysadmin(['notify_security_alerts' => true]);

        CoreSecurityEvent::record('login_brute_force_suspected', 'critical', '192.0.2.1', ['route' => 'api/login']);
        CoreSecurityEvent::record('login_brute_force_suspected', 'critical', '192.0.2.2', ['route' => 'api/login']);
        CoreSecurityEvent::record('refresh_token_reuse', 'critical', '192.0.2.3', ['route' => 'api/refresh']);
        CoreSecurityEvent::record('login_failed', 'warning', '192.0.2.4', ['route' => 'api/login']);

        Mail::assertQueued(SecurityAlertMail::class, 4);
        foreach ([$watcher, $sysadmin] as $user) {
            Mail::assertQueued(SecurityAlertMail::class, fn ($mail) => $mail->hasTo($user->user_email) && $mail->event->event_type === 'refresh_token_reuse');
            Mail::assertQueued(SecurityAlertMail::class, fn ($mail) => $mail->hasTo($user->user_email) && $mail->event->ip_address === '192.0.2.1');
        }
    }

    /**
     * @description SE-03: the e-mails are the account's own choice - it switches them itself, an
     *   administrator cannot; a new account has them off.
     * @input Own PUT {notify_security_alerts: true}; sysadmin PUT the same on another account; new account.
     * @output 200 true; 403 OWN_CHOICE_ONLY; false.
     */
    public function test_the_alerts_are_the_own_choice(): void
    {
        $me = $this->signIn($this->userWith(['core-security-view']));
        $this->putJson("/api/core/users/{$me->id}", ['notify_security_alerts' => true])->assertOk()->assertJsonPath('data.notify_security_alerts', true);

        $other = $this->userWith(['core-security-view']);
        $this->signIn($this->sysadmin());
        $this->putJson("/api/core/users/{$other->id}", ['notify_security_alerts' => true])
            ->assertForbidden()->assertJsonPath('error_code', 'OWN_CHOICE_ONLY');
        $this->assertFalse((bool) $other->fresh()->notify_security_alerts);

        Mail::fake();
        $this->postJson('/api/core/users', ['user_email' => 'new@example.com', 'full_name' => 'N', 'role_id' => $this->role('plain')->id, 'notify_security_alerts' => true])->assertCreated();
        $this->assertFalse((bool) User::where('user_email', 'new@example.com')->value('notify_security_alerts'));
    }

    /**
     * @description SE-05: informative events need no triage - the list preset "new" (= the agenda
     *   reminder) leaves them out.
     * @input New warning, new info, reviewed warning; GET ?preset=new.
     * @output Only the new warning.
     */
    public function test_informative_events_need_no_triage(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $warning = $this->event();
        $this->event(['severity' => 'info', 'event_type' => 'csp_violation']);
        $this->event(['status' => 'reviewed']);

        $ids = array_column($this->getJson('/api/core/security_events?preset=new')->assertOk()->json('data'), 'id');
        $this->assertSame([$warning->id], $ids);
        $this->assertSame(1, CoreSecurityEvent::query()->awaitingTriage()->count());
    }

    /**
     * @description The triage can evaluate the other new events of the same type from the same IP;
     *   the detail says how many there are and names the account of the event.
     * @input 3 new scan_probe events from one IP, one from another IP, one reviewed; GET the first;
     *   PUT {status: false_positive, apply_to_similar: true}.
     * @output meta.similar_new_count 2; meta.applied_to_similar 2; the other IP and the reviewed one
     *   unchanged; closing a confirmed attack with apply_to_similar closes no new event (0).
     */
    public function test_similar_events_are_evaluated_together(): void
    {
        $me = $this->signIn($this->userWith(self::ALL));
        $account = $this->user(['full_name' => 'Eva']);
        $first = $this->event(['event_type' => 'scan_probe', 'ip_address' => '203.0.113.7', 'user_id' => $account->id]);
        $this->event(['event_type' => 'scan_probe', 'ip_address' => '203.0.113.7']);
        $this->event(['event_type' => 'scan_probe', 'ip_address' => '203.0.113.7']);
        $elsewhere = $this->event(['event_type' => 'scan_probe', 'ip_address' => '198.51.100.1']);
        $done = $this->event(['event_type' => 'scan_probe', 'ip_address' => '203.0.113.7', 'status' => 'reviewed']);

        $this->getJson("/api/core/security_events/{$first->id}")->assertOk()
            ->assertJsonPath('meta.similar_new_count', 2)->assertJsonPath('data.user.full_name', 'Eva');
        $this->putJson("/api/core/security_events/{$first->id}", ['status' => 'false_positive', 'apply_to_similar' => true])
            ->assertOk()->assertJsonPath('meta.applied_to_similar', 2);

        $this->assertSame(3, CoreSecurityEvent::where('status', 'false_positive')->where('reviewed_by', $me->id)->count());
        $this->assertSame('new', $elsewhere->fresh()->status);
        $this->assertSame('reviewed', $done->fresh()->status);
        $this->assertCoreLog('security_event_triaged', '2 other new event(s)');

        // A new event cannot be closed without being confirmed - not even as a "similar" one.
        $attack = $this->event(['event_type' => 'scan_probe', 'ip_address' => '198.51.100.1', 'status' => 'confirmed_attack']);
        $this->putJson("/api/core/security_events/{$attack->id}", ['status' => 'attack_closed', 'apply_to_similar' => true])
            ->assertOk()->assertJsonPath('meta.applied_to_similar', 0);
        $this->assertSame('new', $elsewhere->fresh()->status);
    }

    /**
     * @description SE-07: an evaluated event that goes on in its window is new again; a confirmed
     *   attack keeps its state.
     * @input record() twice per fingerprint, the row evaluated in between (false positive / confirmed).
     * @output new (occurrences 2); confirmed_attack (occurrences 2).
     */
    public function test_an_event_that_goes_on_is_new_again(): void
    {
        CoreSecurityEvent::record('login_failed', 'warning', '192.0.2.9', ['route' => 'api/login']);
        CoreSecurityEvent::where('ip_address', '192.0.2.9')->update(['status' => 'false_positive']);
        CoreSecurityEvent::record('login_failed', 'warning', '192.0.2.9', ['route' => 'api/login']);
        $row = CoreSecurityEvent::where('ip_address', '192.0.2.9')->sole();
        $this->assertSame('new', $row->status);
        $this->assertSame(2, $row->occurrences);

        CoreSecurityEvent::record('scan_probe', 'warning', '192.0.2.10', ['route' => 'x']);
        CoreSecurityEvent::where('ip_address', '192.0.2.10')->update(['status' => 'confirmed_attack']);
        CoreSecurityEvent::record('scan_probe', 'warning', '192.0.2.10', ['route' => 'y']);
        $attack = CoreSecurityEvent::where('ip_address', '192.0.2.10')->sole();
        $this->assertSame('confirmed_attack', $attack->status);
        $this->assertSame(2, $attack->occurrences);
    }

    /**
     * @description SE-08: at most 100 rows a page, the chart of 1 - 90 days; a date without a time
     *   in `date_to` is the whole day.
     * @input GET ?per_page=100000; GET stats ?days=100000 and ?days=-5; an event today at 20:14,
     *   GET ?date_from=today&date_to=today.
     * @output meta.per_page 100; 200 both (clamped, no error); the event is listed.
     */
    public function test_the_limits_of_the_list(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $event = $this->event(['last_seen_at' => now()->setTime(20, 14)]);
        $today = now()->toDateString();
        $this->assertSame([$event->id], array_column($this->getJson("/api/core/security_events?date_from={$today}&date_to={$today}")->json('data'), 'id'));

        $this->getJson('/api/core/security_events?per_page=100000')->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->getJson('/api/core/security_events/stats?days=100000')->assertOk();
        $this->getJson('/api/core/security_events/stats?days=-5')->assertOk()->assertJsonCount(1, 'data');
    }
}
