<?php
/**
 * @file SendAlertsCommand.php
 * @path app/Apps/JsServers/Console/SendAlertsCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description `php artisan js-servers:alerts` - one evaluation of the e-mails of JS Servery
 *   (ServerAlerts): new problems of the servers (silent, failing checks), the problems that are
 *   gone, the e-mails not delivered before. Scheduled every 5 minutes by the manifest (only where
 *   JS Servery is switched on).
 * @dependencies ServerAlerts
 */

namespace App\Apps\JsServers\Console;

use App\Apps\JsServers\Support\ServerAlerts;
use Illuminate\Console\Command;

class SendAlertsCommand extends Command
{
    protected $signature = 'js-servers:alerts';

    protected $description = 'Send the e-mails about the problems of the servers (JS Servery).';

    /**
     * @description Runs the evaluation and prints the e-mails left undelivered.
     * @param ServerAlerts $alerts The evaluation.
     * @return int Exit code 0.
     */
    public function handle(ServerAlerts $alerts): int
    {
        $undelivered = $alerts->run();
        $this->line($undelivered === null ? 'Another evaluation is running.' : "Undelivered e-mails: {$undelivered}");

        return self::SUCCESS;
    }
}
