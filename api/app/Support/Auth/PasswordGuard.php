<?php

/**
 * @file PasswordGuard.php
 * @path app/Support/Auth/PasswordGuard.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Checks the own password of a signed-in account with ONE failure counter for every
 *   place that asks for it (step-up confirmation, own password change, maintenance switches of the
 *   applications): after MAX_FAILURES wrong passwords the account may not try again for
 *   FAILURE_DECAY_SECONDS (429). Every wrong password is a security event - a stolen session
 *   trying to learn the password (security audit 2026-11-30, A-01: the password change and the
 *   maintenance switches had no limit, so the password could be guessed past the limit of
 *   /confirm-password).
 * @usage
 *   if ($locked = PasswordGuard::lockout($user)) {
 *       return $locked;
 *   }
 *   if (!PasswordGuard::verify($request, $user, $password, 'web-maintenance')) {
 *       return response()->json(['message' => 'Invalid confirmation password.'], 403);
 *   }
 * @dependencies RateLimiter (cache), Hash, CoreSecurityEvent.
 */

namespace App\Support\Auth;

use App\Models\Core\CoreSecurityEvent;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

final class PasswordGuard
{
    /** Wrong passwords allowed per account before every password check is locked. */
    public const MAX_FAILURES = 5;

    /** Lock window after MAX_FAILURES wrong passwords (seconds). */
    public const FAILURE_DECAY_SECONDS = 900;

    /** Error code of the 429 answer (the frontend shows a translated text). */
    public const LOCKED_ERROR_CODE = 'PASSWORD_ATTEMPTS_EXCEEDED';

    /**
     * @description Answer for an account whose password checks are locked, or null.
     * @param User $user Signed-in account.
     * @return JsonResponse|null 429 with `retry_after`, or null when the account may try.
     */
    public static function lockout(User $user): ?JsonResponse
    {
        $key = self::key($user);
        if (!RateLimiter::tooManyAttempts($key, self::MAX_FAILURES)) {
            return null;
        }

        $retry = RateLimiter::availableIn($key);

        return response()->json([
            'message'     => 'Too many wrong passwords. Please try again later.',
            'error_code'  => self::LOCKED_ERROR_CODE,
            'retry_after' => $retry,
        ], 429, ['Retry-After' => (string) $retry]);
    }

    /**
     * @description Checks the password of the account. A wrong one counts towards the lock and is
     *   recorded as the security event `password_confirmation_failed`; a correct one clears the count.
     * @param Request $request Current request (IP, route of the event).
     * @param User $user Signed-in account.
     * @param mixed $password Typed password (anything but a string is wrong).
     * @param string $scope Where the password was asked for (context of the event).
     * @return bool Whether the password is correct.
     */
    public static function verify(Request $request, User $user, mixed $password, string $scope): bool
    {
        $correct = is_string($password) && $password !== ''
            && !empty($user->user_password_hash)
            && Hash::check($password, $user->user_password_hash);

        if ($correct) {
            RateLimiter::clear(self::key($user));

            return true;
        }

        RateLimiter::hit(self::key($user), self::FAILURE_DECAY_SECONDS);
        CoreSecurityEvent::record(
            'password_confirmation_failed',
            'warning',
            $request->ip(),
            CoreSecurityEvent::contextFromRequest($request, ['user_id' => $user->id, 'scope' => $scope])
        );

        return false;
    }

    /**
     * @description Failure counter of the account (the same key /confirm-password always used, so
     *   a lock from before the update keeps counting).
     */
    private static function key(User $user): string
    {
        return "password-confirmation-failed:{$user->id}";
    }
}
