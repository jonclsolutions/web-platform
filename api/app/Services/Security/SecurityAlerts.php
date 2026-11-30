<?php

/**
 * @file SecurityAlerts.php
 * @path app/Services/Security/SecurityAlerts.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail alerts of critical security events (security monitoring audit SE-03,
 *   2026-11-29): brute-force logins, a reused refresh token (a stolen session), a path traversal,
 *   exhausted 2FA codes … The accounts that switched it on in My account (`notify_security_alerts`,
 *   off by default) and may see the monitoring (`core-security-view`, a sysadmin always) get one
 *   e-mail per event type and hour - an attack of thousands of requests sends one, the monitoring
 *   has the rest. Blocked, not activated and deleted accounts and e-mails the access policy no
 *   longer allows get none.
 * @note Never breaks the request that recorded the event: every failure is only logged.
 * @dependencies CoreSecurityEvent (the row of the fingerprint), User, CoreEmailAccessRule,
 *   SecurityAlertMail (queued), Cache (the hourly lock of an event type).
 */

namespace App\Services\Security;

use App\Mail\Core\SecurityAlertMail;
use App\Models\Core\CoreEmailAccessRule;
use App\Models\Core\CoreSecurityEvent;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

final class SecurityAlerts
{
    /** One e-mail per event type within this window (seconds). */
    public const WINDOW_SECONDS = 3600;

    /** Permission that lets an account see the monitoring (and so get its alerts). */
    private const VIEW_PERMISSION = 'core-security-view';

    /**
     * @description Sends the alert of a critical event unless one of the same type went out within
     *   the window.
     * @param string $eventType Type of the event.
     * @param string $fingerprint Fingerprint of its row (CoreSecurityEvent::record()).
     * @return void
     */
    public static function critical(string $eventType, string $fingerprint): void
    {
        try {
            // Atomic: only the first critical event of a type in the window passes.
            if (!Cache::add("security-alert:{$eventType}", now()->timestamp, self::WINDOW_SECONDS)) {
                return;
            }

            $event = CoreSecurityEvent::where('fingerprint', $fingerprint)->first();
            if (!$event) {
                return;
            }

            foreach (self::recipients() as $user) {
                Mail::to($user->user_email)->queue(new SecurityAlertMail($event, intdiv(self::WINDOW_SECONDS, 60)));
            }
        } catch (\Throwable $e) {
            Log::warning("Security alert of {$eventType} was not sent: " . $e->getMessage());
        }
    }

    /**
     * @description Accounts that get the alerts: switched on, active, allowed by the e-mail policy,
     *   with the monitoring permission (a sysadmin has every permission).
     * @return Collection<int, User>
     */
    public static function recipients(): Collection
    {
        $allowed = CoreEmailAccessRule::policyChecker();

        return User::query()
            ->where('notify_security_alerts', true)
            ->where('is_blocked', false)
            ->whereNotNull('activated_at')
            ->with(['roles.permissions', 'explicitPermissions'])
            ->get()
            ->filter(fn (User $user) => $allowed((string) $user->user_email)
                && ($user->roles->contains('role_name', 'sysadmin') || in_array(self::VIEW_PERMISSION, $user->permissions, true)))
            ->values();
    }
}
