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
 * @note Delivery is tracked per account, so no e-mail is lost: every run stores the alert state
 *   (`open_alerts`, see state()) - for every open problem the accounts its problem e-mail was
 *   DELIVERED to, for every fixed problem the accounts whose resolved e-mail is still to be
 *   delivered. Every run then sends what is missing:
 *   - a failing check not open yet = a new problem: it is opened (at most once per
 *     `alert_cooldown_minutes`, a cache key - a check that keeps switching does not flood the
 *     inbox; when the cache itself is down the problem opens - better twice than never);
 *   - every recipient not told about an open problem yet gets one problem e-mail with all of them -
 *     also a sysadmin who switched the e-mails on during the problem;
 *   - an open check that works again moves to "resolved"; the accounts told about the problem get
 *     the resolved e-mail; a check failing again before that is held (the account still knows it as
 *     a problem) and the e-mail goes out when it works again;
 *   - an e-mail that was not delivered is NOT marked as sent: the next run (10 minutes) tries again,
 *     until it is delivered or the account stops being a recipient. The number of e-mails waiting
 *     is stored (`undelivered`) and shown by MailCheck.
 * @note The e-mails are sent at once, not through the queue: an alert about a stopped queue worker
 *   must not wait in that queue. When the mail server does not answer (a transport error, after
 *   `mail.mailers.smtp.timeout` seconds) the run stops sending - the other e-mails wait for the next
 *   run instead of holding it for every recipient. Every failure goes to the server log (the class
 *   of the error only, SystemStatus::log()) and never stops the run.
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
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

final class SystemStatusAlerts
{
    /** @description Cache key prefix of the cooldown of the problem e-mail of a check. */
    public const COOLDOWN_PREFIX = 'system-status:alert:';

    /** @var bool The mail server did not answer in this run - the other e-mails wait. */
    private bool $transportDown = false;

    /**
     * @description Compares the run with the alert state of the previous one, sends the missing
     *   problem / resolved e-mails and stores the new state in the run (see the class description).
     * @param CoreSystemCheck $run The run just stored.
     * @param CoreSystemCheck|null $previous The run before it (null = the first run).
     * @return void
     */
    public function process(CoreSystemCheck $run, ?CoreSystemCheck $previous): void
    {
        $state = self::state($previous?->open_alerts);
        $failing = $run->keysWith(CheckResult::FAIL);

        // open problems that work again: the accounts told about them wait for the resolved e-mail
        foreach ($state['open'] as $key => $ids) {
            if (!in_array($key, $failing, true)) {
                $state['resolved'][$key] = self::ids(array_merge($state['resolved'][$key] ?? [], $ids));
                unset($state['open'][$key]);
            }
        }
        // new problems (the accounts still waiting for a resolved e-mail of the check know it already)
        foreach ($failing as $key) {
            if (!array_key_exists($key, $state['open']) && $this->claim($key)) {
                $state['open'][$key] = $state['resolved'][$key] ?? [];
                unset($state['resolved'][$key]);
            }
        }

        $this->transportDown = false;
        $state['undelivered'] = $this->deliver($state, $run, $failing);

        $run->open_alerts = $state;
        $run->save();
    }

    /**
     * @description The alert state stored in a run (`open_alerts`), read defensively.
     * @param mixed $value Stored value: { open: { key: [account id] }, resolved: { key: [account id] },
     *   undelivered: int }; a list of keys (the format before 0364) = open problems nobody was told about.
     * @return array{open: array<string, array<int, int>>, resolved: array<string, array<int, int>>, undelivered: int}
     */
    public static function state(mixed $value): array
    {
        $value = is_array($value) ? $value : [];
        if (array_is_list($value)) {
            return ['open' => array_fill_keys(array_values(array_filter($value, 'is_string')), []), 'resolved' => [], 'undelivered' => 0];
        }
        $group = function (mixed $items): array {
            $result = [];
            foreach (is_array($items) ? $items : [] as $key => $ids) {
                if (is_string($key) && $key !== '') {
                    $result[$key] = self::ids(is_array($ids) ? $ids : []);
                }
            }

            return $result;
        };

        return [
            'open'        => $group($value['open'] ?? []),
            'resolved'    => $group($value['resolved'] ?? []),
            'undelivered' => max(0, (int) (is_numeric($value['undelivered'] ?? null) ? $value['undelivered'] : 0)),
        ];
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
     * @description Sends every missing e-mail and records the delivered ones in the state.
     * @param array{open: array<string, array<int, int>>, resolved: array<string, array<int, int>>, undelivered: int} $state Alert state (changed).
     * @param CoreSystemCheck $run The run.
     * @param array<int, string> $failing Keys of the failing checks of the run.
     * @return int E-mails not delivered (sent again by the next run).
     */
    private function deliver(array &$state, CoreSystemCheck $run, array $failing): int
    {
        try {
            $recipients = self::recipients();
        } catch (\Throwable $e) {
            SystemStatus::log('System status e-mail: the recipients cannot be read (' . get_class($e) . ').');

            // nothing is marked as sent - the next run tries again
            return max(1, $state['undelivered']);
        }

        // an account that stopped being a recipient does not get the resolved e-mail any more
        $ids = $recipients->map(fn (User $user) => (int) $user->id)->all();
        foreach ($state['resolved'] as $key => $waiting) {
            $state['resolved'][$key] = array_values(array_intersect($waiting, $ids));
            if ($state['resolved'][$key] === []) {
                unset($state['resolved'][$key]);
            }
        }

        $undelivered = 0;
        foreach ($recipients as $user) {
            $id = (int) $user->id;
            $problems = array_keys(array_filter($state['open'], fn (array $told) => !in_array($id, $told, true)));
            if ($problems !== []) {
                if ($this->send($user, SystemStatusAlertMail::PROBLEM, $run, $problems)) {
                    foreach ($problems as $key) {
                        $state['open'][$key] = self::ids(array_merge($state['open'][$key], [$id]));
                    }
                } else {
                    $undelivered++;
                }
            }

            // a check failing again is held (see the class description)
            $resolved = array_keys(array_filter(
                $state['resolved'],
                fn (array $waiting, string $key) => in_array($id, $waiting, true) && !in_array($key, $failing, true),
                ARRAY_FILTER_USE_BOTH
            ));
            if ($resolved !== []) {
                if ($this->send($user, SystemStatusAlertMail::RESOLVED, $run, $resolved)) {
                    foreach ($resolved as $key) {
                        $state['resolved'][$key] = array_values(array_diff($state['resolved'][$key], [$id]));
                        if ($state['resolved'][$key] === []) {
                            unset($state['resolved'][$key]);
                        }
                    }
                } else {
                    $undelivered++;
                }
            }
        }

        return $undelivered;
    }

    /**
     * @description Takes the cooldown of the problem e-mail of a check.
     * @param string $key Key of the check.
     * @return bool True = the problem may open now.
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
     * @description Sends one e-mail to one account (at once, see the class description).
     * @param User $user Recipient.
     * @param string $kind SystemStatusAlertMail::PROBLEM or RESOLVED.
     * @param CoreSystemCheck $run The run.
     * @param array<int, string> $keys Checks the e-mail is about.
     * @return bool True = delivered to the mail server.
     */
    private function send(User $user, string $kind, CoreSystemCheck $run, array $keys): bool
    {
        if ($this->transportDown) {
            return false;
        }
        try {
            Mail::to($user->user_email)->send(new SystemStatusAlertMail($kind, $run, $keys));

            return true;
        } catch (TransportExceptionInterface $e) {
            $this->transportDown = true;
            SystemStatus::log('System status e-mails were not sent - the mail server does not answer (' . get_class($e) . '); the next run tries again.');
        } catch (\Throwable $e) {
            SystemStatus::log('System status e-mail was not sent (' . get_class($e) . '); the next run tries again.');
        }

        return false;
    }

    /**
     * @description Account ids: whole numbers above 0, each once, sorted.
     * @param array<int, mixed> $ids Values.
     * @return array<int, int>
     */
    private static function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            fn ($id) => is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0,
            $ids
        ), fn (int $id) => $id > 0)));
        sort($ids);

        return $ids;
    }
}
