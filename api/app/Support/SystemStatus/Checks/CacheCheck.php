<?php
/**
 * @file CacheCheck.php
 * @path app/Support/SystemStatus/Checks/CacheCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `cache`: writes, reads and deletes a random key of the default cache
 *   store (Redis in production: rate limits, sign-in locks, e-mail cooldowns depend on it).
 *   Unreachable or a different value back = fail, a round trip slower than
 *   `thresholds.cache_warn_ms` = warn.
 * @note Values: `ms`, `store` (redis / database / array) - never the host or the password.
 * @dependencies Cache, config system_status.thresholds
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemCheck;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class CacheCheck implements SystemCheck
{
    /** @description Prefix of the probe key (a random suffix - parallel runs never collide). */
    public const PROBE_PREFIX = 'system-status:probe:';

    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'cache';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        $store = (string) config('cache.default');
        $key = self::PROBE_PREFIX . Str::random(16);
        $token = Str::random(16);
        try {
            $start = hrtime(true);
            Cache::put($key, $token, 30);
            $value = Cache::get($key);
            Cache::forget($key);
            $ms = (int) round((hrtime(true) - $start) / 1_000_000);
        } catch (\Throwable) {
            return CheckResult::fail('unreachable', ['store' => $store]);
        }

        if ($value !== $token) {
            return CheckResult::fail('unusable', ['store' => $store]);
        }
        $values = ['ms' => $ms, 'store' => $store];

        return $ms > (int) config('system_status.thresholds.cache_warn_ms')
            ? CheckResult::warn('slow', $values)
            : CheckResult::ok('ok', $values);
    }
}
