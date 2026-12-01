<?php
/**
 * @file EnvironmentCheck.php
 * @path app/Support/SystemStatus/Checks/EnvironmentCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `environment`: the installation runs as production - no application
 *   key = fail (sessions and encrypted values do not work), the debug mode in production = fail
 *   (error pages would show the configuration; AppServiceProvider already forces it off), another
 *   environment than `production` = warn (normal on a local copy, wrong on a server).
 * @note Values: `env`, `debug` - never the key.
 * @dependencies config app
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemCheck;

class EnvironmentCheck implements SystemCheck
{
    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'environment';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        $env = (string) app()->environment();
        $debug = (bool) config('app.debug');
        if ((string) config('app.key') === '') {
            return CheckResult::fail('no_key', ['env' => $env]);
        }
        if ($env !== 'production') {
            return CheckResult::warn('not_production', ['env' => $env, 'debug' => $debug]);
        }

        return $debug ? CheckResult::fail('debug_on', ['env' => $env]) : CheckResult::ok('ok', ['env' => $env]);
    }
}
