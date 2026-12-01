<?php
/**
 * @file HostStatus.php
 * @path app/Support/SystemStatus/HostStatus.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reads the state of the host written by `deploy.sh host-status` (cron of the user
 *   deploy, every 10 minutes) into status/host.json, mounted read-only into the API containers
 *   (compose.prod.yaml → config system_status.host_status_file). The containers never see the host
 *   otherwise - no Docker socket, no SSH. Format 1 (times in unix seconds, null = unknown):
 *   written_at, release, backups {latest_at, count, remote off|unknown|ok|failed, remote_at},
 *   containers [{service, state, health}] | null, updates {security, security_since,
 *   reboot_required, reboot_since}.
 * @note Only what the checks need is kept, each value checked for its type (a damaged or foreign
 *   file is `invalid`, never an exception). The file holds no secret, path or personal data.
 * @note Read by the checks host_status, backups, containers and system_updates.
 * @dependencies config system_status.host_status_file
 */

namespace App\Support\SystemStatus;

final class HostStatus
{
    /** @description The file is missing (no server: a local copy; or cron never wrote it). */
    public const MISSING = 'missing';

    /** @description The file exists but is not a host status of format 1. */
    public const INVALID = 'invalid';

    /** @description Most bytes read (the real file has a few hundred). */
    public const MAX_BYTES = 65536;

    /** @description Most containers kept. */
    public const MAX_CONTAINERS = 20;

    /**
     * @description The host status, or why there is none.
     * @return array{written_at: int, backups: array{latest_at: int|null, count: int, remote: string, remote_at: int|null}, containers: array<int, array{service: string, state: string, health: string}>|null, updates: array{security: int|null, security_since: int|null, reboot_required: bool, reboot_since: int|null}}|string
     *   The values, or MISSING / INVALID.
     */
    public static function read(): array|string
    {
        $file = (string) config('system_status.host_status_file');
        if ($file === '' || !is_file($file)) {
            return self::MISSING;
        }
        $raw = @file_get_contents($file, false, null, 0, self::MAX_BYTES);
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? (self::parse($data) ?? self::INVALID) : self::INVALID;
    }

    /**
     * @description The values of a decoded file (see read()), null when it is not format 1.
     * @param array<string, mixed> $data Decoded JSON.
     * @return array<string, mixed>|null
     */
    private static function parse(array $data): ?array
    {
        $backups = $data['backups'] ?? null;
        $updates = $data['updates'] ?? null;
        $containers = $data['containers'] ?? null;
        if (($data['format'] ?? null) !== 1 || !self::isTime($data['written_at'] ?? null)
            || !is_array($backups) || !is_array($updates) || ($containers !== null && !is_array($containers))) {
            return null;
        }
        if (!self::isTimeOrNull($backups['latest_at'] ?? null) || !is_int($backups['count'] ?? null)
            || !in_array($backups['remote'] ?? null, ['off', 'unknown', 'ok', 'failed'], true)
            || !self::isTimeOrNull($backups['remote_at'] ?? null)) {
            return null;
        }
        if (!(($updates['security'] ?? null) === null || is_int($updates['security']))
            || !self::isTimeOrNull($updates['security_since'] ?? null)
            || !is_bool($updates['reboot_required'] ?? null) || !self::isTimeOrNull($updates['reboot_since'] ?? null)) {
            return null;
        }

        return [
            'written_at' => $data['written_at'],
            'backups'    => [
                'latest_at' => $backups['latest_at'] ?? null,
                'count'     => max(0, $backups['count']),
                'remote'    => $backups['remote'],
                'remote_at' => $backups['remote_at'] ?? null,
            ],
            'containers' => $containers === null ? null : self::containers($containers),
            'updates'    => [
                'security'        => $updates['security'] ?? null,
                'security_since'  => $updates['security_since'] ?? null,
                'reboot_required' => $updates['reboot_required'],
                'reboot_since'    => $updates['reboot_since'] ?? null,
            ],
        ];
    }

    /**
     * @description The containers with a valid service name (CheckResult::SAFE_STRING), state and
     *   health (lower case word, empty = no health check), at most MAX_CONTAINERS.
     * @param array<int|string, mixed> $list Decoded list.
     * @return array<int, array{service: string, state: string, health: string}>
     */
    private static function containers(array $list): array
    {
        $kept = [];
        foreach ($list as $item) {
            if (!is_array($item) || !is_string($item['service'] ?? null) || !preg_match(CheckResult::SAFE_STRING, $item['service'])
                || !is_string($item['state'] ?? null) || !is_string($item['health'] ?? '')) {
                continue;
            }
            $kept[] = [
                'service' => $item['service'],
                'state'   => strtolower($item['state']),
                'health'  => strtolower((string) ($item['health'] ?? '')),
            ];
            if (count($kept) >= self::MAX_CONTAINERS) {
                break;
            }
        }

        return $kept;
    }

    /**
     * @description A unix time (a positive integer).
     * @param mixed $value Value.
     * @return bool
     */
    private static function isTime(mixed $value): bool
    {
        return is_int($value) && $value > 0;
    }

    /**
     * @description A unix time or null (unknown).
     * @param mixed $value Value.
     * @return bool
     */
    private static function isTimeOrNull(mixed $value): bool
    {
        return $value === null || self::isTime($value);
    }

    /**
     * @description Whole hours / days from a unix time until now (0 for a time in the future).
     * @param int $time Unix time.
     * @param int $unit Seconds of the unit (3600, 86400).
     * @return int
     */
    public static function ageIn(int $time, int $unit): int
    {
        return intdiv(max(0, now()->getTimestamp() - $time), $unit);
    }
}
