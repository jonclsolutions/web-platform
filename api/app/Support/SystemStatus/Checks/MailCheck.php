<?php
/**
 * @file MailCheck.php
 * @path app/Support/SystemStatus/Checks/MailCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `mail`: e-mails really leave the server - a mailer that only writes
 *   them to the log or keeps them in memory (`log`, `array`) = warn `not_sending` (everywhere, also
 *   locally - the tool checks the conditions of production); alert e-mails of the system status that
 *   the last run could not deliver (SystemStatusAlerts, sent again by every run) = warn
 *   `alerts_undelivered` (runs again after the e-mails of the run - RecheckedAfterRun); a queued e-mail that failed in the last 24 hours (failed jobs of a
 *   mailable or a notification) = warn `failed`.
 * @note Values: `mailer` (smtp / log …), `count` - never the host, the account or an address.
 * @dependencies FailedJobsCheck::lastDay(), SystemStatusAlerts::state(), CoreSystemCheck, config mail
 */

namespace App\Support\SystemStatus\Checks;

use App\Models\Core\CoreSystemCheck;
use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\RecheckedAfterRun;
use App\Support\SystemStatus\SystemStatusAlerts;

class MailCheck implements RecheckedAfterRun
{
    /** @description Transports that never deliver an e-mail. */
    public const NOT_SENDING = ['log', 'array'];

    /** @description Job classes of a queued e-mail (in the payload of a failed job). */
    public const MAIL_JOBS = ['SendQueuedMailable', 'SendQueuedNotifications'];

    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'mail';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        $mailer = (string) config('mail.default');
        $transport = (string) config("mail.mailers.{$mailer}.transport", $mailer);
        if (in_array($transport, self::NOT_SENDING, true)) {
            return CheckResult::warn('not_sending', ['mailer' => $transport]);
        }

        $undelivered = self::undeliveredAlerts();
        if ($undelivered > 0) {
            return CheckResult::warn('alerts_undelivered', ['count' => $undelivered, 'mailer' => $transport]);
        }

        $query = FailedJobsCheck::lastDay();
        try {
            $failed = $query === null ? 0 : $query->where(function ($q) {
                foreach (self::MAIL_JOBS as $job) {
                    $q->orWhere('payload', 'like', "%{$job}%");
                }
            })->count();
        } catch (\Throwable) {
            return CheckResult::warn('unreadable', ['mailer' => $transport]);
        }

        return $failed > 0
            ? CheckResult::warn('failed', ['count' => $failed, 'mailer' => $transport])
            : CheckResult::ok('ok', ['mailer' => $transport]);
    }

    /**
     * @description Alert e-mails the newest run could not deliver (its alert state).
     * @return int Count (0 when nothing waits or the runs cannot be read - DatabaseCheck reports that).
     */
    public static function undeliveredAlerts(): int
    {
        try {
            $state = CoreSystemCheck::query()->orderByDesc('id')->value('open_alerts');
        } catch (\Throwable) {
            return 0;
        }

        return SystemStatusAlerts::state(is_string($state) ? json_decode($state, true) : $state)['undelivered'];
    }
}
