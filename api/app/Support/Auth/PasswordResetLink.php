<?php

/**
 * @file PasswordResetLink.php
 * @path app/Support/Auth/PasswordResetLink.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Issues a one-time password reset link of an admin account and sends it to the
 *   account's own e-mail - shared by the "forgotten password" form (PasswordResetController) and
 *   the administrator's "send a link to a new password" (UserController::sendPasswordReset(),
 *   accounts audit AC-06: nobody sets another account's password, the owner always chooses it).
 *   Only the newest link of an account is valid; the database keeps only the SHA-256 hash.
 * @dependencies PasswordResetToken, PasswordResetRequested (queued e-mail), config app.frontend_url.
 */

namespace App\Support\Auth;

use App\Mail\Auth\PasswordResetRequested;
use App\Models\PasswordResetToken;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

final class PasswordResetLink
{
    /** Validity of a link the account asked for itself (minutes). */
    public const SELF_SERVICE_TTL_MINUTES = 15;

    /** Validity of a link an administrator sent (minutes) - the owner may read the e-mail later. */
    public const ADMINISTRATOR_TTL_MINUTES = 24 * 60;

    /**
     * @description Creates the token (earlier unused links of the account stop working) and queues
     *   the e-mail with the link to the account's own address.
     * @param User $user Account whose password is to be reset.
     * @param bool $sentByAdministrator True when an administrator sent it (other text, longer validity).
     * @return void
     */
    public static function send(User $user, bool $sentByAdministrator = false): void
    {
        $ttl = $sentByAdministrator ? self::ADMINISTRATOR_TTL_MINUTES : self::SELF_SERVICE_TTL_MINUTES;

        PasswordResetToken::where('user_id', $user->id)->delete();

        $rawToken = Str::random(64);
        PasswordResetToken::create([
            'user_id'    => $user->id,
            'token_hash' => hash('sha256', $rawToken),
            'expires_at' => now()->addMinutes($ttl),
        ]);

        // The frontend route is a public page next to the login: 'auth/login' -> 'auth/reset-password'
        // (app.routes.ts, outside AdminRoutingModule / AuthGuard).
        $resetUrl = rtrim((string) config('app.frontend_url'), '/') . "/auth/reset-password?token={$rawToken}";

        Mail::to($user->user_email)->queue(new PasswordResetRequested($user, $resetUrl, $ttl, $sentByAdministrator));
    }
}
