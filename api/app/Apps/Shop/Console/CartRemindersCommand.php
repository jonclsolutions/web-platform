<?php

/**
 * @file CartRemindersCommand.php
 * @path app/Apps/Shop/Console/CartRemindersCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Sends the reminders of unfinished purchases that are due.
 * @dependencies CartReminders
 */

namespace App\Apps\Shop\Console;

use App\Apps\Shop\Services\CartReminders;
use Illuminate\Console\Command;

class CartRemindersCommand extends Command
{
    /** @var string Signature of the command. */
    protected $signature = 'shop:cart-reminders';

    /** @var string Description of the command. */
    protected $description = 'Sends the reminders of unfinished purchases to the customers who asked for them.';

    /**
     * @description Runs the sending.
     * @param CartReminders $reminders Service.
     * @return int Exit code.
     */
    public function handle(CartReminders $reminders): int
    {
        $this->info("Sent reminders: {$reminders->run()}.");

        return self::SUCCESS;
    }
}
