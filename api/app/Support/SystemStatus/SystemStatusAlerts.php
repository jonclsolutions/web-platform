<?php
/**
 * @file SystemStatusAlerts.php
 * @path app/Support/SystemStatus/SystemStatusAlerts.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mails of the system status: one e-mail when a check starts to fail and one when
 *   it works again - to the sysadmins who switched them on (My account → Preferences,
 *   `users.notify_system_status`). Only failures (`fail`) are e-mailed; warnings show on the page
 *   and in the Core badge only.
 * @note How "one e-mail per problem" is kept: every run stores the failing checks a problem
 *   e-mail went out for (`open_alerts`). A check failing now and not open = a new problem (e-mail,
 *   then open); an open check that does not fail any more = resolved (e-mail, closed); an open
 *   check still failing = nothing. A check that keeps switching gets at most one problem e-mail per
 *   `alert_cooldown_minutes` (a cache key; when the cache itself is down the e-mail goes out -
 *   better twice than never).
 * @note The e-mails are sent at once, not through the queue: an alert about a stopped queue worker
 *   must not wait in that queue. A failed delivery is logged to the server log (the class of the
 *   error only, SystemStatus::log()) and does not stop the run.
 * @note Recipients: the account has the sysadmin role, switched the e-mails on, is activated, not
 *   blocked, not deleted and allowed by the e-mail access policy. No other account ever gets them.
 * @dependencies CoreSystemCheck, SystemStatusAlertMail, CoreEmailAccessRule, AccountAuthority
 */

namespace App\Support\SystemStatus;

use App\Mail\Core\SystemStatusAlertMail;
use App\Models\Core\CoreEmailAccessRule;
use App\Models\Core\CoreSystemCheck;
use App\Models\User;
use App\Support\Auth\AccountAuthority;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

final class SystemStatusAlerts
{
    /** @description Cache key prefix of the cooldown of the problem e-mail of a check. */
    public const COOLDOWN_PREFIX = 'system-status:alert:';

    /**
     * @description Compares the run with the previous one, stores the open problems of the run and
     *   sends the problem / resolved e-mails (see the class description).
     * @param CoreSystemCheck $run The run just stored.
     * @param CoreSystemCheck|null $previous The run before it (null = the first run).
     * @return void
     */
    public function process(CoreSystemCheck $run, ?CoreSystemCheck $previous): void
    {
        $open = array_values(array_filter((array) ($previous?->open_alerts ?? []), 'is_string'));
        $failing = $run->keysWith(CheckResult::FAIL);

        $resolved = array_values(array_diff($open, $failing));
        $stillOpen = array_values(array_intersect($open, $failing));
        $new = array_values(array_filter(array_diff($failing, $open), fn (string $key) => $this->claim($key)));

        $run->open_alerts = array_values(array_unique(array_merge($stillOpen, $new)));
        $run->save();

        if ($new !== []) {
            $this->send(SystemStatusAlertMail::PROBLEM, $run, $new);
        }
        if ($resolved !== []) {
            $this->send(SystemStatusAlertMail::RESOLVED, $run, $resolved);
        }
    }

    /**
     * @description Accounts that get the e-mails (see the class description).
     * @return Collection<int, User>
     */
    public static function recipients(): Collection
    {
        $allowed = CoreEmailAccessRule::policyChecker();

        return User::query()
            ->where('notify_system_status', true)
            ->where('is_blocked', false)
            ->whereNotNull('activated_at')
            ->whereHas('roles', fn ($query) => $query->where('role_name', AccountAuthority::SYSADMIN_ROLE_NAME))
            ->get()
            ->filter(fn (User $user) => $allowed((string) $user->user_email))
            ->values();
    }

    /**
     * @description Takes the cooldown of the problem e-mail of a check.
     * @param string $key Key of the check.
     * @return bool True = the e-mail may go out now.
     */
    private function claim(string $key): bool
    {
        try {
            return Cache::add(self::COOLDOWN_PREFIX . $key, true, now()->addMinutes((int) config('system_status.alert_cooldown_minutes')));
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * @description Sends one e-mail to every recipient (at once, see the class description).
     * @param string $kind SystemStatusAlertMail::PROBLEM or RESOLVED.
     * @param CoreSystemCheck $run The run.
     * @param array<int, string> $keys Checks the e-mail is about.
     * @return void
     */
    private function send(string $kind, CoreSystemCheck $run, array $keys): void
    {
        try {
            $recipients = self::recipients();
        } catch (\Throwable $e) {
            SystemStatus::log('System status e-mail: the recipients cannot be read (' . get_class($e) . ').');

            return;
        }
        foreach ($recipients as $user) {
            try {
                Mail::to($user->user_email)->send(new SystemStatusAlertMail($kind, $run, $keys));
            } catch (\Throwable $e) {
                SystemStatus::log('System status e-mail was not sent (' . get_class($e) . ').');
            }
        }
    }
}
