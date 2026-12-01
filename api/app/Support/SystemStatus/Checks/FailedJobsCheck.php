<?php
/**
 * @file FailedJobsCheck.php
 * @path app/Support/SystemStatus/Checks/FailedJobsCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `failed_jobs`: background jobs that failed in the last 24 hours
 *   (table of config queue.failed - kept 30 days, routes/console.php). More than
 *   `thresholds.failed_jobs_warn` = warn, more than `failed_jobs_fail` = fail. Failed jobs that
 *   are not stored in the database (another driver of queue.failed) = skip.
 * @note Values: `count` - never the payload (it may hold e-mail data).
 * @dependencies DB, Schema, config queue.failed / system_status.thresholds
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemCheck;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FailedJobsCheck implements SystemCheck
{
    /** @description Drivers of queue.failed that keep the failed jobs in a table. */
    public const DATABASE_DRIVERS = ['database', 'database-uuids'];

    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'failed_jobs';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        $query = self::lastDay();
        if ($query === null) {
            return CheckResult::skip('not_stored');
        }
        try {
            $count = $query->count();
        } catch (\Throwable) {
            return CheckResult::fail('unreadable');
        }

        if ($count > (int) config('system_status.thresholds.failed_jobs_fail')) {
            return CheckResult::fail('many', ['count' => $count]);
        }

        return $count > (int) config('system_status.thresholds.failed_jobs_warn')
            ? CheckResult::warn('some', ['count' => $count])
            : CheckResult::ok('ok', ['count' => $count]);
    }

    /**
     * @description Failed jobs of the last 24 hours (also used by MailCheck).
     * @return Builder|null Null when the failed jobs are not in a table of the database (another
     *   driver, the table does not exist or cannot be read).
     */
    public static function lastDay(): ?Builder
    {
        if (!in_array((string) config('queue.failed.driver'), self::DATABASE_DRIVERS, true)) {
            return null;
        }
        $table = (string) config('queue.failed.table', 'failed_jobs');
        $connection = config('queue.failed.database');
        try {
            if (!Schema::connection($connection)->hasTable($table)) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        return DB::connection($connection)->table($table)->where('failed_at', '>=', now()->subDay());
    }
}
