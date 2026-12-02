<?php
/**
 * @file ReportReceiver.php
 * @path app/Apps/JsServers/Support/ReportReceiver.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Checks and stores one report of a server (the protocol of the core sender,
 *   App\Support\SystemStatus\StatusReporter, format 1). In this order - nothing is stored before
 *   every check passed:
 *   1. size: at most MAX_BYTES (413);
 *   2. headers: X-Report-Id (`srv_` + 24 hex), X-Report-Timestamp (unix seconds), X-Report-Nonce
 *      (32 hex), X-Report-Signature (`sha256=` + 64 hex);
 *   3. time: at most MAX_SKEW_SECONDS from the clock of the central installation (an old report
 *      cannot be sent again later);
 *   4. the server: registered and not blocked;
 *   5. the signature: HMAC-SHA256 of its key over "<timestamp>\n<nonce>\n<body>", compared in
 *      constant time (an unknown id is compared against a random key, so the answer takes the same
 *      time);
 *   6. the body: strict JSON of format 1, the same id as the header, known states and triggers,
 *      at most MAX_CHECKS checks with safe keys (each once), codes and values
 *      (CheckResult::values()), the time of the run at most MAX_RUN_AGE_SECONDS from now;
 *   7. once only: the nonce is unique per server in the database (unique index) - a replay within
 *      the time window is refused (409), also when the cache is down.
 *   2-5 answer the same 401 (nobody learns which ids exist), 6 answers 422.
 * @note Every refusal is written to the server log only (the reason, the id, never the body or the
 *   signature) - not to the security monitoring or Core → Logs, which other accounts may read
 *   (JS Servery is the sysadmin's only). A refusal of a known server is also remembered on it
 *   (`refused_at`, `refused_reason`: time | blocked | signature | invalid | replay - at most one
 *   write a minute), so its detail shows a wrong key or clock without the server log.
 * @note The first accepted report sets `first_report_at` (the history marks silent hours after it).
 * @dependencies JsServersServer, JsServersReport, StatusReporter (format, sign), CheckResult,
 *   SystemStatus::log()
 */

namespace App\Apps\JsServers\Support;

use App\Apps\JsServers\Models\JsServersReport;
use App\Apps\JsServers\Models\JsServersServer;
use App\Models\Core\CoreSystemCheck;
use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\StatusReporter;
use App\Support\SystemStatus\SystemStatus;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

final class ReportReceiver
{
    /** @description Largest distance of the time of the run from now (a day) - a wrong clock or data. */
    public const MAX_RUN_AGE_SECONDS = 86_400;

    /** @description Shortest time between two remembered refusals of one server (seconds). */
    public const REFUSAL_WRITE_SECONDS = 60;

    /** @description Largest accepted body (bytes). */
    public const MAX_BYTES = 65536;

    /** @description Largest difference of the timestamp from the clock of the central installation (seconds). */
    public const MAX_SKEW_SECONDS = 300;

    /** @description Most checks in one report. */
    public const MAX_CHECKS = 50;

    /** @description Longest run (ms) - one hour. */
    public const MAX_DURATION_MS = 3_600_000;

    /** @description Triggers of a run (CoreSystemCheck). */
    public const TRIGGERS = [CoreSystemCheck::TRIGGER_SCHEDULE, CoreSystemCheck::TRIGGER_MANUAL, CoreSystemCheck::TRIGGER_WATCHDOG];

    /** @description States of a run. */
    public const RUN_STATES = [CheckResult::OK, CheckResult::WARN, CheckResult::FAIL];

    /** @description Result codes of receive(). */
    public const ACCEPTED = 'accepted';
    public const TOO_LARGE = 'too_large';
    public const REFUSED = 'refused';
    public const INVALID = 'invalid';
    public const REPLAYED = 'replayed';

    /**
     * @description Checks and stores a report (see the class description).
     * @param string $body The exact body of the request.
     * @param array<string, string|null> $headers id, timestamp, nonce, signature (the X-Report-* headers).
     * @param string $ip Address of the sender (server log only).
     * @return array{0: string, 1: JsServersReport|null} Result code and the stored report.
     */
    public function receive(string $body, array $headers, string $ip): array
    {
        if (strlen($body) > self::MAX_BYTES) {
            return $this->refuse(self::TOO_LARGE, 'too large', null, $ip);
        }

        $id = (string) ($headers['id'] ?? '');
        $timestamp = (string) ($headers['timestamp'] ?? '');
        $nonce = (string) ($headers['nonce'] ?? '');
        $signature = (string) ($headers['signature'] ?? '');
        if (!preg_match(StatusReporter::ID_PATTERN, $id) || !preg_match('/^\d{1,12}$/', $timestamp)
            || !preg_match('/^[0-9a-f]{32}$/', $nonce) || !preg_match('/^sha256=([0-9a-f]{64})$/', $signature, $match)) {
            return $this->refuse(self::REFUSED, 'headers', null, $ip);
        }
        $server = JsServersServer::query()->where('report_id', $id)->first();
        if (abs(now()->getTimestamp() - (int) $timestamp) > self::MAX_SKEW_SECONDS) {
            return $this->refuse(self::REFUSED, 'time', $id, $ip, $server);
        }

        $key = $server !== null && !$server->is_blocked ? (string) $server->secret : bin2hex(random_bytes(32));
        $valid = hash_equals(StatusReporter::sign($key, $timestamp, $nonce, $body), $match[1]);
        if ($server === null) {
            return $this->refuse(self::REFUSED, 'unknown id', $id, $ip);
        }
        if ($server->is_blocked) {
            return $this->refuse(self::REFUSED, 'blocked', $id, $ip, $server);
        }
        if (!$valid) {
            return $this->refuse(self::REFUSED, 'signature', $id, $ip, $server);
        }

        $report = self::parse($body, $id);
        if ($report === null) {
            return $this->refuse(self::INVALID, 'invalid', $id, $ip, $server);
        }

        try {
            $stored = JsServersReport::query()->create($report + ['server_id' => $server->id, 'nonce' => $nonce, 'received_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            return $this->refuse(self::REPLAYED, 'replay', $id, $ip, $server);
        }
        $server->first_report_at ??= $stored->received_at;
        $server->forceFill([
            'last_report_at' => $stored->received_at,
            'last_status'    => $stored->status,
            'last_version'   => $stored->version,
            'last_failed'    => $stored->failed,
            'last_warnings'  => $stored->warnings,
        ])->save();

        return [self::ACCEPTED, $stored];
    }

    /**
     * @description The columns of a report from its body, null when the body breaks a rule.
     * @param string $body JSON of the report.
     * @param string $id The id of the header (the body must name the same).
     * @return array<string, mixed>|null
     */
    public static function parse(string $body, string $id): ?array
    {
        try {
            $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        $run = is_array($data) ? ($data['run'] ?? null) : null;
        $installation = is_array($data) ? ($data['installation'] ?? null) : null;
        if (!is_array($data) || ($data['format'] ?? null) !== StatusReporter::FORMAT || ($data['report_id'] ?? null) !== $id
            || !is_array($run) || !is_array($installation) || !is_array($run['checks'] ?? null) || !array_is_list($run['checks'])
            || count($run['checks']) > self::MAX_CHECKS) {
            return null;
        }
        $safe = fn (mixed $value) => is_string($value) && preg_match(CheckResult::SAFE_STRING, $value);
        if (!in_array($run['status'] ?? null, self::RUN_STATES, true) || !in_array($run['trigger'] ?? null, self::TRIGGERS, true)
            || !is_int($run['id'] ?? null) || $run['id'] < 1 || !is_int($run['duration_ms'] ?? null)
            || $run['duration_ms'] < 0 || $run['duration_ms'] > self::MAX_DURATION_MS
            || !$safe($installation['version'] ?? null) || !$safe($installation['environment'] ?? null)) {
            return null;
        }
        $runAt = null;
        if (($run['created_at'] ?? null) !== null) {
            if (!is_string($run['created_at']) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $run['created_at'])) {
                return null;
            }
            try {
                $runAt = Carbon::parse($run['created_at'])->setTimezone((string) config('app.timezone'));
            } catch (\Throwable) {
                return null;
            }
            if (abs(now()->getTimestamp() - $runAt->getTimestamp()) > self::MAX_RUN_AGE_SECONDS) {
                return null;
            }
        }

        $checks = [];
        foreach ($run['checks'] as $check) {
            if (!is_array($check) || !is_string($check['key'] ?? null) || !preg_match(CheckResult::CODE_PATTERN, $check['key'])
                || !in_array($check['status'] ?? null, CheckResult::STATES, true)
                || !is_string($check['code'] ?? null) || !preg_match(CheckResult::CODE_PATTERN, $check['code'])
                || !is_array($check['values'] ?? []) || in_array($check['key'], array_column($checks, 'key'), true)) {
                return null;
            }
            $checks[] = ['key' => $check['key'], 'status' => $check['status'], 'code' => $check['code'], 'values' => CheckResult::values($check['values'] ?? [])];
        }
        $states = array_column($checks, 'status');

        return [
            // the state follows the checks (the run of the sender is their worst one too)
            'status'      => $checks !== [] ? CheckResult::worst($states) : $run['status'],
            'trigger'     => $run['trigger'],
            'run_id'      => $run['id'],
            'run_at'      => $runAt,
            'duration_ms' => $run['duration_ms'],
            'version'     => $installation['version'],
            'environment' => $installation['environment'],
            'checks'      => $checks,
            'failed'      => count(array_keys($states, CheckResult::FAIL, true)),
            'warnings'    => count(array_keys($states, CheckResult::WARN, true)),
        ];
    }

    /**
     * @description Refuses a body announced over MAX_BYTES before it is read (ReportController).
     * @param string $ip Address of the sender.
     * @return array{0: string, 1: null} [TOO_LARGE, null]
     */
    public function refuseTooLarge(string $ip): array
    {
        return $this->refuse(self::TOO_LARGE, 'too large', null, $ip);
    }

    /**
     * @description Writes a refusal to the server log and, for a known server, remembers it on the
     *   server (see the class description).
     * @param string $code Result code.
     * @param string $reason Short reason (for a known server one of time | blocked | signature |
     *   invalid | replay).
     * @param string|null $id Id of the header when it was valid.
     * @param string $ip Address of the sender.
     * @param JsServersServer|null $server The registered server of the id.
     * @return array{0: string, 1: null}
     */
    private function refuse(string $code, string $reason, ?string $id, string $ip, ?JsServersServer $server = null): array
    {
        SystemStatus::log("JS Servery: report refused ({$reason})" . ($id !== null ? " - {$id}" : '') . " from {$ip}.");
        if ($server !== null) {
            // one write a minute at most - a flood of refusals never floods the database
            JsServersServer::query()->whereKey($server->id)
                ->where(fn ($q) => $q->whereNull('refused_at')->orWhere('refused_at', '<', now()->subSeconds(self::REFUSAL_WRITE_SECONDS)))
                ->toBase()->update(['refused_at' => now(), 'refused_reason' => $reason]); // not a change of the server (updated_at stays)
        }

        return [$code, null];
    }
}
