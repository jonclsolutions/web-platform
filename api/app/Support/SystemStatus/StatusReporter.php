<?php
/**
 * @file StatusReporter.php
 * @path app/Support/SystemStatus/StatusReporter.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Sends the summary of every run of the system status to the central installation
 *   (application JS Servery on jonclsolutions.com - the overview of the servers of the clients):
 *   `POST STATUS_REPORT_URL` with the run as JSON, signed with the own key of this server.
 *   Off while STATUS_REPORT_URL / _ID / _KEY are empty (config system_status.report).
 * @note The protocol (format 1), the central side checks every part of it:
 *   - body: { format, report_id, sent_at, installation: { version, environment },
 *     run: { id, status, trigger, created_at, duration_ms, checks: [{ key, status, code, values }] } }
 *     - only states, codes and the safe values of the checks (CheckResult::values()); no host,
 *     path, address, e-mail or secret;
 *     - without the check of the report itself (`report`, ReportCheck): it can only tell the
 *       delivery before this one - the arrival of the report is its proof; the state of the run
 *       follows the checks sent;
 *   - headers: X-Report-Id (`srv_` + 24 hex), X-Report-Timestamp (unix seconds), X-Report-Nonce
 *     (32 random hex - each report once), X-Report-Signature: `sha256=` + HMAC-SHA256 with the key
 *     over "<timestamp>\n<nonce>\n<body>".
 * @note Safety of the sending: HTTPS only (plain HTTP only to this machine or a container of the
 *   local network - `localhost`, 127.0.0.1, ::1, a name without a dot), the certificate checked,
 *   no redirect followed (the signed body never goes elsewhere), STATUS_REPORT_TIMEOUT seconds at
 *   most. A wrong setting sends nothing. A failure is written to the server log (the HTTP status
 *   or the class of the error only) and never stops the run; the next run sends a fresh report.
 *   A delivered report is noted as the beat `report` (ReportCheck shows its age).
 * @dependencies Http facade, CoreSystemCheck, CheckResult, SystemHeartbeat, SystemStatus::log(),
 *   config system_status.report, app.version.
 */

namespace App\Support\SystemStatus;

use App\Models\Core\CoreSystemCheck;
use Illuminate\Support\Facades\Http;

final class StatusReporter
{
    /** @description Key of the check of the report itself - never part of the report (see payload()). */
    public const OWN_CHECK = 'report';

    /** @description Version of the format of the report. */
    public const FORMAT = 1;

    /** @description Beat of the last delivered report (core_system_heartbeats). */
    public const BEAT = 'report';

    /** @description Public id of a server registered on the central installation. */
    public const ID_PATTERN = '/^srv_[0-9a-f]{24}$/';

    /** @description Key of a server: 64 hex characters. */
    public const KEY_PATTERN = '/^[0-9a-f]{64}$/';

    /**
     * @description Whether the sending is set up at all (the three variables are filled).
     * @return bool
     */
    public static function configured(): bool
    {
        return self::setting('url') !== '' || self::setting('id') !== '' || self::setting('key') !== '';
    }

    /**
     * @description What is wrong with the setting, null = it can be sent.
     * @return string|null 'missing' (one of the three is empty), 'not_https' (the address),
     *   'invalid_id', 'invalid_key'.
     */
    public static function problem(): ?string
    {
        if (self::setting('url') === '' || self::setting('id') === '' || self::setting('key') === '') {
            return 'missing';
        }
        $parts = parse_url(self::setting('url'));
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? strtolower(trim((string) ($parts['host'] ?? ''), '[]')) : '';
        $local = in_array($host, ['localhost', '127.0.0.1', '::1'], true) || ($host !== '' && !str_contains($host, '.') && !str_contains($host, ':'));
        if ($host === '' || isset($parts['user']) || isset($parts['pass']) || !($scheme === 'https' || ($scheme === 'http' && $local))) {
            return 'not_https';
        }
        if (!preg_match(self::ID_PATTERN, self::setting('id'))) {
            return 'invalid_id';
        }

        return preg_match(self::KEY_PATTERN, self::setting('key')) ? null : 'invalid_key';
    }

    /**
     * @description Sends the report of a run (see the class description); never throws.
     * @param CoreSystemCheck $run The stored run.
     * @return bool True = the central installation accepted it (2xx).
     */
    public function send(CoreSystemCheck $run): bool
    {
        if (!self::configured()) {
            return false;
        }
        if (($problem = self::problem()) !== null) {
            SystemStatus::log("System status report not sent - STATUS_REPORT_* is not valid ({$problem}).");

            return false;
        }

        try {
            $body = json_encode(self::payload($run), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $timestamp = (string) now()->getTimestamp();
            $nonce = bin2hex(random_bytes(16));
            $response = Http::timeout(max(1, (int) config('system_status.report.timeout_seconds', 5)))
                ->connectTimeout(3)
                ->withoutRedirecting()
                ->withHeaders([
                    'Accept'             => 'application/json',
                    'User-Agent'         => 'web-platform-status/' . self::FORMAT,
                    'X-Report-Id'        => self::setting('id'),
                    'X-Report-Timestamp' => $timestamp,
                    'X-Report-Nonce'     => $nonce,
                    'X-Report-Signature' => 'sha256=' . self::sign(self::setting('key'), $timestamp, $nonce, $body),
                ])
                ->withBody($body, 'application/json')
                ->post(self::setting('url'));
        } catch (\Throwable $e) {
            SystemStatus::log('System status report not delivered (' . get_class($e) . ').');

            return false;
        }

        if (!$response->successful()) {
            SystemStatus::log("System status report not accepted (HTTP {$response->status()}).");

            return false;
        }
        SystemHeartbeat::touch(self::BEAT);

        return true;
    }

    /**
     * @description The body of the report of a run (see the class description).
     * @param CoreSystemCheck $run The stored run.
     * @return array<string, mixed>
     */
    public static function payload(CoreSystemCheck $run): array
    {
        $safe = fn (mixed $value, string $fallback) => is_string($value) && preg_match(CheckResult::SAFE_STRING, $value) ? $value : $fallback;
        // the check of the report itself stays at home: it always tells the delivery before this one
        // (the first report would say "never delivered") - its arrival is the proof at the central side
        $checks = array_values(array_filter(
            $run->checks ?? [],
            fn (mixed $check) => is_array($check) && ($check['key'] ?? null) !== self::OWN_CHECK
        ));
        $checks = array_map(fn (array $check) => [
            'key'    => $safe($check['key'] ?? null, 'unknown'),
            'status' => in_array($check['status'] ?? null, CheckResult::STATES, true) ? $check['status'] : CheckResult::FAIL,
            'code'   => $safe($check['code'] ?? null, 'unknown'),
            'values' => (object) CheckResult::values((array) ($check['values'] ?? [])),
        ], $checks);

        return [
            'format'       => self::FORMAT,
            'report_id'    => self::setting('id'),
            'sent_at'      => now()->toIso8601ZuluString(),
            'installation' => [
                'version'     => $safe(config('app.version'), 'dev'),
                'environment' => $safe(app()->environment(), 'unknown'),
            ],
            'run'          => [
                'id'          => (int) $run->id,
                'status'      => $checks !== [] ? CheckResult::worst(array_column($checks, 'status')) : (string) $run->status,
                'trigger'     => (string) $run->trigger,
                'created_at'  => $run->created_at?->toIso8601ZuluString(),
                'duration_ms' => (int) $run->duration_ms,
                'checks'      => $checks,
            ],
        ];
    }

    /**
     * @description The signature of a report (hex HMAC-SHA256 over "<timestamp>\n<nonce>\n<body>").
     * @param string $key Key of the server.
     * @param string $timestamp Unix seconds.
     * @param string $nonce Random hex of the report.
     * @param string $body The exact body.
     * @return string
     */
    public static function sign(string $key, string $timestamp, string $nonce, string $body): string
    {
        return hash_hmac('sha256', $timestamp . "\n" . $nonce . "\n" . $body, $key);
    }

    /**
     * @description One setting of config system_status.report, trimmed.
     * @param string $name url | id | key.
     * @return string
     */
    private static function setting(string $name): string
    {
        return trim((string) config("system_status.report.{$name}", ''));
    }
}
