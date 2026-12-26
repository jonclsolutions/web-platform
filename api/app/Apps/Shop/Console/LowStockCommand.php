<?php

/**
 * @file LowStockCommand.php
 * @path app/Apps/Shop/Console/LowStockCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Looks for goods that are running out and writes to the shop.
 * @dependencies LowStockWatch
 */

namespace App\Apps\Shop\Console;

use App\Apps\Shop\Services\LowStockWatch;
use Illuminate\Console\Command;

class LowStockCommand extends Command
{
    /** @var string Signature of the command. */
    protected $signature = 'shop:low-stock';

    /** @var string Description of the command. */
    protected $description = 'Sends the e-mail about goods of the e-shop that are running out (when it is switched on).';

    /**
     * @description Runs the check.
     * @param LowStockWatch $watch Service.
     * @return int Exit code.
     */
    public function handle(LowStockWatch $watch): int
    {
        $this->info("New goods with low stock: {$watch->run()}.");

        return self::SUCCESS;
    }
}
