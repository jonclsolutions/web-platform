<?php

/**
 * @file ShopPayment.php
 * @path app/Apps/Shop/Models/ShopPayment.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One attempt of a buyer to pay an order online. An order can have more of them: an expired one and a paid one.
 * @note Only what the shop needs to find the payment at the gateway is stored - never a card number or the name on the card,
 *   those stay at the gateway.
 * @dependencies ShopOrder
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $order_id
 * @property string|null $gateway_transaction_id Checkout session of the gateway.
 * @property string|null $intent_id The payment itself, known after paying.
 * @property string $amount Amount in the currency.
 * @property string $refunded_amount What was already returned of it.
 * @property string $currency
 * @property string $status One of the constants.
 * @property string|null $problem One of the PROBLEM_* constants.
 * @property bool $is_test
 */
class ShopPayment extends Model
{
    /** @description The page of the gateway is open for the buyer. */
    public const OPEN = 'open';
    /** @description The buyer has finished, the bank has not confirmed yet. */
    public const PROCESSING = 'processing';
    /** @description The money arrived. */
    public const PAID = 'paid';
    /** @description Not paid in time, or closed by the shop. */
    public const EXPIRED = 'expired';
    /** @description The bank refused it, or it could not be started. */
    public const FAILED = 'failed';

    /** @description Paid although the order was canceled meanwhile. */
    public const PROBLEM_CANCELED = 'canceled';
    /** @description The order had already been paid. */
    public const PROBLEM_DUPLICATE = 'duplicate';
    /** @description Another amount than the order has now. */
    public const PROBLEM_AMOUNT = 'amount';
    /** @description The buyer disputes it at the bank (chargeback). */
    public const PROBLEM_DISPUTE = 'dispute';
    /** @description The bank decided the dispute for the buyer - the money is gone, there is nothing to settle any more. */
    public const PROBLEM_LOST = 'lost';

    /** @var string */
    protected $table = 'shop_payments';

    /** @var array<int, string> */
    protected $fillable = ['order_id', 'gateway_transaction_id', 'intent_id', 'return_hash', 'amount', 'currency', 'status', 'gateway_provider', 'is_test', 'refunded_amount', 'problem', 'expires_at', 'paid_at'];

    /** @var array<string, string> */
    protected $casts = ['amount' => 'decimal:2', 'refunded_amount' => 'decimal:2', 'is_test' => 'boolean', 'expires_at' => 'datetime', 'paid_at' => 'datetime'];

    /** @description The order, also a deleted one. */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id')->withTrashed();
    }

    /** @description Money returned from it (oldest first). */
    public function refunds(): HasMany
    {
        return $this->hasMany(ShopPaymentRefund::class, 'payment_id')->orderBy('id');
    }

    /**
     * @description What can still be returned to the buyer.
     * @return float
     */
    public function refundable(): float
    {
        return $this->status === self::PAID && $this->intent_id && $this->problem !== self::PROBLEM_LOST ? max(0.0, round((float) $this->amount - (float) $this->refunded_amount, 2)) : 0.0;
    }

    /**
     * @description Payments the gateway may still change.
     * @param Builder $query Query.
     * @return Builder
     */
    public function scopeUnfinished(Builder $query): Builder
    {
        return $query->whereIn('status', [self::OPEN, self::PROCESSING]);
    }

    /**
     * @description Money the shop holds without a reason: it has to be returned or the order put right. A payment of another amount is
     *   settled as soon as the order is paid.
     * @param Builder $query Query.
     * @return Builder
     */
    public function scopeToSettle(Builder $query): Builder
    {
        return $query->where('status', self::PAID)->whereNotNull('problem')->where('problem', '!=', self::PROBLEM_LOST)->whereColumn('refunded_amount', '<', 'amount')
            ->where(fn (Builder $q) => $q->where('problem', '!=', self::PROBLEM_AMOUNT)
                ->orWhereHas('order', fn (Builder $order) => $order->where('payment_status', '!=', 'paid')));
    }

    /**
     * @description Changes the state and writes it into the log of the payments.
     * @param string $status New state.
     * @param array<string, mixed> $facts What the gateway said - without personal data.
     * @return void
     */
    public function moveTo(string $status, array $facts = []): void
    {
        $old = $this->getOriginal('status');
        $this->status = $status;
        $this->save();
        if ($old !== $status) {
            DB::table('shop_payment_logs')->insert(['payment_id' => $this->id, 'old_status' => $old, 'new_status' => $status, 'gateway_response' => $facts ? json_encode($facts) : null, 'created_at' => now()]);
        }
    }

    /**
     * @description Address of the payment in the administration of the gateway.
     * @return string|null
     */
    public function gatewayUrl(): ?string
    {
        return $this->intent_id ? 'https://dashboard.stripe.com/' . ($this->is_test ? 'test/' : '') . 'payments/' . rawurlencode($this->intent_id) : null;
    }
}
