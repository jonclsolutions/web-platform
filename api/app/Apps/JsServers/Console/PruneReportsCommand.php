<?php
/**
 * @file PruneReportsCommand.php
 * @path app/Apps/JsServers/Console/PruneReportsCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description `php artisan js-servers:prune` - deletes the reports of the servers older than
 *   JsServersReport::RETENTION_DAYS (7). Scheduled hourly by the manifest (only where JS Servery is
 *   switched on).
 * @dependencies JsServersReport
 */

namespace App\Apps\JsServers\Console;

use App\Apps\JsServers\Models\JsServersReport;
use Illuminate\Console\Command;

class PruneReportsCommand extends Command
{
    protected $signature = 'js-servers:prune';

    protected $description = 'Delete the reports of the servers older than 7 days (JS Servery).';

    /**
     * @description Deletes the old reports and prints how many.
     * @return int Exit code 0.
     */
    public function handle(): int
    {
        $deleted = JsServersReport::query()
            ->where('received_at', '<', now()->subDays(JsServersReport::RETENTION_DAYS))
            ->delete();
        $this->line("Deleted reports: {$deleted}");

        return self::SUCCESS;
    }
}
