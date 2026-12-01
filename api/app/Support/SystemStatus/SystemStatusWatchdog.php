<?php
/**
 * @file SystemStatusWatchdog.php
 * @path app/Support/SystemStatus/SystemStatusWatchdog.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Backup of the scheduler: the checks and their e-mails are run by the scheduler, so a
 *   stopped scheduler could never report itself. The queue worker therefore looks (with its beat,
 *   SystemHeartbeat::queuePoll()) whether the newest run is older than `stale_after_minutes`; if so,
 *   it runs the checks itself (trigger `watchdog`) - the scheduler check fails and its e-mail goes
 *   out. A stopped worker is caught by the scheduler the other way round (QueueWorkerCheck).
 * @note A grace period against a false alarm after an outage of the whole server: right after a
 *   restart the worker may start before the scheduler, and both their beats are old - the checks
 *   would report a stopped scheduler that is only starting. So the first time the worker finds the
 *   runs too old it only notes the time (a cache key, kept `stale_after_minutes`); it runs the
 *   checks when they are still too old GRACE_SECONDS later (the scheduler had time to beat and the
 *   scheduler check is ok if it runs). A stopped scheduler is therefore reported within
 *   `stale_after_minutes` + 5 minutes. When the cache is down there is no grace.
 * @note At most one worker runs it at a time (a cache lock; when the cache is down it runs anyway -
 *   better twice than never). After the run the newest run is fresh again, so while the scheduler
 *   stays stopped it runs once per `stale_after_minutes`. Never throws - an error is written to the
 *   server log (the class only) and the worker goes on with its jobs.
 * @dependencies SystemStatus, CoreSystemCheck, config system_status.stale_after_minutes
 */

namespace App\Support\SystemStatus;

use App\Models\Core\CoreSystemCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

final class SystemStatusWatchdog
{
    /** @description Cache lock of the run (one worker at a time). */
    public const LOCK = 'system-status:watchdog';

    /** @description Longest expected run - the lock is released after it even if the worker dies. */
    public const LOCK_SECONDS = 300;

    /** @description Cache key: when the worker first found the runs too old (the grace period). */
    public const NOTICED = 'system-status:watchdog:noticed';

    /** @description Grace period after the runs were first found too old (see the class description). */
    public const GRACE_SECONDS = 300;

    /**
     * @description Runs the checks when the newest run is too old (see the class description).
     * @return bool True = the checks were run.
     */
    public static function check(): bool
    {
        try {
            $latest = CoreSystemCheck::query()->orderByDesc('id')->value('created_at');
            $staleAfter = max(1, (int) config('system_status.stale_after_minutes'));
            if ($latest !== null && Carbon::parse($latest)->gt(now()->subMinutes($staleAfter))) {
                return false;
            }
            if (!self::graceOver($staleAfter)) {
                return false;
            }

            try {
                $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
                $locked = $lock->get();
            } catch (\Throwable) {
                $lock = null;
                $locked = true;
            }
            if (!$locked) {
                return false;
            }

            try {
                app(SystemStatus::class)->run(CoreSystemCheck::TRIGGER_WATCHDOG);
                self::forgetNoticed();
                SystemStatus::log('System checks were run by the queue worker - the scheduler has not run them for ' . $staleAfter . ' minutes.');
            } finally {
                try {
                    $lock?->release();
                } catch (\Throwable) {
                    // the lock expires by itself
                }
            }

            return true;
        } catch (\Throwable $e) {
            SystemStatus::log('System checks by the queue worker failed (' . get_class($e) . ').');

            return false;
        }
    }

    /**
     * @description The grace period (see the class description): notes the first time the runs
     *   were found too old and tells whether GRACE_SECONDS passed since.
     * @param int $staleAfter Minutes after which the runs are too old (how long the note is kept).
     * @return bool True = run the checks now.
     */
    private static function graceOver(int $staleAfter): bool
    {
        try {
            $now = now()->getTimestamp();
            Cache::add(self::NOTICED, $now, now()->addMinutes($staleAfter));
            $noticed = Cache::get(self::NOTICED);

            return !is_numeric($noticed) || $now - (int) $noticed >= self::GRACE_SECONDS;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * @description Forgets the note of the grace period (the runs are fresh again).
     * @return void
     */
    private static function forgetNoticed(): void
    {
        try {
            Cache::forget(self::NOTICED);
        } catch (\Throwable) {
            // the note expires by itself
        }
    }
}
