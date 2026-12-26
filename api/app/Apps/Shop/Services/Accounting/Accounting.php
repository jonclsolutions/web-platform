<?php

/**
 * @file Accounting.php
 * @path app/Apps/Shop/Services/Accounting/Accounting.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Hands the issued documents over to the accounting program the shop chose. Only the base is ready: no program is connected, so nothing leaves the shop.
 *   Run by the scheduler, so a slow or broken program never stops an order.
 * @dependencies AccountingConnector, ShopInvoice, InvoiceSettings
 */

namespace App\Apps\Shop\Services\Accounting;

use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\InvoiceSettings;
use App\Apps\Shop\Support\ShopFeatures;
use App\Traits\LogsActivity;
use Illuminate\Support\Facades\Cache;

final class Accounting
{
    use LogsActivity;

    /** @var array<int, class-string<AccountingConnector>> Connected programs. None yet - see the notes of AccountingConnector. */
    public const CONNECTORS = [];

    /** @var int Documents of one run. */
    private const BATCH = 50;

    /**
     * @param array<int, class-string<AccountingConnector>> $connectors Programs (another list only in tests).
     */
    public function __construct(private readonly array $connectors = self::CONNECTORS) {}

    /** @description Keys of the connected programs. @return array<int, string> */
    public static function keys(): array
    {
        return array_map(fn (string $class) => $class::key(), self::CONNECTORS);
    }

    /**
     * @description Hands over the documents that wait, the oldest first. After a failure it stops, so their order is kept; the next run tries again.
     * @return int Number of documents.
     */
    public function run(): int
    {
        $settings = InvoiceSettings::current();
        $chosen = ShopSiteSetting::first()?->invoicing['accounting'] ?? null;
        $class = collect($this->connectors)->first(fn (string $connector) => $connector::key() === $chosen);
        $from = ShopSiteSetting::first()?->accounting_from;
        $connector = $class ? app($class) : null;
        if (!$connector || !$from || !ShopFeatures::on(ShopFeatures::INVOICES) || !$connector->isReady($settings)) {
            return 0;
        }
        $done = 0;
        foreach (ShopInvoice::whereNull('accounted_at')->where('created_at', '>=', $from)->orderBy('id')->limit(self::BATCH)->get() as $invoice) {
            try {
                $connector->send($invoice, $settings);
            } catch (\Throwable $e) {
                report($e);
                // Once an hour is enough for the log.
                if (Cache::add('shop:accounting-failed', true, 3600)) {
                    $this->logAction(request(), ShopLog::class, 'error', 'ShopInvoice', "{$invoice->number} could not be handed over to the accounting ({$class::key()}).", $invoice->id, 'ShopInvoice');
                }
                break;
            }
            $invoice->update(['accounted_at' => now()]);
            $done++;
        }

        return $done;
    }
}
