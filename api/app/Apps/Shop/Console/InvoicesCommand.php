<?php

/**
 * @file InvoicesCommand.php
 * @path app/Apps/Shop/Console/InvoicesCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Issues the documents that could not be issued at once and sends the ones that did not go with an e-mail about the order. Keeps the
 *   exchange rate of today and hands the documents over to the accounting.
 * @dependencies Invoicing, InvoiceDelivery, ExchangeRates, Accounting
 */

namespace App\Apps\Shop\Console;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Services\Accounting\Accounting;
use App\Apps\Shop\Services\InvoiceDelivery;
use App\Apps\Shop\Services\Invoicing;
use App\Apps\Shop\Support\ExchangeRates;
use App\Apps\Shop\Support\InvoiceSettings;
use Illuminate\Console\Command;

class InvoicesCommand extends Command
{
    /** @var int Days back an order is looked at again after its last change. */
    private const DAYS = 14;

    /** @var string Signature of the command. */
    protected $signature = 'shop:invoices';

    /** @var string Description of the command. */
    protected $description = 'Issues the missing invoices of the e-shop and sends or hands over the waiting ones.';

    /**
     * @description Runs all steps.
     * @param InvoiceDelivery $delivery E-mails.
     * @param Accounting $accounting Handover to the accounting.
     * @return int Exit code.
     */
    public function handle(InvoiceDelivery $delivery, Accounting $accounting): int
    {
        ExchangeRates::refresh();
        if (InvoiceSettings::current()->isAutomatic()) {
            ShopOrder::withTrashed()->where('updated_at', '>=', now()->subDays(self::DAYS))->whereNull('anonymized_at')->orderBy('id')
                ->chunkById(200, fn ($orders) => $orders->each(fn (ShopOrder $order) => Invoicing::follow($order->id, true)));
        }
        $this->info("Sent: {$delivery->sendWaiting()}, handed over: {$accounting->run()}.");

        return self::SUCCESS;
    }
}
