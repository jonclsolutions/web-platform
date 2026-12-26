<?php

/**
 * @file OnlineRefunds.php
 * @path app/Apps/Shop/Services/OnlineRefunds.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Returns money of the online payments through the gateway, whole or a part, and keeps the refunds the same as the gateway
 *   has them - also those made in its own administration.
 * @note A refund is written down before it is sent and sent with its own key: when the answer is lost, it is sent again with the same
 *   key and the money is returned once. What the gateway says always wins.
 * @dependencies StripeClient, ShopPayment, ShopPaymentRefund, ShopOrder, ShopLog
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPayment;
use App\Apps\Shop\Models\ShopPaymentRefund;
use App\Apps\Shop\Support\Refusal;
use App\Apps\Shop\Support\StripeClient;
use App\Apps\Shop\Support\StripeException;
use App\Traits\LogsActivity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OnlineRefunds
{
    use LogsActivity;

    /** @description Module of the e-shop log entries. */
    private const LOG_MODULE = 'ShopPayment (Refund)';
    /** @description Hours the gateway surely remembers the key of a request (it does for 24). */
    private const KEY_HOURS = 23;

    /**
     * @description Returns money to the buyer.
     * @param ShopPayment $payment Paid payment.
     * @param float $amount How much.
     * @param string|null $note Internal reason.
     * @return ShopPaymentRefund The refund: succeeded, or pending when the bank works on it or the gateway has not answered.
     * @throws ValidationException The payment was not paid, or not so much is left of it.
     * @throws StripeException The gateway refused it; nothing was returned.
     */
    public function refund(ShopPayment $payment, float $amount, ?string $note = null): ShopPaymentRefund
    {
        return Cache::lock("shop-refund:{$payment->id}", 90)->block(30, function () use ($payment, $amount, $note) {
            $payment = $payment->fresh();
            if ($payment->status !== ShopPayment::PAID || !$payment->intent_id) {
                throw Refusal::because('SHOP_REFUND_IMPOSSIBLE', 'amount', 'This payment cannot be returned.');
            }
            if (StripeClient::minor($amount) < 1 || StripeClient::minor($amount) > StripeClient::minor($payment->amount) - StripeClient::minor($payment->refunded_amount)) {
                throw Refusal::because('SHOP_REFUND_TOO_MUCH', 'amount', 'More than what is left of the payment.');
            }
            $refund = ShopPaymentRefund::create(['payment_id' => $payment->id, 'amount' => $amount, 'note' => $note]);
            // Counted at once: a second refund must not return the same money while the gateway is silent.
            $this->count($payment);
            $this->send($refund, $payment);

            return $refund->fresh();
        });
    }

    /**
     * @description Sends a refund to the gateway.
     * @param ShopPaymentRefund $refund The refund.
     * @param ShopPayment $payment Its payment.
     * @return void
     * @throws StripeException The gateway refused it (without an answer the refund waits for resend()).
     */
    private function send(ShopPaymentRefund $refund, ShopPayment $payment): void
    {
        try {
            $answer = StripeClient::ofShop()->refund((string) $payment->intent_id, StripeClient::minor($refund->amount), "shop-refund-{$payment->id}-{$refund->id}");
        } catch (StripeException $e) {
            if ($e->status === 0 || $e->status >= 500) {
                report($e);

                return;
            }
            $refund->update(['status' => ShopPaymentRefund::FAILED]);
            $this->count($payment);
            throw $e;
        }
        $refund->update(['gateway_refund_id' => $answer['id'] ?? null, 'status' => self::statusOf($answer)]);
        $this->count($payment);
    }

    /**
     * @description Sends again the refunds the gateway did not answer (the scheduler). After the time the gateway remembers the key it is
     *   not safe any more - the refund is marked as failed and the log says to check it.
     * @return void
     */
    public function resend(): void
    {
        foreach (ShopPaymentRefund::with('payment.order')->whereNull('gateway_refund_id')->where('status', ShopPaymentRefund::PENDING)->orderBy('id')->limit(50)->get() as $refund) {
            Cache::lock("shop-refund:{$refund->payment_id}", 90)->get(function () use ($refund) {
                $refund->refresh();
                if ($refund->gateway_refund_id !== null || $refund->status !== ShopPaymentRefund::PENDING) {
                    return;
                }
                if ($refund->created_at->lt(now()->subHours(self::KEY_HOURS))) {
                    $refund->update(['status' => ShopPaymentRefund::FAILED]);
                    $this->sync($refund->payment);
                    $this->log('error', "The gateway did not answer the refund of {$refund->amount} {$refund->payment->currency} of order {$refund->payment->order->order_number}. Check it at the gateway.", $refund->payment);

                    return;
                }
                try {
                    $this->send($refund, $refund->payment);
                } catch (StripeException $e) {
                    report($e);
                }
            });
        }
    }

    /**
     * @description Takes over the refunds of a payment as the gateway has them.
     * @param ShopPayment $payment The payment.
     * @return void
     * @throws StripeException
     */
    public function sync(ShopPayment $payment): void
    {
        if (!$payment->intent_id) {
            return;
        }
        foreach (array_reverse(StripeClient::ofShop()->refunds($payment->intent_id)) as $answer) {
            if (!is_string($answer['id'] ?? null)) {
                continue;
            }
            // A refund sent from here whose answer was lost has its number in the metadata.
            $refund = ShopPaymentRefund::where('gateway_refund_id', $answer['id'])->first()
                ?? ShopPaymentRefund::where('payment_id', $payment->id)->whereNull('gateway_refund_id')->find((int) ($answer['metadata']['shop_refund'] ?? 0))
                ?? new ShopPaymentRefund(['payment_id' => $payment->id]);
            $new = !$refund->exists;
            $refund->fill(['gateway_refund_id' => $answer['id'], 'amount' => ($answer['amount'] ?? 0) / 100, 'status' => self::statusOf($answer)])->save();
            if ($new) {
                $this->log('payment_refund', "Returned at the gateway: {$refund->amount} {$payment->currency} of order {$payment->order->order_number}.", $payment);
            }
        }
        $this->count($payment);
    }

    /**
     * @description Sums the refunds of a payment and settles its order: everything returned = refunded, a refused refund = paid again.
     * @param ShopPayment $payment The payment.
     * @return void
     */
    private function count(ShopPayment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $order = ShopOrder::withTrashed()->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
            $payment = ShopPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $sum = (float) ShopPaymentRefund::where('payment_id', $payment->id)->where('status', '!=', ShopPaymentRefund::FAILED)->sum('amount');
            $change = round($sum - (float) $payment->refunded_amount, 2);
            $payment->update(['refunded_amount' => $sum]);
            // A payment that never settled the order (a duplicate) does not change it either.
            if (!in_array($payment->problem, [null, ShopPayment::PROBLEM_DISPUTE, ShopPayment::PROBLEM_LOST], true)) {
                return;
            }
            if ($change !== 0.0) {
                $order->countRefund($change);
            }
            // The buyer may have paid a difference in another way too - the order is returned when all of it went back.
            $whole = StripeClient::minor($sum) >= StripeClient::minor($payment->amount)
                && StripeClient::minor($order->refunded_amount) >= StripeClient::minor($order->paid_amount ?? $payment->amount);
            if ($whole && $order->payment_status === 'paid') {
                $order->payment_status = 'refunded';
            } elseif (!$whole && $order->payment_status === 'refunded') {
                $order->payment_status = 'paid';
            }
            $order->save();
        });
    }

    /**
     * @description A buyer disputes the payment at the bank, or the dispute ended.
     * @param ShopPayment $payment The payment.
     * @param string $status State of the dispute at the gateway.
     * @return void
     */
    public function dispute(ShopPayment $payment, string $status): void
    {
        $problem = match (true) {
            $status === 'lost' => ShopPayment::PROBLEM_LOST,
            in_array($status, ['won', 'warning_closed', 'prevented'], true) => null,
            default => ShopPayment::PROBLEM_DISPUTE,
        };
        if (!in_array($payment->problem, [null, ShopPayment::PROBLEM_DISPUTE], true) || ($payment->problem === $problem && $problem !== null)) {
            return;
        }
        $payment->update(['problem' => $problem]);
        $this->log('payment_dispute', "Dispute of the payment of order {$payment->order->order_number}: {$status}.", $payment);
    }

    /**
     * @description State of a refund in the shop.
     * @param array<string, mixed> $answer Refund of the gateway.
     * @return string
     */
    private static function statusOf(array $answer): string
    {
        return match ($answer['status'] ?? null) {
            'succeeded' => ShopPaymentRefund::SUCCEEDED,
            'failed', 'canceled' => ShopPaymentRefund::FAILED,
            default => ShopPaymentRefund::PENDING,
        };
    }

    /**
     * @description E-shop log entry (without the content of the request - a message of the gateway has personal data in it).
     * @param string $event Event type.
     * @param string $text Text.
     * @param ShopPayment $payment The payment.
     * @return void
     */
    private function log(string $event, string $text, ShopPayment $payment): void
    {
        $this->logAction(request(), ShopLog::class, $event, self::LOG_MODULE, $text, $payment->order_id, 'ShopOrder', ['data', ...ShopOrder::AUDIT_MASKED]);
    }
}
