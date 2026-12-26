<?php

/**
 * @file OnlinePayments.php
 * @path app/Apps/Shop/Services/OnlinePayments.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Online payment of an order on the hosted page of the gateway (Stripe Checkout: card, Apple Pay, Google Pay).
 *   start() opens the page, sync() asks the gateway how the payment ended and settles the order. The order is marked as paid only
 *   by the answer of the gateway - never by the browser and never by the content of a message.
 * @note sync() is called by the message of the gateway, by the return of the buyer and by the scheduler; it can run any number of
 *   times, also at once - the order and the payment are locked and a paid payment does not change any more.
 * @note Only the number of the order, the amount and the e-mail of the buyer go to the gateway, not what was ordered.
 * @dependencies StripeClient, ShopPayment, ShopOrder, OrderProgress::notify(), ShopLog
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPayment;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use App\Apps\Shop\Support\StripeClient;
use App\Apps\Shop\Support\StripeException;
use App\Support\Seo\PublicUrl;
use App\Traits\LogsActivity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OnlinePayments
{
    use LogsActivity;

    /** @description Module of the e-shop log entries. */
    private const LOG_MODULE = 'ShopPayment';
    /** @description The gateway keeps a page open for 30 minutes at least and 24 hours at most. */
    private const MIN_MINUTES = 31;
    private const MAX_HOURS = 24;
    /** @description Languages of the payment page for the languages of the shop; another one = the language of the browser. */
    private const LOCALES = ['cz' => 'cs', 'bg', 'da', 'de', 'el', 'en', 'es', 'et', 'fi', 'fr', 'hr', 'hu', 'it', 'lt', 'lv', 'mt', 'nl', 'pl', 'pt', 'ro', 'sk', 'sl', 'sv'];

    /**
     * @description Whether the buyer can pay the order online now.
     * @param ShopOrder $order The order.
     * @return bool
     */
    public static function canPay(ShopOrder $order): bool
    {
        $method = $order->paymentMethod;

        return $method?->code === ShopPaymentMethod::STRIPE && $method->isReady() && !$order->trashed()
            && self::isWaiting($order) && $method->takes($order->amountToPay(), (string) $order->currency)
            && !$order->payments()->where('status', ShopPayment::PROCESSING)->exists();
    }

    /**
     * @description Whether the order still waits for its money.
     * @param ShopOrder $order The order.
     * @return bool
     */
    private static function isWaiting(ShopOrder $order): bool
    {
        return $order->amountToPay() > 0;
    }

    /**
     * @description Address of the payment page of an order. A page that is still open for the same amount is used again, so an order
     *   has one open page only and cannot be paid twice.
     * @param ShopOrder $order The order.
     * @return string|null Null = there is nothing to pay (any more).
     * @throws StripeException The gateway refused or did not answer.
     */
    public function start(ShopOrder $order): ?string
    {
        return Cache::lock("shop-pay:{$order->id}", 90)->block(30, function () use ($order) {
            foreach ($order->payments()->where('status', ShopPayment::OPEN)->get() as $open) {
                $same = StripeClient::minor($open->amount) === StripeClient::minor($order->amountToPay()) && $open->currency === $order->currency;
                if ($same && $open->expires_at?->gt(now()->addMinutes(2))) {
                    $session = StripeClient::ofShop()->session((string) $open->gateway_transaction_id);
                    if ($this->apply($open, $session)->status === ShopPayment::OPEN && self::isAddress($session['url'] ?? null)) {
                        return $session['url'];
                    }
                } else {
                    $this->close($open);
                }
            }
            $order = $order->fresh(['paymentMethod']);

            return $order && self::canPay($order) ? $this->open($order) : null;
        });
    }

    /**
     * @description Opens a new payment page.
     * @param ShopOrder $order The order.
     * @return string Its address.
     * @throws StripeException
     */
    private function open(ShopOrder $order): string
    {
        $token = Str::random(48);
        $end = min(UnpaidOrders::payOnlineBy($order) ?? now()->addHours(self::MAX_HOURS), now()->addHours(self::MAX_HOURS));
        $expires = max($end, now()->addMinutes(self::MIN_MINUTES));
        $payment = new ShopPayment(['order_id' => $order->id, 'amount' => $order->amountToPay(), 'currency' => $order->currency, 'gateway_provider' => 'stripe', 'return_hash' => hash('sha256', $token), 'expires_at' => $expires]);
        $payment->moveTo(ShopPayment::OPEN);

        // Paid, given up or closed - the buyer comes back to the page of the order, which asks how it ended.
        $back = PublicUrl::to('/shop/order/' . rawurlencode((string) $order->order_number), $order->lang ?: null) . '?payment=' . $token;
        $lang = $order->lang ?: 'cz';
        $name = ShopOrderEmailTemplate::forLang($lang)['labels']['label_order_number'] . ' ' . $order->order_number;
        try {
            $session = StripeClient::ofShop()->openSession([
                'mode' => 'payment',
                // Card with Apple Pay and Google Pay, which the page offers itself where the device has them.
                'payment_method_types' => ['card'],
                'line_items' => [['quantity' => 1, 'price_data' => [
                    'currency' => strtolower((string) $order->currency),
                    'unit_amount' => StripeClient::minor($payment->amount),
                    'product_data' => ['name' => $name],
                ]]],
                // The buyer pays exactly the amount and the currency of the order.
                'adaptive_pricing' => ['enabled' => 'false'],
                'customer_email' => $order->contact()['email'],
                'client_reference_id' => (string) $order->order_number,
                'metadata' => ['order_number' => (string) $order->order_number],
                'payment_intent_data' => ['description' => $name, 'metadata' => ['order_number' => (string) $order->order_number]],
                'locale' => self::LOCALES[$lang] ?? (in_array($lang, self::LOCALES, true) ? $lang : 'auto'),
                'expires_at' => $expires->getTimestamp(),
                'success_url' => $back,
                'cancel_url' => $back,
            ], "shop-payment-{$payment->id}-" . substr($payment->return_hash, 0, 16));
        } catch (StripeException $e) {
            $payment->moveTo(ShopPayment::FAILED, ['status' => $e->status, 'reason' => $e->reason]);
            throw $e;
        }
        if (!is_string($session['id'] ?? null) || !self::isAddress($session['url'] ?? null)) {
            $payment->moveTo(ShopPayment::FAILED, ['reason' => 'no_address']);
            throw new StripeException(200, 'no_address');
        }
        $payment->fill(['gateway_transaction_id' => $session['id'], 'is_test' => !($session['livemode'] ?? true)])->save();

        return $session['url'];
    }

    /**
     * @description Asks the gateway how a payment ended.
     * @param ShopPayment $payment The payment.
     * @return ShopPayment The present state.
     * @throws StripeException
     */
    public function sync(ShopPayment $payment): ShopPayment
    {
        if (!in_array($payment->status, [ShopPayment::OPEN, ShopPayment::PROCESSING], true) || !$payment->gateway_transaction_id) {
            return $payment;
        }

        return $this->apply($payment, StripeClient::ofShop()->session($payment->gateway_transaction_id));
    }

    /**
     * @description Closes the payment page of an order nobody should pay any more. When the buyer was faster, the payment is settled.
     * @param ShopPayment $payment Open payment.
     * @return ShopPayment The present state.
     * @throws StripeException
     */
    public function close(ShopPayment $payment): ShopPayment
    {
        if (!$payment->gateway_transaction_id) {
            $payment->moveTo(ShopPayment::EXPIRED, ['reason' => 'never_opened']);

            return $payment;
        }
        try {
            return $this->apply($payment, StripeClient::ofShop()->closeSession($payment->gateway_transaction_id));
        } catch (StripeException $e) {
            // 400 = the page is not open any more: it was paid or it expired by itself.
            return $e->status === 400 ? $this->sync($payment) : throw $e;
        }
    }

    /**
     * @description Closes what is open before the shop cancels an unpaid order by itself.
     * @param ShopOrder $order The order.
     * @return bool False = the order must not be canceled now: it was paid, the bank is working on it, or the gateway does not answer.
     */
    public function closeBeforeCancel(ShopOrder $order): bool
    {
        foreach ($order->payments()->unfinished()->get() as $payment) {
            try {
                $payment = $payment->status === ShopPayment::OPEN ? $this->close($payment) : $this->sync($payment);
            } catch (StripeException $e) {
                report($e);

                return false;
            }
            if (in_array($payment->status, [ShopPayment::PAID, ShopPayment::PROCESSING], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @description Asks for the payments the gateway has not said anything about - a lost message must not lose a payment.
     * @return int How many of them turned out to be paid.
     */
    public function syncWaiting(): int
    {
        $paid = 0;
        foreach (ShopPayment::unfinished()->whereNotNull('gateway_transaction_id')->where('created_at', '<=', now()->subMinutes(10))->orderBy('id')->limit(200)->get() as $payment) {
            try {
                $paid += $this->sync($payment)->status === ShopPayment::PAID ? 1 : 0;
            } catch (StripeException $e) {
                report($e);
                if ($e->status === 0 || $e->isAboutTheKey()) {
                    break; // the others would end the same way
                }
            }
        }

        return $paid;
    }

    /**
     * @description Writes the state of a session into the payment and settles the order.
     * @param ShopPayment $payment The payment.
     * @param array<string, mixed> $session The session as the gateway answered.
     * @return ShopPayment
     */
    private function apply(ShopPayment $payment, array $session): ShopPayment
    {
        [$payment, $order, $settled] = DB::transaction(function () use ($payment, $session) {
            $order = ShopOrder::withTrashed()->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
            $payment = ShopPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if (!in_array($payment->status, [ShopPayment::OPEN, ShopPayment::PROCESSING], true) || ($session['id'] ?? null) !== $payment->gateway_transaction_id) {
                return [$payment, $order, false];
            }
            $intent = $session['payment_intent'] ?? null;
            $payment->intent_id = (is_array($intent) ? $intent['id'] ?? null : $intent) ?: $payment->intent_id;
            $status = match (true) {
                ($session['payment_status'] ?? null) === 'paid' => ShopPayment::PAID,
                ($session['status'] ?? null) === 'expired' => ShopPayment::EXPIRED,
                // Finished by the buyer, refused by the bank later.
                ($session['status'] ?? null) === 'complete' && is_array($intent) && in_array($intent['status'] ?? null, ['requires_payment_method', 'canceled'], true) => ShopPayment::FAILED,
                ($session['status'] ?? null) === 'complete' => ShopPayment::PROCESSING,
                default => ShopPayment::OPEN,
            };
            if ($status === ShopPayment::PAID) {
                $payment->fill(['amount' => ($session['amount_total'] ?? 0) / 100, 'paid_at' => now()]);
                $payment->problem = match (true) {
                    in_array($order->payment_status, ['paid', 'refunded'], true) && !self::isWaiting($order) => ShopPayment::PROBLEM_DUPLICATE,
                    $order->trashed() || OrderStock::isReleased($order->status) => ShopPayment::PROBLEM_CANCELED,
                    StripeClient::minor($order->amountToPay()) !== (int) ($session['amount_total'] ?? 0) || strtoupper((string) ($session['currency'] ?? '')) !== $order->currency => ShopPayment::PROBLEM_AMOUNT,
                    default => null,
                };
            }
            $changed = $payment->status !== $status;
            $payment->moveTo($status, ['status' => $session['status'] ?? null, 'payment_status' => $session['payment_status'] ?? null]);
            if ($status === ShopPayment::PAID && $payment->problem === null && $order->payment_status === 'paid') {
                // The difference after a higher price.
                $order->update(['paid_amount' => round((float) $order->paid_amount + (float) $payment->amount, 2), 'amount_due' => 0]);
            } elseif ($status === ShopPayment::PAID && $payment->problem === null) {
                $order->update(['payment_status' => 'paid', 'status' => $order->status === 'pending' ? 'confirmed' : $order->status]);
            } elseif ($status === ShopPayment::FAILED && self::isWaiting($order) && $order->payment_status !== 'paid') {
                $order->update(['payment_status' => 'failed']);
            }

            return [$payment, $order, $changed];
        });

        if ($settled && $payment->status === ShopPayment::PAID) {
            $this->report($payment, $order);
        }

        return $payment;
    }

    /**
     * @description Writes a paid payment into the log of the shop and tells the buyer; a payment with a problem only waits for the shop.
     * @param ShopPayment $payment Paid payment.
     * @param ShopOrder $order Its order.
     * @return void
     */
    private function report(ShopPayment $payment, ShopOrder $order): void
    {
        $sum = "{$payment->amount} {$payment->currency}" . ($payment->is_test ? ' (test mode)' : '');
        $this->logAction(request(), ShopLog::class, $payment->problem ? 'payment_problem' : 'payment', self::LOG_MODULE, $payment->problem
            ? "Order {$order->order_number} was paid online ({$sum}), but it cannot be settled: {$payment->problem}."
            : "Order {$order->order_number} was paid online: {$sum}.", $order->id, 'ShopOrder', ['key', 'payment', 'data', ...ShopOrder::AUDIT_MASKED]);
        if ($payment->problem === null) {
            try {
                OrderProgress::notify($order->load(['shippingMethod', 'paymentMethod', 'items']), OrderProgress::PAY);
            } catch (\Throwable $e) {
                report($e); // the payment stays, only the e-mail is missing
            }
        }
    }

    /**
     * @description Payment of the token from the address the buyer came back to.
     * @param string $token The token.
     * @param string $number Number of the order in the same address.
     * @return ShopPayment|null Null = unknown, or too old: the token is only for the way back.
     */
    public static function ofReturn(string $token, string $number): ?ShopPayment
    {
        $payment = strlen($token) === 48 ? ShopPayment::with('order')->where('return_hash', hash('sha256', $token))->first() : null;

        return $payment && $payment->order?->order_number === $number && $payment->created_at->gt(Carbon::now()->subHours(self::MAX_HOURS + 1)) ? $payment : null;
    }

    /**
     * @description Whether the gateway gave a real address of its page.
     * @param mixed $url Address.
     * @return bool
     */
    private static function isAddress(mixed $url): bool
    {
        return is_string($url) && str_starts_with($url, 'https://');
    }
}
