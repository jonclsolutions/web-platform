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
 * @note Repeated attack attempts (issue #84, patch 2): when one IP tries to inject attack code
 *   PROBING_REPEATS times within an event window (`injection_attempt`), the accounts that switched
 *   on `notify_security_probing` (own choice, off by default) and may see the monitoring get one
 *   e-mail per IP and hour (probing()).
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

    /** Attempts of one IP within its event window that make a repeated injection attempt. */
    public const PROBING_REPEATS = 3;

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
     * @description E-mail about a repeated injection attempt: from the PROBING_REPEATS-th attempt of
     *   the event, once per IP within the window.
     * @param string $fingerprint Fingerprint of the `injection_attempt` row (CoreSecurityEvent::record()).
     * @return void
     */
    public static function probing(string $fingerprint): void
    {
        try {
            $event = CoreSecurityEvent::where('fingerprint', $fingerprint)->first();
            if (!$event || $event->occurrences < self::PROBING_REPEATS) {
                return;
            }
            // Atomic: one e-mail per IP in the window, however long the attempts go on.
            if (!Cache::add('security-probing-alert:' . sha1((string) $event->ip_address), now()->timestamp, self::WINDOW_SECONDS)) {
                return;
            }

            foreach (self::recipients('notify_security_probing') as $user) {
                Mail::to($user->user_email)->queue(new SecurityAlertMail($event, intdiv(self::WINDOW_SECONDS, 60), SecurityAlertMail::KIND_PROBING));
            }
        } catch (\Throwable $e) {
            Log::warning('Alert of a repeated injection attempt was not sent: ' . $e->getMessage());
        }
    }

    /**
     * @description Accounts that get the alerts: switched on, active, allowed by the e-mail policy,
     *   with the monitoring permission (a sysadmin has every permission).
     * @param string $choice Column of the own choice: notify_security_alerts (critical events) or
     *   notify_security_probing (repeated injection attempts).
     * @return Collection<int, User>
     */
    public static function recipients(string $choice = 'notify_security_alerts'): Collection
    {
        $allowed = CoreEmailAccessRule::policyChecker();

        return User::query()
            ->where(in_array($choice, ['notify_security_alerts', 'notify_security_probing'], true) ? $choice : 'notify_security_alerts', true)
            ->where('is_blocked', false)
            ->whereNotNull('activated_at')
            ->with(['roles.permissions', 'explicitPermissions'])
            ->get()
            ->filter(fn (User $user) => $allowed((string) $user->user_email)
                && ($user->roles->contains('role_name', 'sysadmin') || in_array(self::VIEW_PERMISSION, $user->permissions, true)))
            ->values();
    }
}
