<?php
/**
 * @file RealtimeCheckCommand.php
 * @path app/Console/Commands/RealtimeCheckCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description `php artisan realtime:check` - runs only the system check `realtime` (RealtimeCheck)
 *   and prints its state and code: does the server of the instant updates answer inside the
 *   network and accept the API's signature. Stores nothing (Core → Stav systému keeps its own
 *   runs). Used by the smoke test of deploy.sh; also usable on the server by hand.
 * @note Exit code: 1 only when the signals cannot get through (`unreachable`, `signature`);
 *   switched off, running, or failed sends earlier (`send_errors` - history) = 0.
 * @dependencies RealtimeCheck
 */

namespace App\Console\Commands;

use App\Support\SystemStatus\Checks\RealtimeCheck;
use Illuminate\Console\Command;

class RealtimeCheckCommand extends Command
{
    /**
     * @description Name and signature of the Artisan command.
     * @var string
     */
    protected $signature = 'realtime:check';

    /**
     * @description Description of the command (php artisan list).
     * @var string
     */
    protected $description = 'Checks that the server of the instant updates answers and accepts the signature of the API.';

    /** @description Codes after which no signal reaches the browsers. */
    private const BLOCKING = ['unreachable', 'signature'];

    /**
     * @description Runs the check and prints one line.
     * @param RealtimeCheck $check The system check `realtime`.
     * @return int 0 = the signals can get through (or realtime is off), 1 = they cannot.
     */
    public function handle(RealtimeCheck $check): int
    {
        $result = $check->run();
        $this->line(sprintf('%s realtime %s', strtoupper($result->status), $result->code));

        return in_array($result->code, self::BLOCKING, true) ? self::FAILURE : self::SUCCESS;
    }
}
