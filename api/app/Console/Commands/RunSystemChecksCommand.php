<?php
/**
 * @file RunSystemChecksCommand.php
 * @path app/Console/Commands/RunSystemChecksCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description `php artisan system:check` - runs the system checks of the installation
 *   (SystemStatus::run(), trigger `schedule`), stores the run for Core → Stav systému, sends the
 *   problem / resolved e-mails and prints one line per check. Scheduled every
 *   `system_status.interval_minutes` (routes/console.php); also usable on the server by hand.
 * @note Prints only the state and the code of every check - the same safe data as the page.
 * @note Exit code: 0 = no check failed, 1 = at least one failed (usable in a script).
 * @note `--manual`: the run is shown as started by hand (deploy.sh report-to sends the first report
 *   of a newly connected server with it).
 * @dependencies SystemStatus
 */

namespace App\Console\Commands;

use App\Models\Core\CoreSystemCheck;
use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemStatus;
use Illuminate\Console\Command;

class RunSystemChecksCommand extends Command
{
    /**
     * @description Name and signature of the Artisan command.
     * @var string
     */
    protected $signature = 'system:check {--manual : A run started by a person (deploy.sh report-to), shown as "by hand"}';

    /**
     * @description Short description shown by `php artisan list`.
     * @var string
     */
    protected $description = 'Runs the system checks of the installation and stores the result (Core → Stav systému).';

    /**
     * @description Runs the checks and prints the result.
     * @param SystemStatus $status Runner of the checks.
     * @return int Exit code (0 = no failure).
     */
    public function handle(SystemStatus $status): int
    {
        $run = $status->run($this->option('manual') ? CoreSystemCheck::TRIGGER_MANUAL : CoreSystemCheck::TRIGGER_SCHEDULE);
        foreach ($run->checks as $check) {
            $this->line(sprintf('%-5s %-14s %s', strtoupper($check['status']), $check['key'], $check['code']));
        }
        $this->line("Overall: {$run->status} ({$run->duration_ms} ms)");

        return $run->status === CheckResult::FAIL ? self::FAILURE : self::SUCCESS;
    }
}
