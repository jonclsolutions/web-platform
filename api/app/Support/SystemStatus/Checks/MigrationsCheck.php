<?php
/**
 * @file MigrationsCheck.php
 * @path app/Support/SystemStatus/Checks/MigrationsCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `migrations`: every migration file of the core and of the
 *   applications (the paths registered by the providers) has run. A pending migration = fail
 *   (the code expects tables or columns the database does not have yet - `php artisan migrate`).
 * @note Values: `count` (pending, or the number of run migrations when none is pending) - never a
 *   file name.
 * @dependencies Illuminate\Database\Migrations\Migrator (`migrator` of the container)
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemCheck;

class MigrationsCheck implements SystemCheck
{
    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'migrations';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        try {
            $migrator = app('migrator');
            if (!$migrator->repositoryExists()) {
                return CheckResult::fail('no_table');
            }
            $files = $migrator->getMigrationFiles(array_merge([database_path('migrations')], $migrator->paths()));
            $ran = $migrator->getRepository()->getRan();
        } catch (\Throwable) {
            return CheckResult::fail('unreadable');
        }

        $pending = count(array_diff(array_keys($files), $ran));

        return $pending > 0
            ? CheckResult::fail('pending', ['count' => $pending])
            : CheckResult::ok('ok', ['count' => count($ran)]);
    }
}
