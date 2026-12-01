<?php
/**
 * @file MailCheck.php
 * @path app/Support/SystemStatus/Checks/MailCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `mail`: e-mails really leave the server - in production a mailer that
 *   only writes them to the log or keeps them in memory (`log`, `array`) = warn `not_sending`
 *   (outside production = skip, it is the normal local setup); a queued e-mail that failed in the
 *   last 24 hours (failed jobs of a mailable or a notification) = warn `failed`.
 * @note Values: `mailer` (smtp / log …), `count` - never the host, the account or an address.
 * @dependencies FailedJobsCheck::lastDay(), config mail
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemCheck;

class MailCheck implements SystemCheck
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
            return app()->environment('production')
                ? CheckResult::warn('not_sending', ['mailer' => $transport])
                : CheckResult::skip('not_sending', ['mailer' => $transport]);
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
}
