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
 *   the problem / resolved e-mails (SystemStatusAlerts) and the runs older than `retention_days`
 *   deleted.
 * @note Called every 10 minutes by `system:check` (scheduler) and by the sysadmin button
 *   "Zkontrolovat teď" (CoreSystemStatusController). When the database itself is down nothing can
 *   be stored - the run throws and the scheduler logs it (the page then shows the age of the last
 *   run, the Core badge marks the checks as stopped after `stale_after_minutes`).
 * @dependencies SystemCheck implementations, CoreSystemCheck, SystemStatusAlerts
 */

namespace App\Support\SystemStatus;

use App\Models\Core\CoreSystemCheck;
use Illuminate\Support\Facades\Log;

final class SystemStatus
{
    /**
     * @param SystemStatusAlerts $alerts E-mails of the problems.
     */
    public function __construct(private readonly SystemStatusAlerts $alerts)
    {
    }

    /**
     * @description Runs every check, stores the run, sends the e-mails and prunes the history.
     * @param string $trigger CoreSystemCheck::TRIGGER_SCHEDULE or TRIGGER_MANUAL.
     * @return CoreSystemCheck The stored run.
     */
    public function run(string $trigger): CoreSystemCheck
    {
        $start = hrtime(true);
        $results = array_map(fn (SystemCheck $check) => $this->runOne($check), self::checks());

        $previous = CoreSystemCheck::query()->orderByDesc('id')->first();
        $run = CoreSystemCheck::create([
            'status'      => CheckResult::worst(array_column($results, 'status')),
            'trigger'     => $trigger,
            'checks'      => $results,
            'open_alerts' => [],
            'duration_ms' => (int) round((hrtime(true) - $start) / 1_000_000),
        ]);

        $this->alerts->process($run, $previous);
        self::prune();

        return $run;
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
