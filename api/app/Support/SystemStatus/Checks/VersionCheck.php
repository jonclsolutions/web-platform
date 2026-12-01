<?php
/**
 * @file VersionCheck.php
 * @path app/Support/SystemStatus/Checks/VersionCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `version`: the running version (config app.version - APP_VERSION of
 *   the production image, `dev` outside an image; also public at GET /api/version). Without a
 *   version = warn `unknown` (not built by the release workflow) - everywhere, also locally (the
 *   tool checks the conditions of production); else ok with the version as information.
 * @note Values: `version`.
 * @dependencies config app.version
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemCheck;

class VersionCheck implements SystemCheck
{
    /** @description Version of a copy that was not built as a release. */
    public const DEV = 'dev';

    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'version';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        $version = (string) config('app.version', self::DEV);
        if (!preg_match(CheckResult::SAFE_STRING, $version)) {
            $version = self::DEV;
        }

        return $version === self::DEV
            ? CheckResult::warn('unknown', ['version' => $version])
            : CheckResult::ok('ok', ['version' => $version]);
    }
}
