<?php

/**
 * @file PasswordGuardTest.php
 * @path api/tests/Feature/Core/Auth/PasswordGuardTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of App\Support\Auth\PasswordGuard (security audit 2026-11-30, A-01):
 *   the own password change counts wrong current passwords like the step-up confirmation, the
 *   counter is shared between them, and the lock answers 429 with its error code. The maintenance
 *   switches of the applications are tested in their own suites (module independence).
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers, array cache).
 */

namespace Tests\Feature\Core\Auth;

use App\Support\Auth\PasswordGuard;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * @description Shared lock of the own-password checks.
 */
class PasswordGuardTest extends TestCase
{
    /** @description Valid new password of the change requests. */
    private const NEW_PASSWORD = 'NewSecret1!x';

    /**
     * @description Sends a change of the own password with the given current password.
     * @param int $userId Own account.
     * @param string $current Typed current password.
     * @return \Illuminate\Testing\TestResponse
     */
    private function change(int $userId, string $current)
    {
        return $this->putJson("/api/core/users/{$userId}/change-password", [
            'old_password'              => $current,
            'new_password'              => self::NEW_PASSWORD,
            'new_password_confirmation' => self::NEW_PASSWORD,
        ]);
    }

    /**
     * @description A wrong current password is a security event; after 5 of them the change is
     *   locked - even the right password is refused - and the password stays unchanged.
     * @input Account without any permission: 5× wrong current password; then the right one.
     * @output 403 ×5 + event password_confirmation_failed (scope password-change); 429
     *   PASSWORD_ATTEMPTS_EXCEEDED with retry_after and Retry-After; old password still valid.
     */
    public function test_wrong_current_passwords_lock_the_password_change(): void
    {
        $user = $this->signIn($this->user());

        foreach (range(1, PasswordGuard::MAX_FAILURES) as $i) {
            $this->change($user->id, "wrong{$i}")->assertStatus(403);
        }
        $this->assertSecurityEvent('password_confirmation_failed', 'warning');

        $this->change($user->id, $this->defaultPassword)
            ->assertStatus(429)
            ->assertJsonPath('error_code', PasswordGuard::LOCKED_ERROR_CODE)
            ->assertJsonPath('retry_after', fn ($v) => $v > 0)
            ->assertHeader('Retry-After');
        $this->assertTrue(Hash::check($this->defaultPassword, $user->fresh()->user_password_hash));
    }

    /**
     * @description One counter for every own-password check: wrong passwords of the step-up
     *   confirmation lock the password change and the other way round; a correct password resets
     *   it, so legitimate use in a row is never blocked.
     * @input 3 wrong confirmations + 2 wrong changes; right change; (new account) 4 wrong changes,
     *   right change, 4 wrong confirmations, right confirmation.
     * @output 429 on the right change; 200, 200 / 204 (the counter was reset by the successes).
     */
    public function test_counter_is_shared_with_the_step_up_confirmation(): void
    {
        $user = $this->signIn($this->user());
        foreach (range(1, 3) as $i) {
            $this->postJson('/api/confirm-password', ['password' => "bad{$i}", 'scope' => 'user:new'])->assertStatus(403);
        }
        foreach (range(1, 2) as $i) {
            $this->change($user->id, "wrong{$i}")->assertStatus(403);
        }
        $this->change($user->id, $this->defaultPassword)->assertStatus(429);

        $other = $this->signIn($this->user());
        foreach (range(1, 4) as $i) {
            $this->change($other->id, "wrong{$i}")->assertStatus(403);
        }
        $this->change($other->id, $this->defaultPassword)->assertOk();
        $this->signIn($other->fresh()); // the signed-in model of the test keeps its old hash
        foreach (range(1, 4) as $i) {
            $this->postJson('/api/confirm-password', ['password' => "bad{$i}", 'scope' => 'user:new'])->assertStatus(403);
        }
        $this->postJson('/api/confirm-password', ['password' => self::NEW_PASSWORD, 'scope' => 'user:new'])->assertNoContent();
    }

    /**
     * @description The lock is per account: another account is not affected.
     * @input Account A locked by 5 wrong changes; account B changes its password.
     * @output A 429; B 200.
     */
    public function test_lock_is_per_account(): void
    {
        $a = $this->signIn($this->user());
        foreach (range(1, PasswordGuard::MAX_FAILURES) as $i) {
            $this->change($a->id, "wrong{$i}");
        }
        $this->change($a->id, $this->defaultPassword)->assertStatus(429);

        $b = $this->signIn($this->user());
        $this->change($b->id, $this->defaultPassword)->assertOk();
    }
}
