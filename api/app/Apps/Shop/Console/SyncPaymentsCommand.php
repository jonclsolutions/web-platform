<?php

/**
 * @file SyncPaymentsCommand.php
 * @path app/Apps/Shop/Console/SyncPaymentsCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description `php artisan shop:sync-payments` - asks the gateway about the online payments it has not said anything about
 *   (OnlinePayments::syncWaiting()). Scheduled every ten minutes (ShopApp::schedule()); safe to run by hand any time.
 * @dependencies OnlinePayments, OnlineRefunds.
 */

namespace App\Apps\Shop\Console;

use App\Apps\Shop\Services\OnlinePayments;
use App\Apps\Shop\Services\OnlineRefunds;
use Illuminate\Console\Command;

class SyncPaymentsCommand extends Command
{
    /** @var string Signature of the command. */
    protected $signature = 'shop:sync-payments';

    /** @var string Description of the command. */
    protected $description = 'Asks the payment gateway about the unfinished online payments of the e-shop.';

    /**
     * @description Runs the check and prints how many payments were found paid.
     * @param OnlinePayments $payments Payments.
     * @param OnlineRefunds $refunds Refunds without an answer are sent again.
     * @return int Exit code.
     */
    public function handle(OnlinePayments $payments, OnlineRefunds $refunds): int
    {
        $refunds->resend();
        $this->info("Found paid: {$payments->syncWaiting()}.");

        return self::SUCCESS;
    }
}
