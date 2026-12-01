<?php

/**
 * @file HostChecksTest.php
 * @path api/tests/Unit/Core/HostChecksTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the system checks reading the state of the host (status/host.json of
 *   deploy.sh host-status): the reader (format 1 only, every value checked, a damaged file never
 *   throws) and the checks host_status, backups, containers and system_updates with every result
 *   they can give.
 * @dependencies
 * - Tests\TestCase; a temporary file as config system_status.host_status_file; now 2026-12-02
 *   12:00:00 UTC (travelTo).
 */

namespace Tests\Unit\Core;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\Checks\BackupsCheck;
use App\Support\SystemStatus\Checks\ContainersCheck;
use App\Support\SystemStatus\Checks\HostStatusCheck;
use App\Support\SystemStatus\Checks\SystemUpdatesCheck;
use App\Support\SystemStatus\HostStatus;
use App\Support\SystemStatus\SystemCheck;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * @description App\Support\SystemStatus\HostStatus and Checks\{HostStatus,Backups,Containers,SystemUpdates}Check.
 */
class HostChecksTest extends TestCase
{
    /** @var string Temporary host status file. */
    private string $file;

    /** @var int Now (unix seconds). */
    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $this->now = now()->getTimestamp();
        $this->file = sys_get_temp_dir() . '/host-' . bin2hex(random_bytes(6)) . '.json';
        config(['system_status.host_status_file' => $this->file]);
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
        parent::tearDown();
    }

    /**
     * @description Writes a host status: a healthy host of format 1 with the given parts replaced.
     * @param array<string, mixed> $changes Top-level keys to replace (merged one level deep).
     * @return void
     */
    private function host(array $changes = []): void
    {
        $data = [
            'format'     => 1,
            'written_at' => $this->now - 120,
            'release'    => '2026.12.2',
            'backups'    => ['latest_at' => $this->now - 9 * 3600, 'count' => 8, 'remote' => 'ok', 'remote_at' => $this->now - 9 * 3600],
            'containers' => [
                ['service' => 'app', 'state' => 'running', 'health' => 'healthy'],
                ['service' => 'db', 'state' => 'running', 'health' => 'healthy'],
                ['service' => 'proxy', 'state' => 'running', 'health' => ''],
            ],
            'updates'    => ['security' => 0, 'security_since' => null, 'reboot_required' => false, 'reboot_since' => null],
        ];
        foreach ($changes as $key => $value) {
            $data[$key] = is_array($value) && is_array($data[$key] ?? null) && !array_is_list($value) ? $value + $data[$key] : $value;
        }
        file_put_contents($this->file, json_encode($data));
    }

    /**
     * @description Asserts the state, the code and the values of a check.
     * @param SystemCheck $check Check.
     * @param string $status Expected state.
     * @param string $code Expected code.
     * @param array<string, mixed> $values Expected values.
     * @return void
     */
    private function assertCheck(SystemCheck $check, string $status, string $code, array $values = []): void
    {
        $result = $check->run();
        $this->assertSame([$status, $code, $values], [$result->status, $result->code, $result->values]);
    }

    /**
     * @description The reader: no file / no path = missing; anything but a host status of format 1
     *   (not JSON, another format, a missing part, a wrong type, a time that is not positive) =
     *   invalid; a valid file keeps only the parts of the checks - containers with an unsafe name or
     *   a wrong type dropped, the state / health in lower case, at most 20.
     * @input no file; path ''; 'nope'; format 2; no backups; count '8'; remote 'maybe'; security
     *   '1'; reboot_required 'no'; written_at 0; containers 'x'; a valid file with containers
     *   [unsafe name, state 5, 'Running'/'Healthy', no health] and one with 25 containers.
     * @output missing ×2; invalid ×9; the parsed host with 2 containers (health '' when absent);
     *   20 containers.
     */
    public function test_the_reader_takes_only_a_valid_host_status(): void
    {
        $this->assertSame(HostStatus::MISSING, HostStatus::read());
        config(['system_status.host_status_file' => '']);
        $this->assertSame(HostStatus::MISSING, HostStatus::read());
        config(['system_status.host_status_file' => $this->file]);

        file_put_contents($this->file, 'nope');
        $this->assertSame(HostStatus::INVALID, HostStatus::read());
        $broken = [
            ['format' => 2],
            ['backups' => null],
            ['backups' => ['count' => '8']],
            ['backups' => ['remote' => 'maybe']],
            ['updates' => ['security' => '1']],
            ['updates' => ['reboot_required' => 'no']],
            ['written_at' => 0],
            ['containers' => 'x'],
        ];
        foreach ($broken as $changes) {
            $this->host($changes);
            $this->assertSame(HostStatus::INVALID, HostStatus::read(), json_encode($changes));
        }

        $this->host(['containers' => [
            ['service' => '../etc', 'state' => 'running', 'health' => ''],
            ['service' => 'app', 'state' => 5],
            ['service' => 'queue', 'state' => 'Running', 'health' => 'Healthy'],
            ['service' => 'redis', 'state' => 'running'],
            'x',
        ]]);
        $host = HostStatus::read();
        $this->assertIsArray($host);
        $this->assertSame($this->now - 120, $host['written_at']);
        $this->assertSame([
            ['service' => 'queue', 'state' => 'running', 'health' => 'healthy'],
            ['service' => 'redis', 'state' => 'running', 'health' => ''],
        ], $host['containers']);
        $this->assertSame(['latest_at' => $this->now - 9 * 3600, 'count' => 8, 'remote' => 'ok', 'remote_at' => $this->now - 9 * 3600], $host['backups']);

        $this->host(['containers' => array_fill(0, 25, ['service' => 'app', 'state' => 'running', 'health' => ''])]);
        $this->assertCount(HostStatus::MAX_CONTAINERS, HostStatus::read()['containers']);
        $this->assertSame(0, HostStatus::ageIn($this->now + 600, 60));
    }

    /**
     * @description host_status: missing = warn (a local copy too), invalid = warn, written within
     *   30 min = ok with its age, older = warn stale.
     * @input no file; 'nope'; written 2 min ago; 30 min; 31 min.
     * @output warn missing; warn invalid; ok {minutes 2}; ok {minutes 30}; warn stale {minutes 31}.
     */
    public function test_host_status(): void
    {
        $check = new HostStatusCheck();
        $this->assertSame('host_status', $check->key());
        $this->assertCheck($check, 'warn', 'missing');
        file_put_contents($this->file, 'nope');
        $this->assertCheck($check, 'warn', 'invalid');

        $this->host();
        $this->assertCheck($check, 'ok', 'ok', ['minutes' => 2]);
        $this->host(['written_at' => $this->now - 30 * 60]);
        $this->assertCheck($check, 'ok', 'ok', ['minutes' => 30]);
        $this->host(['written_at' => $this->now - 31 * 60]);
        $this->assertCheck($check, 'warn', 'stale', ['minutes' => 31]);
    }

    /**
     * @description backups: without the host status skip; no backup = fail; the newest older than
     *   26 h = fail; a copy outside that failed / is older than 26 h / has no time = warn; no copy
     *   outside set up, or none made yet = ok with its own code; a fresh copy = ok.
     * @input no file; latest null; count 0; 27 h; remote failed; remote ok 30 h ago; remote ok
     *   without time; remote off; remote unknown; healthy (9 h, copy 9 h).
     * @output skip no_host_status; fail none ×2; fail old {27, 8}; warn remote_failed; warn
     *   remote_old {remote_hours 30}; warn remote_old; ok local_only; ok remote_pending; ok ok
     *   {hours 9, count 8, remote_hours 9}.
     */
    public function test_backups(): void
    {
        $check = new BackupsCheck();
        $this->assertSame('backups', $check->key());
        $this->assertCheck($check, 'skip', 'no_host_status');

        $this->host(['backups' => ['latest_at' => null, 'count' => 0]]);
        $this->assertCheck($check, 'fail', 'none');
        $this->host(['backups' => ['count' => 0]]);
        $this->assertCheck($check, 'fail', 'none');
        $this->host(['backups' => ['latest_at' => $this->now - 27 * 3600]]);
        $this->assertCheck($check, 'fail', 'old', ['hours' => 27, 'count' => 8]);

        $local = ['hours' => 9, 'count' => 8];
        $this->host(['backups' => ['remote' => 'failed']]);
        $this->assertCheck($check, 'warn', 'remote_failed', $local);
        $this->host(['backups' => ['remote_at' => $this->now - 30 * 3600]]);
        $this->assertCheck($check, 'warn', 'remote_old', $local + ['remote_hours' => 30]);
        $this->host(['backups' => ['remote_at' => null]]);
        $this->assertCheck($check, 'warn', 'remote_old', $local);
        $this->host(['backups' => ['remote' => 'off', 'remote_at' => null]]);
        $this->assertCheck($check, 'ok', 'local_only', $local);
        $this->host(['backups' => ['remote' => 'unknown', 'remote_at' => null]]);
        $this->assertCheck($check, 'ok', 'remote_pending', $local);
        $this->host();
        $this->assertCheck($check, 'ok', 'ok', $local + ['remote_hours' => 9]);
    }

    /**
     * @description containers: without the host status skip; Docker did not answer (null) or no
     *   container = warn unknown; a service not running = fail (named, before a failing health);
     *   unhealthy = fail; starting = warn; all running = ok with the counts.
     * @input no file; null; []; db exited + app unhealthy; app unhealthy; app starting; healthy.
     * @output skip; warn unknown ×2; fail stopped {running 2, total 3, db, exited}; fail unhealthy
     *   {app}; warn starting {app}; ok {running 3, total 3}.
     */
    public function test_containers(): void
    {
        $check = new ContainersCheck();
        $this->assertSame('containers', $check->key());
        $this->assertCheck($check, 'skip', 'no_host_status');

        $this->host(['containers' => null]);
        $this->assertCheck($check, 'warn', 'unknown');
        $this->host(['containers' => []]);
        $this->assertCheck($check, 'warn', 'unknown');

        $stack = fn (string $app, string $db = 'running') => ['containers' => [
            ['service' => 'app', 'state' => 'running', 'health' => $app],
            ['service' => 'db', 'state' => $db, 'health' => ''],
            ['service' => 'proxy', 'state' => 'running', 'health' => ''],
        ]];
        $this->host($stack('unhealthy', 'exited'));
        $this->assertCheck($check, 'fail', 'stopped', ['running' => 2, 'total' => 3, 'service' => 'db', 'state' => 'exited']);
        $this->host($stack('unhealthy'));
        $this->assertCheck($check, 'fail', 'unhealthy', ['running' => 3, 'total' => 3, 'service' => 'app']);
        $this->host($stack('starting'));
        $this->assertCheck($check, 'warn', 'starting', ['running' => 3, 'total' => 3, 'service' => 'app']);
        $this->host();
        $this->assertCheck($check, 'ok', 'ok', ['running' => 3, 'total' => 3]);
    }

    /**
     * @description system_updates: without the host status skip; unknown (apt failed) = warn;
     *   security updates waiting over 7 days = warn (also with a restart pending); a restart
     *   required = warn with its days (unknown since = 0); updates waiting up to 7 days = ok
     *   pending; nothing = ok.
     * @input no file; security null; 3 waiting 8 days + reboot; 2 waiting 7 days + reboot 2 days;
     *   reboot without since; 2 waiting 1 day; 1 waiting without since; 0.
     * @output skip; warn unknown; warn security_late {3, 8, true}; warn reboot {2, 2, true}; warn
     *   reboot {0, 0, true}; ok pending {2, 1, false}; ok pending {1, 0, false}; ok ok {0}.
     */
    public function test_system_updates(): void
    {
        $check = new SystemUpdatesCheck();
        $this->assertSame('system_updates', $check->key());
        $this->assertCheck($check, 'skip', 'no_host_status');

        $day = 86400;
        $this->host(['updates' => ['security' => null]]);
        $this->assertCheck($check, 'warn', 'unknown');
        $this->host(['updates' => ['security' => 3, 'security_since' => $this->now - 8 * $day, 'reboot_required' => true, 'reboot_since' => $this->now - $day]]);
        $this->assertCheck($check, 'warn', 'security_late', ['count' => 3, 'days' => 8, 'reboot' => true]);
        $this->host(['updates' => ['security' => 2, 'security_since' => $this->now - 7 * $day, 'reboot_required' => true, 'reboot_since' => $this->now - 2 * $day]]);
        $this->assertCheck($check, 'warn', 'reboot', ['count' => 2, 'days' => 2, 'reboot' => true]);
        $this->host(['updates' => ['reboot_required' => true]]);
        $this->assertCheck($check, 'warn', 'reboot', ['count' => 0, 'days' => 0, 'reboot' => true]);
        $this->host(['updates' => ['security' => 2, 'security_since' => $this->now - $day]]);
        $this->assertCheck($check, 'ok', 'pending', ['count' => 2, 'days' => 1, 'reboot' => false]);
        $this->host(['updates' => ['security' => 1]]);
        $this->assertCheck($check, 'ok', 'pending', ['count' => 1, 'days' => 0, 'reboot' => false]);
        $this->host();
        $this->assertCheck($check, 'ok', 'ok', ['count' => 0]);
    }

    /**
     * @description The values of the host checks pass the safe values of a result (sent to the
     *   central installation and shown on the page).
     * @input CheckResult::values of a stopped container.
     * @output unchanged.
     */
    public function test_the_values_are_safe(): void
    {
        $values = ['running' => 5, 'total' => 6, 'service' => 'scheduler', 'state' => 'restarting'];
        $this->assertSame($values, CheckResult::values($values));
    }
}
