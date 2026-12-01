<?php
/**
 * @file CertificateCheck.php
 * @path app/Support/SystemStatus/Checks/CertificateCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `certificate`: days until the HTTPS certificate of the public address
 *   (config app.frontend_url, else app.url) expires. Expired or fewer than
 *   `thresholds.certificate_fail_days` = fail, fewer than `certificate_warn_days` = warn (Caddy
 *   renews about 30 days ahead - a certificate this close means the renewal fails); the server
 *   cannot reach its own address = warn `unverifiable`; an address without HTTPS = warn
 *   `not_https` (everywhere - also on a local copy, the tool checks the conditions of production).
 * @note Values: `days` - never the host.
 * @dependencies CertificateProbe, config app / system_status
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CertificateProbe;
use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemCheck;

class CertificateCheck implements SystemCheck
{
    /**
     * @param CertificateProbe $probe Reads the expiry of a certificate (replaced in the tests).
     */
    public function __construct(private readonly CertificateProbe $probe)
    {
    }

    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'certificate';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        $parts = parse_url((string) (config('app.frontend_url') ?: config('app.url')));
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            // a public address without HTTPS is a problem of production - a warning everywhere
            return CheckResult::warn('not_https');
        }

        $expires = $this->probe->expiresAt($parts['host'], (int) ($parts['port'] ?? 443), (float) config('system_status.certificate_timeout_seconds', 3));
        if ($expires === null) {
            return CheckResult::warn('unverifiable');
        }

        $days = (int) floor(($expires - time()) / 86400);
        if ($expires <= time()) {
            return CheckResult::fail('expired', ['days' => $days]);
        }
        if ($days < (int) config('system_status.thresholds.certificate_fail_days')) {
            return CheckResult::fail('expiring', ['days' => $days]);
        }

        return $days < (int) config('system_status.thresholds.certificate_warn_days')
            ? CheckResult::warn('expiring_soon', ['days' => $days])
            : CheckResult::ok('ok', ['days' => $days]);
    }
}
