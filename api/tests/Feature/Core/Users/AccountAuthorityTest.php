<?php

/**
 * @file AccountAuthorityTest.php
 * @path api/tests/Feature/Core/Users/AccountAuthorityTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the accounts audit 2026-11-29 (AC-01 - AC-11, AC-15): an account
 *   with more permissions is read-only for a manager (change, 2FA, delete, restore, photo, links),
 *   deleting for good only from the trash, 2FA of another account off only by a sysadmin (with an
 *   e-mail to the owner), a link to a new password instead of setting it, the link limit, the list
 *   (page size, status filter, fields of the resource), kept `granted_by` and an e-mail of an
 *   account in the trash.
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers).
 */

namespace Tests\Feature\Core\Users;

use App\Mail\Auth\AccountActivationMail;
use App\Mail\Auth\PasswordResetRequested;
use App\Mail\Auth\TwoFactorDisabledNotification;
use App\Models\AccountActivationToken;
use App\Models\PasswordResetToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AccountAuthorityTest extends TestCase
{
    /** Permissions of the account manager (no sysadmin). */
    private const MANAGER = ['view-core', 'core-administrators-view', 'core-administrators-create', 'core-administrators-update', 'core-administrators-delete'];

    /**
     * @description A signed-in manager and a superior (all the manager's permissions plus one more).
     * @return array{0: User, 1: User} [manager, superior]
     */
    private function managerAndSuperior(array $superiorAttributes = []): array
    {
        $superior = $this->userWith(array_merge(self::MANAGER, ['core-logs-view']), $superiorAttributes);
        $manager = $this->signIn($this->userWith(self::MANAGER));

        return [$manager, $superior];
    }

    /**
     * @description AC-01: every way of changing a superior is refused, and nothing changes.
     * @input Manager: PUT role (demotion) / name, DELETE, DELETE ?force_delete, POST resend-activation,
     *   POST send-password-reset, DELETE avatar on an account with core-logs-view more.
     * @output 403 ACCOUNT_ABOVE_YOU each time; role, name and the account unchanged; update_denied /
     *   delete_denied logs.
     */
    public function test_a_superior_is_read_only_for_a_manager(): void
    {
        Mail::fake();
        [$manager, $superior] = $this->managerAndSuperior();
        $roleBefore = $superior->roles()->first()->id;

        $requests = [
            fn () => $this->putJson("/api/core/users/{$superior->id}", ['role_id' => $manager->roles()->first()->id]),
            fn () => $this->putJson("/api/core/users/{$superior->id}", ['full_name' => 'Renamed']),
            fn () => $this->deleteJson("/api/core/users/{$superior->id}"),
            fn () => $this->deleteJson("/api/core/users/{$superior->id}?force_delete=true"),
            fn () => $this->postJson("/api/core/users/{$superior->id}/send-password-reset"),
            fn () => $this->deleteJson("/api/core/users/{$superior->id}/avatar"),
        ];
        foreach ($requests as $request) {
            $request()->assertForbidden()->assertJsonPath('error_code', 'ACCOUNT_ABOVE_YOU');
        }

        $fresh = User::withTrashed()->find($superior->id);
        $this->assertNotNull($fresh);
        $this->assertFalse($fresh->trashed());
        $this->assertSame($roleBefore, $fresh->roles()->first()->id);
        $this->assertSame($superior->full_name, $fresh->full_name);
        $this->assertCoreLog('update_denied', 'permissions the actor does not have');
        $this->assertCoreLog('delete_denied', $superior->user_email);
        Mail::assertNothingQueued();
    }

    /**
     * @description AC-01: an account with the same or fewer permissions is managed as before; a
     *   sysadmin manages the superior too.
     * @input Manager renames an account with view-core only; sysadmin renames the superior.
     * @output 200 both, can_manage true in the answers.
     */
    public function test_equal_or_lower_accounts_and_sysadmin_stay_allowed(): void
    {
        [, $superior] = $this->managerAndSuperior();
        $lower = $this->userWith(['view-core']);

        $this->putJson("/api/core/users/{$lower->id}", ['full_name' => 'Lower'])->assertOk()->assertJsonPath('data.can_manage', true);

        $this->signIn($this->sysadmin());
        $this->putJson("/api/core/users/{$superior->id}", ['full_name' => 'Boss'])->assertOk()->assertJsonPath('data.can_manage', true);
    }

    /**
     * @description AC-01: a superior in the trash is not restored by a manager; emptying the trash
     *   keeps it (and says how many were kept).
     * @input Sysadmin deletes the superior and a lower account; manager POSTs restore, then DELETE force-delete-all.
     * @output 403 ACCOUNT_ABOVE_YOU; 200 {data: {deleted_count: 1, skipped_count: 1}}; the superior still in the trash.
     */
    public function test_restore_and_emptying_the_trash_respect_the_superior(): void
    {
        $superior = $this->userWith(array_merge(self::MANAGER, ['core-logs-view']));
        $lower = $this->userWith(['view-core']);
        $superior->delete();
        $lower->delete();
        $this->signIn($this->userWith(array_merge(self::MANAGER, ['view-deleted'])));

        $this->postJson("/api/core/users/{$superior->id}/restore")->assertForbidden()->assertJsonPath('error_code', 'ACCOUNT_ABOVE_YOU');
        $this->deleteJson('/api/core/users/force-delete-all')->assertOk()
            ->assertJsonPath('data.deleted_count', 1)->assertJsonPath('data.skipped_count', 1);

        $this->assertSoftDeleted($superior);
        $this->assertNull(User::withTrashed()->find($lower->id));
    }

    /**
     * @description AC-03: 2FA of another account is switched off only by a sysadmin, and the owner
     *   is told by e-mail; switching it ON stays possible for a manager.
     * @input Manager PUT {enable_2fa:false} on an equal account with 2FA on; manager turns it on for
     *   another one; sysadmin PUT {enable_2fa:false}.
     * @output 403 TWO_FA_OFF_SYSADMIN_ONLY (2FA still on); 200 on; 200 off + TwoFactorDisabledNotification.
     */
    public function test_two_factor_of_another_account_is_switched_off_only_by_a_sysadmin(): void
    {
        Mail::fake();
        $this->signIn($this->userWith(self::MANAGER));
        $target = $this->userWith(['view-core'], ['enable_2fa' => true]);
        $other = $this->userWith(['view-core']);

        $this->putJson("/api/core/users/{$target->id}", ['enable_2fa' => false])
            ->assertForbidden()->assertJsonPath('error_code', 'TWO_FA_OFF_SYSADMIN_ONLY');
        $this->assertTrue($target->fresh()->enable_2fa);
        $this->putJson("/api/core/users/{$other->id}", ['enable_2fa' => true])->assertOk()->assertJsonPath('data.enable_2fa', true);
        Mail::assertNothingSent();

        $this->signIn($this->sysadmin());
        $this->putJson("/api/core/users/{$target->id}", ['enable_2fa' => false])->assertOk();
        $this->assertFalse($target->fresh()->enable_2fa);
        Mail::assertSent(TwoFactorDisabledNotification::class, fn ($mail) => $mail->hasTo($target->user_email));
        $this->assertCoreLog('two_factor_disabled', $target->user_email);
    }

    /**
     * @description AC-06: the administrator sends a link to a new password - the password does not
     *   change, the owner gets the administrator's e-mail with a 24 h link; a pending or blocked
     *   account gets none.
     * @input Manager POST send-password-reset for an active account, a pending one and a blocked one.
     * @output 200 + queued PasswordResetRequested (sentByAdministrator, 1440 min), one token valid ~24 h,
     *   password hash unchanged; 422 ACCOUNT_NOT_ACTIVATED; 422 ACCOUNT_BLOCKED.
     */
    public function test_a_link_to_a_new_password_instead_of_setting_it(): void
    {
        Mail::fake();
        $this->signIn($this->userWith(self::MANAGER));
        $target = $this->userWith(['view-core']);
        $hash = $target->user_password_hash;

        $this->postJson("/api/core/users/{$target->id}/send-password-reset")->assertOk();
        Mail::assertQueued(PasswordResetRequested::class, fn ($mail) => $mail->hasTo($target->user_email)
            && $mail->sentByAdministrator && $mail->expiresInMinutes === 1440);
        $token = PasswordResetToken::where('user_id', $target->id)->sole();
        $this->assertTrue($token->expires_at->between(now()->addHours(23), now()->addHours(25)));
        $this->assertSame($hash, $target->fresh()->user_password_hash);
        $this->assertCoreLog('password_link_sent', $target->user_email);

        $pending = $this->userWith(['view-core'], ['activated_at' => null, 'user_password_hash' => null]);
        $this->postJson("/api/core/users/{$pending->id}/send-password-reset")
            ->assertStatus(422)->assertJsonPath('error_code', 'ACCOUNT_NOT_ACTIVATED');
        $blocked = $this->userWith(['view-core'], ['is_blocked' => true]);
        $this->postJson("/api/core/users/{$blocked->id}/send-password-reset")
            ->assertStatus(422)->assertJsonPath('error_code', 'ACCOUNT_BLOCKED');
    }

    /**
     * @description AC-05: at most 3 activation e-mails and 3 password links per account and hour.
     * @input Manager: 4× resend-activation for a pending account, 4× send-password-reset for an active one.
     * @output 200 ×3, 429 TOO_MANY_LINKS; 3 activation e-mails; same for the links.
     */
    public function test_links_are_limited_per_account(): void
    {
        Mail::fake();
        $this->signIn($this->userWith(self::MANAGER));
        $pending = $this->userWith(['view-core'], ['activated_at' => null, 'user_password_hash' => null]);
        $active = $this->userWith(['view-core']);

        foreach ([["/api/core/users/{$pending->id}/resend-activation"], ["/api/core/users/{$active->id}/send-password-reset"]] as [$url]) {
            for ($i = 0; $i < 3; $i++) {
                $this->postJson($url)->assertOk();
            }
            $this->postJson($url)->assertStatus(429)->assertJsonPath('error_code', 'TOO_MANY_LINKS');
        }
        Mail::assertSent(AccountActivationMail::class, 3);
        Mail::assertQueued(PasswordResetRequested::class, 3);
    }

    /**
     * @description AC-07 + resource: a page has at most 100 rows; the status filter; every row
     *   tells its status, the expiry of a pending activation link and whether the viewer may manage it.
     * @input Manager lists ?per_page=100000; ?status=pending / blocked / active; a superior in the list.
     * @output meta.per_page 100; one pending (with activation_expires_at), one blocked; can_manage of
     *   the superior false, of the manager's own row true; no dpp_hours_spent.
     */
    public function test_the_list_pages_filters_and_tells_the_status(): void
    {
        [$manager, $superior] = $this->managerAndSuperior();
        $pending = $this->userWith(['view-core'], ['activated_at' => null, 'user_password_hash' => null]);
        AccountActivationToken::issueFor($pending);
        $blocked = $this->userWith(['view-core'], ['is_blocked' => true]);

        $this->getJson('/api/core/users?per_page=100000')->assertOk()->assertJsonPath('meta.per_page', 100);

        $rows = $this->getJson('/api/core/users?status=pending')->assertOk()->json('data');
        $this->assertSame([$pending->id], array_column($rows, 'id'));
        $this->assertSame('pending', $rows[0]['status']);
        $this->assertNotNull($rows[0]['activation_expires_at']);
        $this->assertSame([$blocked->id], array_column($this->getJson('/api/core/users?status=blocked')->json('data'), 'id'));

        $active = collect($this->getJson('/api/core/users?status=active&per_page=50')->json('data'))->keyBy('id');
        $this->assertFalse($active[$superior->id]['can_manage']);
        $this->assertTrue($active[$manager->id]['can_manage']);
        $this->assertSame('active', $active[$manager->id]['status']);
        $this->assertArrayNotHasKey('dpp_hours_spent', $active[$manager->id]);
    }

    /**
     * @description AC-10: a kept extra permission keeps who granted it; only a new one records the editor.
     * @input Sysadmin grants core-logs-view; a manager who has core-logs-view and core-security-view
     *   adds core-security-view.
     * @output granted_by of core-logs-view = sysadmin, of core-security-view = manager.
     */
    public function test_a_kept_extra_permission_keeps_who_granted_it(): void
    {
        $sysadmin = $this->signIn($this->sysadmin());
        $target = $this->userWith(['view-core']);
        $logs = $this->permission('core-logs-view')->id;
        $security = $this->permission('core-security-view')->id;
        $this->putJson("/api/core/users/{$target->id}", ['permission_ids' => [$logs]])->assertOk();

        $manager = $this->signIn($this->userWith(array_merge(self::MANAGER, ['core-logs-view', 'core-security-view'])));
        $this->putJson("/api/core/users/{$target->id}", ['permission_ids' => [$logs, $security]])->assertOk();

        $grantedBy = DB::table('user_permissions')->where('user_id', $target->id)->pluck('granted_by', 'permission_id');
        $this->assertSame((int) $sysadmin->id, (int) $grantedBy[$logs]);
        $this->assertSame((int) $manager->id, (int) $grantedBy[$security]);
    }

    /**
     * @description AC-15 + AC-09: an e-mail of an account in the trash is refused with its own
     *   message (create and change); the internal note has at most 2 000 characters.
     * @input Sysadmin: account deleted to the trash; POST with its e-mail (other case); PUT another
     *   account to it; PUT internal_note of 2 001 characters.
     * @output 422 EMAIL_IN_TRASH (errors.user_email) ×2; 422 errors.internal_note.
     */
    public function test_an_email_in_the_trash_and_the_note_limit(): void
    {
        Mail::fake();
        $this->signIn($this->sysadmin());
        $trashed = $this->userWith(['view-core'], ['user_email' => 'gone@example.com']);
        $trashed->delete();
        $other = $this->userWith(['view-core']);

        $this->postJson('/api/core/users', ['user_email' => 'Gone@Example.com', 'full_name' => 'G', 'role_id' => $this->role('plain')->id])
            ->assertStatus(422)->assertJsonPath('error_code', 'EMAIL_IN_TRASH')->assertJsonValidationErrors('user_email');
        $this->putJson("/api/core/users/{$other->id}", ['user_email' => 'gone@example.com'])
            ->assertStatus(422)->assertJsonPath('error_code', 'EMAIL_IN_TRASH');

        $this->putJson("/api/core/users/{$other->id}", ['internal_note' => str_repeat('a', 2001)])
            ->assertStatus(422)->assertJsonValidationErrors('internal_note');
    }
}
