<?php
/**
 * @file DatabaseCheck.php
 * @path app/Support/SystemStatus/Checks/DatabaseCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `database`: one trivial query on the default connection and its
 *   time. Unreachable = fail, slower than `thresholds.database_warn_ms` = warn.
 * @note Values: `ms`, `driver` (mysql / sqlite …) - never the host, the user or the error text.
 * @dependencies DB, config system_status.thresholds
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemCheck;
use Illuminate\Support\Facades\DB;

class DatabaseCheck implements SystemCheck
{
    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'database';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        $driver = (string) config('database.connections.' . config('database.default') . '.driver', '');
        try {
            $start = hrtime(true);
            DB::select('select 1');
            $ms = (int) round((hrtime(true) - $start) / 1_000_000);
        } catch (\Throwable) {
            return CheckResult::fail('unreachable', ['driver' => $driver]);
        }

        $values = ['ms' => $ms, 'driver' => $driver];

        return $ms > (int) config('system_status.thresholds.database_warn_ms')
            ? CheckResult::warn('slow', $values)
            : CheckResult::ok('ok', $values);
    }
}
