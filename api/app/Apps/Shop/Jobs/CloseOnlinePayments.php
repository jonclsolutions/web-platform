<?php

/**
 * @file CloseOnlinePayments.php
 * @path app/Apps/Shop/Jobs/CloseOnlinePayments.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Closes the payment pages of an order that was canceled, paid in another way or has another amount now, so that nobody
 *   pays it. Runs in the queue - the administration does not wait for the gateway.
 * @dependencies OnlinePayments, ShopOrder (sends it here)
 */

namespace App\Apps\Shop\Jobs;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPayment;
use App\Apps\Shop\Services\OnlinePayments;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class CloseOnlinePayments implements ShouldQueue
{
    use Queueable;

    /** @var int The gateway may not answer for a while. */
    public int $tries = 5;

    /** @var array<int, int> Seconds between the attempts. */
    public array $backoff = [30, 120, 600, 1800];

    /**
     * @param int $orderId Id of the order.
     */
    public function __construct(public int $orderId)
    {
    }

    /**
     * @description Closes the pages that are still open.
     * @param OnlinePayments $payments Service.
     * @return void
     */
    public function handle(OnlinePayments $payments): void
    {
        ShopOrder::withTrashed()->find($this->orderId)?->payments()->where('status', ShopPayment::OPEN)->get()
            ->each(fn (ShopPayment $payment) => $payments->close($payment));
    }
}
