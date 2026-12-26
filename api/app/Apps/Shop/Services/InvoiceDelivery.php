<?php

/**
 * @file InvoiceDelivery.php
 * @path app/Apps/Shop/Services/InvoiceDelivery.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Sends the issued documents to the customers: with the next e-mail about the order, or in one of their own when there is none.
 * @dependencies ShopInvoice, InvoiceSettings, InvoicePdf, ShopInvoiceMail
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Mail\ShopInvoiceMail;
use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Support\InvoicePdf;
use App\Apps\Shop\Support\InvoiceSettings;
use App\Traits\LogsActivity;
use Closure;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Support\Facades\Mail;

final class InvoiceDelivery
{
    use LogsActivity;

    /** @var int Minutes a new document waits for an e-mail about the order it could go with. */
    private const WAITS = 5;

    /**
     * @description Sends an e-mail with the documents the customer has not got yet and marks them as sent.
     * @param ShopOrder $order The order.
     * @param Closure(array<int, int>): void $send Queues the e-mail with the documents of the ids.
     * @return void
     */
    public static function with(ShopOrder $order, Closure $send): void
    {
        $ids = InvoiceSettings::current()->sends() ? ShopInvoice::unsent()->where('order_id', $order->id)->pluck('id')->all() : [];
        $send($ids);
        self::markSent($ids);
    }

    /**
     * @description Attachments of an e-mail; drawn only when the e-mail really leaves.
     * @param array<int, int> $ids Documents.
     * @return array<int, Attachment>
     */
    public static function attachments(array $ids): array
    {
        return ShopInvoice::whereKey($ids)->orderBy('id')->get()
            ->map(fn (ShopInvoice $invoice) => Attachment::fromData(fn () => InvoicePdf::render($invoice), $invoice->fileName())->withMime('application/pdf'))->all();
    }

    /**
     * @description Sends documents in an e-mail of their own.
     * @param ShopOrder $order The order.
     * @param array<int, int> $ids Documents.
     * @return bool False = the order has no address.
     */
    public static function send(ShopOrder $order, array $ids): bool
    {
        $to = $order->contact()['email'] ?? null;
        if (!$to || !$ids) {
            return false;
        }
        Mail::to($to)->queue(new ShopInvoiceMail($order, $ids));
        self::markSent($ids);

        return true;
    }

    /**
     * @description Sends the documents no e-mail about the order took with it (the scheduler).
     * @return int Number of e-mails.
     */
    public function sendWaiting(): int
    {
        $settings = InvoiceSettings::current();
        if (!$settings->sends()) {
            return 0;
        }
        $sent = 0;
        $waiting = ShopInvoice::unsent()->with('order')->where('created_at', '<=', now()->subMinutes(self::WAITS))
            ->when($settings->sendsFrom(), fn ($query, $from) => $query->where('created_at', '>=', $from))->orderBy('id')->limit(200)->get()->groupBy('order_id');
        foreach ($waiting as $documents) {
            $order = $documents->first()->order;
            try {
                $done = !$order->anonymized_at && self::send($order, $documents->modelKeys());
                // Without an address there is nobody to wait for.
                $done ? $sent++ : self::markSent($documents->modelKeys());
            } catch (\Throwable $e) {
                report($e);
                $this->logAction(request(), ShopLog::class, 'error', 'ShopInvoice', "Failed to send the documents of order {$order->order_number}: " . $e->getMessage(), $order->id, 'ShopOrder', ShopOrder::AUDIT_MASKED);
            }
        }

        return $sent;
    }

    /** @description Marks documents as sent. @param array<int, int> $ids Documents. */
    private static function markSent(array $ids): void
    {
        if ($ids) {
            ShopInvoice::whereKey($ids)->update(['sent_at' => now()]);
        }
    }
}
