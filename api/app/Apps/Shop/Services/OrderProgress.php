<?php

/**
 * @file OrderProgress.php
 * @path app/Apps/Shop/Services/OrderProgress.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Steps of an order: which one is possible now, its state, dates and stock, and the e-mail to the buyer.
 * @note A step never jumps back; a mistake is corrected in the form of the order, which tells the buyer nothing.
 * @dependencies OrderStock (pieces), ShopCoupon::moveUse(), ShopOrderProgress (e-mail)
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Mail\ShopOrderProgress;
use App\Apps\Shop\Models\ShopCoupon;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPayment;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

final class OrderProgress
{
    /** @description Accepted by the shop. */
    public const CONFIRM = 'confirm';
    /** @description Being packed. */
    public const PROCESS = 'process';
    /** @description Handed to the carrier; with the pickup in the store = ready to be picked up. */
    public const SHIP = 'ship';
    /** @description Received by the buyer. */
    public const DELIVER = 'deliver';
    /** @description Canceled by the shop. */
    public const CANCEL = 'cancel';
    /** @description The money arrived. */
    public const PAY = 'pay';
    /** @description The money was returned. */
    public const REFUND = 'refund';

    /** @description The difference after a change of a paid order was paid or returned. */
    public const SETTLE = 'settle';

    /** @var string The shop keeps the rest of the money of an order that ended. */
    public const CLOSE_MONEY = 'close_money';

    /** @description States the steps lead to and states they are possible from. */
    private const STEPS = [
        self::CONFIRM => ['confirmed', ['pending']],
        self::PROCESS => ['processing', ['pending', 'confirmed']],
        self::SHIP    => ['shipped', ['pending', 'confirmed', 'processing']],
        self::DELIVER => ['delivered', ['shipped']],
        self::CANCEL  => ['canceled', ['pending', 'confirmed', 'processing', 'shipped']],
    ];

    /** @description All steps in the order the administration offers them. */
    public const ALL = [self::PAY, self::SETTLE, self::CONFIRM, self::PROCESS, self::SHIP, self::DELIVER, self::REFUND, self::CLOSE_MONEY, self::CANCEL];

    /** @description Steps that can be done for more orders at once; a cancellation and returned money need a look at each order. */
    public const BULK = [self::PAY, self::CONFIRM, self::PROCESS, self::SHIP, self::DELIVER];

    /** @description Steps the buyer can be told about, with the e-mail of each. */
    public const MAILS = [self::PAY => 'paid', self::SHIP => 'shipped', self::CANCEL => 'cancellation', self::REFUND => 'refunded'];

    /**
     * @description Steps possible now.
     * @param ShopOrder $order The order (with its shipping method).
     * @return array<int, string>
     */
    public static function possible(ShopOrder $order): array
    {
        return array_values(array_filter(self::ALL, fn (string $step) => match ($step) {
            self::PAY     => !in_array($order->payment_status, ['paid', 'refunded'], true) && !OrderStock::isReleased($order->status),
            self::REFUND  => $order->payment_status === 'paid',
            self::SETTLE  => (float) $order->amount_due < 0 || ((float) $order->amount_due > 0 && !OrderStock::isReleased($order->status)),
            self::CLOSE_MONEY => OrderStock::isReleased($order->status) && $order->payment_status === 'paid' && !$order->money_settled_at && (float) $order->final_amount > 0 && (float) $order->amount_due >= 0,
            // Whoever comes to the store can take the goods at once.
            self::DELIVER => $order->status === 'shipped' || (OrderStock::isOnSite($order->status) && self::isStorePickup($order)),
            default       => in_array($order->status, self::STEPS[$step][1], true),
        }));
    }

    /**
     * @description What is unusual about states entered in the form. The form corrects mistakes, so nothing is forbidden, but whoever
     *   does it has to confirm it.
     * @param ShopOrder $order The stored order (with its payment method and payments).
     * @param string $status New state.
     * @param string $payment New state of the payment.
     * @return array<int, string> reopened, returned_unsent, canceled_sent, back, unpaid, online_refund, payment_back; [] = nothing unusual.
     */
    public static function unusual(ShopOrder $order, string $status, string $payment): array
    {
        $found = [];
        $old = $order->status;
        $rank = array_flip(['pending', 'confirmed', 'processing', 'shipped', 'delivered']);
        $gone = ['shipped', 'delivered'];
        if ($status !== $old) {
            $found[] = match (true) {
                OrderStock::isReleased($old) && !OrderStock::isReleased($status) => 'reopened',
                $status === 'returned' && !in_array($old, $gone, true) && !$order->shipments()->exists() => 'returned_unsent',
                $status === 'canceled' && in_array($old, $gone, true) => 'canceled_sent',
                isset($rank[$status], $rank[$old]) && $rank[$status] < $rank[$old] => 'back',
                default => null,
            };
            if (in_array($status, $gone, true) && !in_array($old, $gone, true) && !in_array($payment, ['paid', 'refunded', 'cod'], true) && !self::isPaidAtHandover($order)) {
                $found[] = 'unpaid';
            }
        }
        if ($payment !== $order->payment_status) {
            $found[] = match (true) {
                $payment === 'refunded' && $order->hasOnlineMoney() => 'online_refund',
                $order->payment_status === 'refunded', $order->payment_status === 'paid' && $payment !== 'refunded' => 'payment_back',
                default => null,
            };
        }

        return array_values(array_filter($found));
    }

    /**
     * @description Whether another address is entered for goods that are already on their way to the old one.
     * @param ShopOrder $order The stored order.
     * @param array<string, mixed> $data Validated values of the form.
     * @return bool
     */
    public static function changesSentAddress(ShopOrder $order, array $data): bool
    {
        if (self::isStorePickup($order) || (!in_array($order->status, ['shipped', 'delivered'], true) && !$order->shipments()->exists())) {
            return false;
        }
        foreach (['shipping_address', 'shipping_city', 'shipping_postal_code', 'shipping_country', 'pickup_point'] as $field) {
            if (array_key_exists($field, $data) && trim((string) $data[$field]) !== trim((string) $order->{$field})) {
                return true;
            }
        }

        return false;
    }

    /**
     * @description Does a step: state, dates (ShopOrder), stock and coupon.
     * @param int $id Order id.
     * @param string $step One of ALL.
     * @param array{tracking_number?: string|null, items?: array<int, array{id: int, quantity: int}>|null, warehouse_id?: int|null, reason?: string|null, paid?: bool, withdrawn_confirmed?: bool, amount?: float|null} $data
     *   Number of the parcel, its goods when it is not everything and the warehouse it leaves from (ship), reason (cancel), paid
     *   at the handover (deliver), sent although the buyer has withdrawn (ship), returned part of the money (refund, null = everything).
     * @return ShopOrder The changed order.
     * @throws ValidationException The step is not possible (any more) - somebody else was faster.
     */
    public static function advance(int $id, string $step, array $data = []): ShopOrder
    {
        return DB::transaction(function () use ($id, $step, $data) {
            $order = ShopOrder::whereKey($id)->lockForUpdate()->firstOrFail()->load(['items', 'shippingMethod', 'paymentMethod', 'payments']);
            if (!in_array($step, self::possible($order), true)) {
                throw Refusal::because('SHOP_STEP_IMPOSSIBLE', 'step', 'This step is not possible in the present state of the order.');
            }
            if ($step === self::REFUND && $order->hasOnlineMoney()) {
                // The state alone would return nothing - the money goes back through the gateway (OnlineRefunds).
                throw Refusal::because('SHOP_REFUND_ONLINE', 'step', 'The money of an online payment is returned through the gateway.');
            }
            if ($step === self::SETTLE) {
                return self::settle($order);
            }
            if ($step === self::CLOSE_MONEY) {
                $order->update(['money_settled_at' => now()]);
                return $order;
            }
            if ($step === self::SHIP && empty($data['withdrawn_confirmed']) && self::isWithdrawn($order)) {
                // The buyer does not want the goods any more.
                throw Refusal::because('SHOP_ORDER_WITHDRAWN', 'withdrawn_confirmed', 'The buyer has withdrawn from the contract. Confirm that the goods are to be sent.');
            }
            if ($step === self::REFUND && isset($data['amount']) && self::refundPart($order, (float) $data['amount'])) {
                return $order;
            }
            $old = $order->status;
            $coupon = $order->usedCouponId();
            if ($step === self::SHIP && !OrderParcels::send($order, $data['items'] ?? null, $data['tracking_number'] ?? null,
                empty($data['warehouse_id']) ? false : ShopWarehouse::referenceOf((int) $data['warehouse_id']))) {
                // A part has left: the order goes on being prepared, the numbers are the ones of the parcels.
                $order->fill(['status' => 'processing', 'tracking_number' => null])->touch();

                return $order;
            }
            $inParts = $step === self::SHIP && $order->shipments()->exists();

            $order->fill(match ($step) {
                self::PAY    => ['payment_status' => 'paid'],
                self::REFUND => ['payment_status' => 'refunded'],
                self::SHIP   => ['status' => 'shipped', 'tracking_number' => $inParts ? null : (($data['tracking_number'] ?? null) ?: $order->tracking_number)],
                self::CANCEL => ['status' => 'canceled', 'cancel_reason' => ($data['reason'] ?? null) ?: null]
                    // Nobody waits for the money of a canceled order any more.
                    + (in_array($order->payment_status, ['pending', 'failed'], true) ? ['payment_status' => 'unpaid'] : []),
                self::DELIVER => ['status' => 'delivered'] + (!empty($data['paid']) && in_array(self::PAY, self::possible($order), true) ? ['payment_status' => 'paid'] : []),
                default      => ['status' => self::STEPS[$step][0]],
            })->save();
            OrderStock::followStatus($order, $old);
            ShopCoupon::moveUse($coupon, $order->usedCouponId());

            return $order;
        });
    }

    /**
     * @description Records a part of the money returned by hand; the order stays paid until everything went back.
     * @param ShopOrder $order The locked paid order.
     * @param float $amount Returned money.
     * @return bool False = it is all that was left, the whole order is returned.
     * @throws ValidationException More than the shop has.
     */
    private static function refundPart(ShopOrder $order, float $amount): bool
    {
        $left = round((float) $order->paid_amount - (float) $order->refunded_amount, 2);
        if ($amount > $left) {
            throw Refusal::because('SHOP_REFUND_TOO_MUCH', 'amount', 'More than what is left of the payment.');
        }
        if ($amount >= $left) {
            return false;
        }
        $order->countRefund($amount);
        $order->save();

        return true;
    }

    /**
     * @description Settles the difference of a changed paid order: money the buyer paid extra, or money returned to him by hand.
     * @param ShopOrder $order The locked order.
     * @return ShopOrder
     * @throws ValidationException The difference of an online payment goes back through the gateway.
     */
    private static function settle(ShopOrder $order): ShopOrder
    {
        $due = (float) $order->amount_due;
        if ($due > 0) {
            $order->paid_amount = (float) $order->paid_amount + $due;
            $order->amount_due = 0;
        } elseif ($order->payments->max(fn (ShopPayment $payment) => $payment->refundable()) >= -$due) {
            throw Refusal::because('SHOP_REFUND_ONLINE', 'step', 'The money of an online payment is returned through the gateway.');
        } else {
            $order->countRefund(-$due);
        }
        $order->save();

        return $order;
    }

    /**
     * @description Whether the buyer has withdrawn from the contract and the shop has not settled it yet.
     * @param ShopOrder $order The order.
     * @return bool
     */
    public static function isWithdrawn(ShopOrder $order): bool
    {
        return $order->withdrawals()->open()->exists();
    }

    /**
     * @description Tells the buyer about a step in the language of the order.
     * @param ShopOrder $order The order after the step.
     * @param string $step One of MAILS.
     * @param float|null $refund Returned amount, null = the whole order.
     * @return bool Whether there was an address to send it to.
     */
    public static function notify(ShopOrder $order, string $step, ?float $refund = null): bool
    {
        $email = $order->contact()['email'] ?? null;
        $kind = self::MAILS[$step] ?? null;
        if (!$email || !$kind) {
            return false;
        }
        $parcel = null;
        if ($kind === 'shipped') {
            // The last parcel is the one that has just been sent.
            $parcel = $order->shipments()->reorder()->latest('id')->first();
            $kind = match (true) {
                self::isStorePickup($order)          => 'ready',
                $parcel && $order->isPartlySent()    => 'shipped_part',
                default                              => 'shipped',
            };
        }
        InvoiceDelivery::with($order, fn (array $invoices) => Mail::to($email)->queue(new ShopOrderProgress($order, $kind, $refund, $parcel, $invoices)));

        return true;
    }

    /**
     * @description Whether the buyer picks the goods up in the store of the shop.
     * @param ShopOrder $order The order.
     * @return bool
     */
    public static function isStorePickup(ShopOrder $order): bool
    {
        return $order->shippingMethod?->shipping_type === ShopShippingMethod::STORE_PICKUP;
    }

    /**
     * @description Whether the buyer pays when taking the goods over (cash on delivery, cash in the store).
     * @param ShopOrder $order The order.
     * @return bool
     */
    public static function isPaidAtHandover(ShopOrder $order): bool
    {
        return in_array($order->paymentMethod?->code, ShopPaymentMethod::FEE_CODES, true);
    }
}
