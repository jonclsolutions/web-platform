<?php
/**
 * @file SystemStatus.php
 * @path app/Support/SystemStatus/SystemStatus.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Runs the system checks of the installation (config system_status.checks) and keeps
 *   their history: every check in turn, each one timed and isolated (an unexpected exception is a
 *   `fail` / `crashed` result of that check only - its message goes nowhere, the server log gets
 *   the class of the error, never Core → Logs - see log()), the run stored in core_system_checks,
 *   the problem / resolved e-mails (SystemStatusAlerts), the checks depending on them run again
 *   (RecheckedAfterRun), the report to the central installation (StatusReporter, when
 *   STATUS_REPORT_* is set) and the runs older than `retention_days` deleted.
 * @note Called every 10 minutes by `system:check` (scheduler), by the sysadmin button
 *   "Zkontrolovat teď" (CoreSystemStatusController) and by the queue worker when the scheduler has
 *   stopped (SystemStatusWatchdog). When the database itself is down nothing can
 *   be stored - the run throws and the scheduler logs it (the page then shows the age of the last
 *   run, the Core badge marks the checks as stopped after `stale_after_minutes`).
 * @note Runs at the same time (the button, the scheduler, the worker) check in parallel but store
 *   their results and send their e-mails one after another (serialized()), so no e-mail is lost.
 * @dependencies SystemCheck implementations, CoreSystemCheck, SystemStatusAlerts, StatusReporter
 */

namespace App\Support\SystemStatus;

use App\Models\Core\CoreSystemCheck;
use App\Support\SystemStatus\Checks\ReportCheck;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class SystemStatus
{
    /** @description Cache lock of storing a run and sending its e-mails (serialized()). */
    public const RUN_LOCK = 'system-status:run';

    /** @description The lock is released after this many seconds even if the process dies. */
    public const RUN_LOCK_SECONDS = 120;

    /** @description Longest wait for the lock (seconds). */
    public const RUN_LOCK_WAIT = 60;

    /**
     * @param SystemStatusAlerts $alerts E-mails of the problems.
     * @param StatusReporter $reporter Report of the run to the central installation.
     */
    public function __construct(
        private readonly SystemStatusAlerts $alerts,
        private readonly StatusReporter $reporter,
    ) {
    }

    /**
     * @description Runs every check, stores the run, sends the e-mails, runs again the checks
     *   that depend on them, sends the report to the central installation (the report check runs
     *   again after it) and prunes the history.
     * @param string $trigger CoreSystemCheck::TRIGGER_SCHEDULE, TRIGGER_MANUAL or TRIGGER_WATCHDOG.
     * @return CoreSystemCheck The stored run.
     */
    public function run(string $trigger): CoreSystemCheck
    {
        $start = hrtime(true);
        $checks = self::checks();
        $results = array_map(fn (SystemCheck $check) => $this->runOne($check), $checks);
        $duration = (int) round((hrtime(true) - $start) / 1_000_000);

        $run = self::serialized(function () use ($trigger, $checks, $results, $duration): CoreSystemCheck {
            $previous = CoreSystemCheck::query()->orderByDesc('id')->first();
            $run = CoreSystemCheck::create([
                'status'      => CheckResult::worst(array_column($results, 'status')),
                'trigger'     => $trigger,
                'checks'      => $results,
                // the alert state goes on even if sending the e-mails crashes (SystemStatusAlerts)
                'open_alerts' => $previous?->open_alerts ?? [],
                'duration_ms' => $duration,
            ]);

            $this->alerts->process($run, $previous);

            return $run;
        });
        // the state after the e-mails (MailCheck) - also what the report sends
        $this->recheck($run, $checks, fn (SystemCheck $check) => !$check instanceof ReportCheck);
        if (StatusReporter::configured()) {
            $this->reporter->send($run);
        }
        $this->recheck($run, $checks, fn (SystemCheck $check) => $check instanceof ReportCheck);
        self::prune();

        return $run;
    }

    /**
     * @description Stores a run and sends its e-mails one run at a time (a cache lock): two runs
     *   at once (the button and the scheduler, the scheduler and the worker) would both start from
     *   the same alert state - one would open a problem, the other store a state without it, and
     *   the resolved e-mail of that problem would be lost. With the lock the second run starts from
     *   the state of the first. The checks themselves run before, in parallel. When the lock
     *   cannot be had (the cache is down, another run holds it RUN_LOCK_WAIT seconds) the run is
     *   stored anyway - better an e-mail twice than never.
     * @param \Closure(): CoreSystemCheck $store Stores the run and sends its e-mails.
     * @return CoreSystemCheck
     */
    private static function serialized(\Closure $store): CoreSystemCheck
    {
        $lock = null;
        try {
            $lock = Cache::lock(self::RUN_LOCK, self::RUN_LOCK_SECONDS);
            $lock->block(self::RUN_LOCK_WAIT);
        } catch (LockTimeoutException) {
            $lock = null;
            self::log('System checks: another run held the lock too long - the run is stored without it.');
        } catch (\Throwable) {
            $lock = null;
        }

        try {
            return $store();
        } finally {
            try {
                $lock?->release();
            } catch (\Throwable) {
                // the lock expires by itself
            }
        }
    }

    /**
     * @description The configured checks, created by the container (a test may replace one).
     * @return array<int, SystemCheck>
     */
    public static function checks(): array
    {
        return array_values(array_filter(
            array_map(fn (string $class) => app($class), (array) config('system_status.checks', [])),
            fn ($check) => $check instanceof SystemCheck
        ));
    }

    /**
     * @description Deletes the runs older than `retention_days`.
     * @return int Deleted runs.
     */
    public static function prune(): int
    {
        return CoreSystemCheck::query()
            ->where('created_at', '<', now()->subDays(max(1, (int) config('system_status.retention_days'))))
            ->delete();
    }

    /**
     * @description Writes a warning of the system status to the server log only - the log
     *   channels of the stack without `database`, so nothing about the state of the installation
     *   gets into Core → Logs, which accounts without the sysadmin role may read.
     * @param string $message Message (never an error text, a path or a secret).
     * @return void
     */
    public static function log(string $message): void
    {
        $channels = array_values(array_diff((array) config('logging.channels.stack.channels', []), ['database']));
        Log::stack($channels !== [] ? $channels : ['single'])->warning($message);
    }

    /**
     * @description Runs again the checks that depend on what the run did after the checks
     *   (RecheckedAfterRun: the alert e-mails, the report) and stores their new results and the new
     *   overall state - only when something changed. Such a check never fails, so the e-mails of the
     *   run stay right.
     * @param CoreSystemCheck $run The stored run.
     * @param array<int, SystemCheck> $checks The checks of the run (same order as its results).
     * @param \Closure(SystemCheck): bool $which Which of the marked checks to run now.
     * @return void
     */
    private function recheck(CoreSystemCheck $run, array $checks, \Closure $which): void
    {
        $results = $run->checks ?? [];
        $changed = false;
        foreach ($checks as $index => $check) {
            if (!$check instanceof RecheckedAfterRun || !isset($results[$index]) || !$which($check)) {
                continue;
            }
            $fresh = $this->runOne($check);
            if ($fresh !== $results[$index]) {
                $results[$index] = $fresh;
                $changed = true;
            }
        }
        if ($changed) {
            $run->checks = $results;
            $run->status = CheckResult::worst(array_column($results, 'status'));
            $run->save();
        }
    }

    /**
     * @description Runs one check in isolation (see the class description).
     * @param SystemCheck $check The check.
     * @return array{key: string, status: string, code: string, values: array<string, int|float|bool|string>}
     */
    private function runOne(SystemCheck $check): array
    {
        try {
            $result = $check->run();
        } catch (\Throwable $e) {
            self::log("System check '{$check->key()}' crashed (" . get_class($e) . ').');
            $result = CheckResult::fail('crashed');
        }

        return $result->toArray($check->key());
    }
}
