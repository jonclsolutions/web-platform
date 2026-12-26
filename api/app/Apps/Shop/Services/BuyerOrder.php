<?php

/**
 * @file BuyerOrder.php
 * @path app/Apps/Shop/Services/BuyerOrder.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description What the buyer can do with the order on its page: cancel it before the shop starts to prepare it, and choose another payment
 *   while the order waits for the money.
 * @dependencies OrderProgress, OnlinePayments, OnlineRefunds, OrderTotals.
 * @note Whoever wants to cancel later withdraws from the contract (ShopWithdrawalController) - that right stays untouched.
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Mail\ShopNewOrder;
use App\Apps\Shop\Mail\ShopOrderConfirmation;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPayment;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\OrderTotals;
use App\Traits\LogsActivity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class BuyerOrder
{
    use LogsActivity;

    /** @description States the buyer can cancel in; once the goods are being prepared, only the shop can. */
    private const CANCELABLE = ['pending', 'confirmed'];

    /** @param OnlinePayments $payments Payment pages. @param OnlineRefunds $refunds Returned money. */
    public function __construct(private readonly OnlinePayments $payments, private readonly OnlineRefunds $refunds) {}

    /**
     * @description Whether the buyer can cancel the order now.
     * @param ShopOrder $order The order.
     * @return bool
     */
    public static function canCancel(ShopOrder $order): bool
    {
        return in_array($order->status, self::CANCELABLE, true) && !$order->shipments()->exists() && !OrderProgress::isWithdrawn($order)
            && !$order->payments()->where('status', ShopPayment::PROCESSING)->exists();
    }

    /**
     * @description Cancels the order: the goods go back to the stock, the coupon can be used again and money paid online goes back at once. Money
     *   paid in another way (or refused by the gateway) waits for the shop among the orders to settle.
     * @param ShopOrder $order The order.
     * @return bool False = it cannot be canceled (any more): it is being prepared, or it has just been paid.
     */
    public function cancel(ShopOrder $order): bool
    {
        if (!self::canCancel($order) || ($order->payment_status !== 'paid' && !$this->payments->closeBeforeCancel($order))) {
            return false;
        }
        $canceled = DB::transaction(function () use ($order) {
            $locked = ShopOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            // The shop may have been faster, or the money may have just come.
            if (!self::canCancel($locked) || $locked->payment_status !== $order->payment_status) {
                return null;
            }
            $locked->update(['canceled_by_buyer_at' => now()]);

            return OrderProgress::advance($locked->id, OrderProgress::CANCEL);
        });
        if (!$canceled) {
            return false;
        }
        $canceled->customer?->recalculateTotalSpent();
        $this->log('update', "Order {$canceled->order_number}: canceled by the buyer.", $canceled);
        $this->returnMoney($canceled);
        $this->mail($canceled);

        return true;
    }

    /**
     * @description Returns the money of the online payments of a canceled order.
     * @param ShopOrder $order The canceled order.
     * @return void
     */
    private function returnMoney(ShopOrder $order): void
    {
        foreach ($order->payments()->get()->filter(fn (ShopPayment $payment) => $payment->refundable() > 0) as $payment) {
            try {
                $amount = $payment->refundable();
                $this->refunds->refund($payment, $amount, 'Canceled by the buyer');
                $this->log('payment_refund', "Returned online after the cancellation by the buyer: {$amount} {$payment->currency} of order {$order->order_number}.", $order);
            } catch (\Throwable $e) {
                report($e); // the order stays paid and waits among the ones to settle
                $this->log('error', "The money of the canceled order {$order->order_number} could not be returned online. Return it in the detail of the order.", $order);
            }
        }
    }

    /**
     * @description Confirms the cancellation to the buyer and tells the shop when it wants to know about its orders.
     * @param ShopOrder $order The canceled order.
     * @return void
     */
    private function mail(ShopOrder $order): void
    {
        try {
            OrderProgress::notify($order, OrderProgress::CANCEL);
            if ($shop = ShopSiteSetting::first()?->new_order_email) {
                Mail::to($shop)->queue(new ShopNewOrder($order, true));
            }
        } catch (\Throwable $e) {
            report($e);
            $this->log('error', "Failed to send the e-mail about order {$order->order_number}: " . $e->getMessage(), $order);
        }
    }

    /**
     * @description Sends the buyer the order as it is after the change: another payment means another price and other payment details.
     * @param ShopOrder $order The changed order.
     * @return void
     */
    private function mailChange(ShopOrder $order): void
    {
        $to = $order->contact()['email'] ?? null;
        try {
            if ($to) {
                Mail::to($to)->queue(new ShopOrderConfirmation($order, true));
            }
        } catch (\Throwable $e) {
            report($e);
            $this->log('error', "Failed to send the e-mail about the changed payment of order {$order->order_number}: " . $e->getMessage(), $order);
        }
    }

    /**
     * @description Other payments the buyer can choose while the order waits for the money.
     * @param ShopOrder $order The order.
     * @return array<int, array{id: int, name: string, fee: float, total: float}> [] = the payment cannot be changed.
     */
    public static function paymentChoices(ShopOrder $order): array
    {
        // Not for ever: goods would be held by changing the payment again and again.
        $days = UnpaidOrders::deadlines()['cancel'] ?: UnpaidOrders::HELD_DAYS;
        if (!in_array($order->status, self::CANCELABLE, true) || $order->shipments()->exists() || !in_array($order->payment_status, UnpaidOrders::WAITING_ONLINE, true) || $order->created_at->lt(now()->subDays($days))
            || OrderProgress::isWithdrawn($order) || $order->payments()->where('status', ShopPayment::PROCESSING)->exists()) {
            return [];
        }

        return ShopPaymentMethod::offered()
            ->filter(fn (ShopPaymentMethod $method) => $method->id !== (int) $order->payment_method_id && $method->availableIn((string) $order->currency)
                && $order->shippingMethod?->allowsPayment($method, (string) $order->currency))
            ->map(fn (ShopPaymentMethod $method) => ['method' => $method, 'totals' => self::totalsWith($order, $method)])
            ->filter(fn (array $choice) => $choice['method']->takes($choice['totals']['final_amount'], (string) $order->currency))
            ->map(fn (array $choice) => [
                'id' => $choice['method']->id, 'name' => (string) $choice['method']->textIn('name', $order->lang),
                'fee' => $choice['totals']['payment_fee'], 'total' => $choice['totals']['final_amount'],
            ])->values()->all();
    }

    /**
     * @description Amounts of the order with another payment; the goods, the discount and the shipping keep their agreed prices.
     * @param ShopOrder $order The order.
     * @param ShopPaymentMethod $method The other payment.
     * @return array<string, float> OrderTotals::of().
     */
    private static function totalsWith(ShopOrder $order, ShopPaymentMethod $method): array
    {
        return OrderTotals::of($order->pricedLines(), (float) $order->discount_amount, (float) $order->shipping_amount, $method->feeWith($order->shippingMethod, (string) $order->currency), $method->rounds((string) $order->currency));
    }

    /**
     * @description Changes the payment of the order; an open payment page is closed first, so the order cannot be paid twice.
     * @param ShopOrder $order The order.
     * @param int $methodId Chosen payment, one of paymentChoices().
     * @return bool False = it is not possible (any more).
     */
    public function changePayment(ShopOrder $order, int $methodId): bool
    {
        // The same lock as opening of the payment page (OnlinePayments::start()).
        return Cache::lock("shop-pay:{$order->id}", 90)->block(30, function () use ($order, $methodId) {
            $offers = fn (ShopOrder $asked) => in_array($methodId, array_column(self::paymentChoices($asked), 'id'), true);
            if (!$offers($order) || !$this->payments->closeBeforeCancel($order)) {
                return false;
            }
            $changed = DB::transaction(function () use ($order, $methodId, $offers) {
                $locked = ShopOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
                if (!$offers($locked)) {
                    return null;
                }
                $locked->update(['payment_method_id' => $methodId, 'payment_status' => 'pending', 'payment_method_changed_at' => now(), 'payment_reminder_sent_at' => null]
                    + self::totalsWith($locked, ShopPaymentMethod::findOrFail($methodId)));

                return $locked;
            });
            if (!$changed) {
                return false;
            }
            $this->log('update', "Order {$changed->order_number}: the buyer chose another payment ({$changed->fresh()->paymentMethod?->code}).", $changed);
            $this->mailChange($changed->fresh());

            return true;
        });
    }

    /**
     * @description Entry of the log of the e-shop, without personal data.
     * @param string $event Event type.
     * @param string $text Text.
     * @param ShopOrder $order The order.
     * @return void
     */
    private function log(string $event, string $text, ShopOrder $order): void
    {
        $this->logAction(request(), ShopLog::class, $event, 'ShopOrder', $text, $order->id, 'ShopOrder', ['key', ...ShopOrder::AUDIT_MASKED]);
    }
}
