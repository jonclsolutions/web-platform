<?php
/**
 * @file ShopOrder.php
 * @path app/Apps/Shop/Models/ShopOrder.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model representing a customer sales order.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - its own history (RecordHistory).
 */

namespace App\Apps\Shop\Models;

use App\Http\Controllers\Api\TranslationController;
use App\Support\Seo\PublicUrl;
use App\Support\Time\AppTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use App\Apps\Shop\Jobs\CloseOnlinePayments;
use App\Apps\Shop\Services\Invoicing;
use App\Apps\Shop\Services\OrderProgress;
use App\Apps\Shop\Services\UnpaidOrders;
use App\Apps\Shop\Support\NumberSeries;
use App\Apps\Shop\Support\CouponScope;
use App\Apps\Shop\Support\CountryVat;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Support\OrderTotals;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;
use App\Support\History\RecordHistory;

/**
 * @description Manages order lifecycle, pricing, shipping information, and inventory interaction.
 * * @property int $id Unique order identifier.
 * @property string $order_number Chronological unique order number.
 * @property string $status Current status of the order.
 * @property string $currency Currency of all amounts of the order.
 * @property float $final_amount Total price including taxes and shipping.
 * @property float|null $paid_amount Money received for the order, null = not paid.
 * @property float $refunded_amount Money returned of it.
 * @property float $amount_due What a change of a paid order left to settle: positive = the buyer pays extra, negative = the shop returns it.
 * @property string|null $discount_type Rule of the discount at the time of the sale: percent / fixed (null = none, or an order from before the column).
 * @property string|null $discount_value Percent or EUR of that rule.
 * @property array|null $discount_scope Goods of the discount at the time of the sale (CouponScope::toStored(), null = all).
 * @property float $payment_fee Fee of the payment (cash on delivery) with VAT.
 * @property float $rounding_amount Rounding of cash, a part of the final amount without VAT.
 * @property string|null $billing_address Street of the document, null = the same address as the delivery one (addresses()).
 * @property string|null $pickup_point Pickup point of the carrier the buyer chose, or the store of the shop.
 * @property int|null $pickup_warehouse_id Store of the shop the goods are picked up in (null = not said).
 * @property string|null $lang Language of the storefront the order was placed from (confirmation e-mail; null = cz).
 */
class ShopOrder extends Model
{
    use SoftDeletes, HasAuthorship, HasHistory;

    /**
     * @var string The table associated with the model.
     */
    protected $table = 'shop_orders';

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    /**
     * @description Personal data: the audit log notes that these attributes changed, never their
     *   values (App\Support\Audit\ModelChanges) - an erased / purged record leaves no copy in the logs.
     */
    public const AUDIT_MASKED = ['customer_first_name', 'customer_last_name', 'customer_email', 'customer_phone', 'customer_company', 'customer_ico', 'customer_dic', 'shipping_address', 'shipping_city', 'shipping_postal_code', 'billing_address', 'billing_city', 'billing_postal_code', 'pickup_point', 'notes', 'customer_note'];

    protected $fillable = [
        'customer_id',
        'customer_first_name',
        'customer_last_name',
        'customer_email',
        'customer_phone',
        'customer_company',
        'customer_ico',
        'customer_dic',
        'order_number',
        // One purchase of the browser = one order (ShopCheckoutController).
        'checkout_key',
        'status',
        'payment_status',
        'currency',
        // Country whose VAT rates the lines have (CountryVat).
        'vat_country',
        // Sold while the seller was no VAT payer.
        'without_vat',
        'total_amount',
        'shipping_amount',
        'payment_fee',
        'rounding_amount',
        'tax_amount',
        'discount_amount',
        'discount_type',
        'discount_value',
        'discount_scope',
        'final_amount',
        'paid_amount',
        'refunded_amount',
        'amount_due',
        'coupon_id',
        'payment_method_id',
        'shipping_method_id',
        'shipping_address',
        'shipping_city',
        'shipping_postal_code',
        'shipping_country',
        // Address of the document, empty = the delivery one (addresses()).
        'billing_address',
        'billing_city',
        'billing_postal_code',
        'billing_country',
        'pickup_point',
        // Store of the pickup; the text above has its name and address as they were.
        'pickup_warehouse_id',
        'tracking_number',
        // Internal note; the message of the buyer has its own column.
        'notes',
        'customer_note',
        'cancel_reason',
        'lang',
        'terms_accepted_at',
        'terms_version',
        'terms_hash',
        'payment_reminder_sent_at',
        // What the buyer did on the page of the order (BuyerOrder).
        'canceled_by_buyer_at', 'payment_method_changed_at', 'money_settled_at',
        'paid_at',
        'shipped_at',
        'delivered_at',
    ];

    /**
     * @var array<string, string> The attributes that should be cast to native types.
     */
    /** @description Defaults of a new order (the column default is not read back after the insert). */
    protected $attributes = ['currency' => Currencies::BASE, 'vat_country' => CountryVat::HOME, 'without_vat' => false];

    protected $casts = [
        'without_vat' => 'boolean',
        'total_amount' => 'decimal:2',
        'shipping_amount' => 'decimal:2',
        'payment_fee' => 'decimal:2',
        'rounding_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'discount_value' => 'decimal:2',
        'discount_scope' => 'array',
        'final_amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'refunded_amount' => 'decimal:2',
        'amount_due' => 'decimal:2',
        'terms_accepted_at' => 'datetime',
        'payment_reminder_sent_at' => 'datetime',
        'canceled_by_buyer_at' => 'datetime',
        'payment_method_changed_at' => 'datetime',
        'money_settled_at' => 'datetime',
        'anonymized_at' => 'datetime',
        'paid_at' => 'datetime',
        'shipped_at' => 'datetime',
        'delivered_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /**
     * Get the customer associated with the order.
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(ShopCustomer::class, 'customer_id');
    }

    /**
     * Get the order line items.
     */
    public function items(): HasMany
    {
        return $this->hasMany(ShopOrderItem::class, 'order_id');
    }

    /**
     * @description Attempts to pay the order online (oldest first).
     */
    public function payments(): HasMany
    {
        return $this->hasMany(ShopPayment::class, 'order_id')->orderBy('id');
    }

    /**
     * @description Whether the money of the order came online and can be returned only through the gateway.
     * @return bool
     */
    public function hasOnlineMoney(): bool
    {
        return $this->payments->contains(fn (ShopPayment $payment) => $payment->problem !== ShopPayment::PROBLEM_DUPLICATE && $payment->refundable() > 0);
    }

    /** @description Parcels of an order sent in more parts (OrderParcels), the oldest first. */
    public function shipments(): HasMany
    {
        return $this->hasMany(ShopShipment::class, 'order_id')->orderBy('id');
    }

    /**
     * @description Whether a part of the goods has left and the rest still waits. A list loads `shipments_exists` with the orders.
     * @return bool
     */
    public function isPartlySent(): bool
    {
        return in_array($this->status, self::AWAITING_STATES, true) && ($this->shipments_exists ?? $this->shipments()->exists());
    }

    /**
     * @description Withdrawals from the contract the buyer sent for this order (oldest first).
     */
    public function withdrawals(): HasMany
    {
        return $this->hasMany(ShopWithdrawal::class, 'order_id')->orderBy('id');
    }

    /** @description Issued documents, the oldest first (Invoicing). */
    public function invoices(): HasMany
    {
        return $this->hasMany(ShopInvoice::class, 'order_id')->orderBy('id');
    }

    /** @description Complaints about the goods of this order (oldest first). */
    public function complaints(): HasMany
    {
        return $this->hasMany(ShopComplaint::class, 'order_id')->orderBy('id');
    }

    /**
     * Get the applied discount coupon.
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(ShopCoupon::class, 'coupon_id');
    }

    /**
     * Get the payment method used.
     */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(ShopPaymentMethod::class, 'payment_method_id');
    }

    /**
     * @description Shipping method of the order, also one in the trash - the order goes on being delivered by it.
     */
    public function shippingMethod(): BelongsTo
    {
        return $this->belongsTo(ShopShippingMethod::class, 'shipping_method_id')->withTrashed();
    }

    /**
     * Scope to exclude canceled or returned orders.
     */
    public function scopeActive($query)
    {
        return $query->whereNotIn('status', ['canceled', 'returned']);
    }

    /**
     * Scope to include only paid orders.
     */
    public function scopePaid($query)
    {
        return $query->where('payment_status', 'paid');
    }

    /**
     * Scope to include only pending payments.
     */
    public function scopePending($query)
    {
        return $query->where('payment_status', 'pending');
    }

    /**
     * @description Orders the shop has accepted that nobody has paid within the deadline of the unpaid orders (a transfer, a payment online):
     *   nobody cancels them automatically, but they hold their goods.
     */
    public function scopeHeldUnpaid(Builder $query): Builder
    {
        $deadlines = UnpaidOrders::deadlines();
        $late = fn (Builder $orders, array $codes, $since) => $orders->whereHas('paymentMethod', fn (Builder $method) => $method->whereIn('code', $codes))
            ->whereRaw(UnpaidOrders::SINCE . ' <= ?', [$since]);

        return $query->whereIn('status', ['confirmed', 'processing'])->whereIn('payment_status', UnpaidOrders::WAITING_ONLINE)
            ->where(fn (Builder $any) => $any
                ->where(fn (Builder $bank) => $late($bank, ShopPaymentMethod::BANK_TRANSFER_CODES, now()->subDays($deadlines['cancel'] ?: UnpaidOrders::HELD_DAYS)))
                ->orWhere(fn (Builder $online) => $late($online, ShopPaymentMethod::ONLINE_CODES, now()->subHours($deadlines['online_hours'] ?: UnpaidOrders::ONLINE_HOURS))));
    }

    /**
     * @description Sent orders nobody has paid: the carrier has not handed the cash over, or the shop trusted a customer who does not pay. The
     *   deadlines are in the settings of the unpaid orders, each can be switched off.
     */
    public function scopeSentUnpaid(Builder $query): Builder
    {
        $deadlines = UnpaidOrders::deadlines();
        $cash = fn (Builder $method) => $method->whereIn('code', ShopPaymentMethod::FEE_CODES);
        $since = fn (int $days) => now()->subDays($days);

        return $query->whereIn('status', ['shipped', 'delivered'])->whereIn('payment_status', [...UnpaidOrders::WAITING_ONLINE, 'cod'])->where('final_amount', '>', 0)
            ->where(fn (Builder $any) => $any
                ->when($deadlines['sent_cod'] > 0, fn (Builder $q) => $q->orWhere(fn (Builder $cod) => $cod->whereHas('paymentMethod', $cash)->where('shipped_at', '<=', $since($deadlines['sent_cod']))))
                ->when($deadlines['sent'] > 0, fn (Builder $q) => $q->orWhere(fn (Builder $other) => $other->whereDoesntHave('paymentMethod', $cash)->where('shipped_at', '<=', $since($deadlines['sent']))))
                ->orWhereRaw('1 = 0'));
    }

    /**
     * @description Whether nobody waits for a payment now: the buyer pays when he takes the goods over (cash on delivery, cash in the shop).
     * @return bool
     */
    public function isPaidOnHandover(): bool
    {
        return in_array($this->payment_status, [...UnpaidOrders::WAITING_PAYMENT, 'cod'], true) && !in_array($this->status, [...self::STOCK_RELEASED_STATUSES, 'delivered'], true)
            && in_array($this->paymentMethod?->code, ShopPaymentMethod::FEE_CODES, true);
    }

    /**
     * @description Money the shop waits for now: the whole price of an unpaid order, the difference of a paid one whose price went up.
     * @return float 0 = nothing (also cash the carrier collects and an order that has ended).
     */
    public function amountToPay(): float
    {
        return match (true) {
            in_array($this->status, self::STOCK_RELEASED_STATUSES, true) => 0.0,
            $this->payment_status === 'paid' => max(0.0, (float) $this->amount_due),
            in_array($this->payment_status, UnpaidOrders::WAITING_ONLINE, true) => (float) $this->final_amount,
            default => 0.0,
        };
    }

    /**
     * @description Paid orders with money that waits: the shop owes the buyer a difference or the price of a canceled order, or the buyer should
     *   pay extra for an order that goes on.
     */
    public function scopeToSettle(Builder $query): Builder
    {
        return $query->where(fn (Builder $any) => $any->where('amount_due', '<', 0)
            ->orWhere(fn (Builder $more) => $more->where('amount_due', '>', 0)->whereNotIn('status', self::STOCK_RELEASED_STATUSES))
            ->orWhere(fn (Builder $ended) => $ended->whereIn('status', self::STOCK_RELEASED_STATUSES)->whereNull('money_settled_at')->where('payment_status', 'paid')->where('final_amount', '>', 0)));
    }

    /**
     * Returns valid order status options.
     */
    public static function getStatusOptions(): array
    {
        return [
            'pending' => 'Awaiting confirmation',
            'confirmed' => 'Confirmed',
            'processing' => 'Processing',
            'shipped' => 'Shipped',
            'delivered' => 'Delivered',
            'returned' => 'Returned',
            'canceled' => 'Canceled',
        ];
    }

    /**
     * Returns valid payment status options.
     */
    public static function getPaymentStatusOptions(): array
    {
        return [
            'pending' => 'Awaiting payment',
            'paid' => 'Paid',
            'failed' => 'Payment failed',
            'refunded' => 'Refunded',
            'cod' => 'Cash on delivery',
            'unpaid' => 'Not paid',
        ];
    }

    /**
     * @description Token that authorises the payment simulation of THIS order (VT-16): an HMAC of
     * the id and the order number with the application key, returned only to the buyer by
     * create-order. Without it a sequential order id is not enough to "pay" somebody else's order;
     * it is single-use in effect, because a paid order is no longer payable.
     * @return string 64 hex characters.
     */
    public function paymentSimulationToken(): string
    {
        return hash_hmac('sha256', "shop-payment-simulation|{$this->id}|{$this->order_number}", (string) config('app.key'));
    }

    /** @description Length of accessKey(). */
    public const ACCESS_KEY_LENGTH = 40;

    /**
     * @description Secret of the link that shows this order to its buyer (ShopPublicOrderController). Calculated from the key of
     *   the application, so it is not stored anywhere and every e-mail can carry it.
     * @return string ACCESS_KEY_LENGTH hex characters.
     */
    public function accessKey(): string
    {
        return substr(hash_hmac('sha256', "shop-order-page|{$this->id}|{$this->order_number}", (string) config('app.key')), 0, self::ACCESS_KEY_LENGTH);
    }

    /**
     * @description Address of the page of this order for its buyer, in the language of the order. The key is behind # - browsers
     *   do not send that part to any server.
     * @return string
     */
    public function publicUrl(): string
    {
        return PublicUrl::to('/shop/order/' . rawurlencode((string) $this->order_number), $this->lang ?: null) . '#' . $this->accessKey();
    }

    /**
     * @description Next order number: YYYYMM + the sequence of the month, at least four digits (the 10 000th order has five).
     *   The row of the series stays locked until the end of the surrounding transaction, so parallel orders wait for
     *   each other and never get the same number.
     * @note The month is the month of the installation - an order at 0:30 on 1 January (Prague) belongs to January, not to
     *   December of UTC (issue #86, audit 2026-12-03, 3rd round V1).
     * @return string
     */
    public static function generateOrderNumber(): string
    {
        $month = AppTime::display(now(), 'Ym');

        // A new month, or orders from before the series: go on after the last one.
        $number = NumberSeries::next($month, function () use ($month): int {
            $last = self::withTrashed()->where('order_number', 'like', $month . '%')->orderByRaw('LENGTH(order_number) DESC')->orderByDesc('order_number')->value('order_number');

            return $last === null ? 1 : (int) substr($last, 6) + 1;
        });

        return $month . str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Returns the human-readable label for the current status.
     */
    public function getStatusLabel(): string
    {
        return self::getStatusOptions()[$this->status] ?? $this->status;
    }

    /**
     * Returns the human-readable label for the current payment status.
     */
    public function getPaymentStatusLabel(): string
    {
        return self::getPaymentStatusOptions()[$this->payment_status] ?? $this->payment_status;
    }

    /** @var string[] States of an order that takes no goods (OrderStock). */
    public const STOCK_RELEASED_STATUSES = ['canceled', 'returned'];

    /**
     * @description Dates of the payment, the sending and the delivery follow the states, whoever changes them; a date given
     *   by hand stays. Going back removes the date that is not true any more. An order that is not to be paid online any more (or
     *   not this amount) has its payment page closed.
     * @return void
     */
    protected static function booted(): void
    {
        static::saving(function (self $order) {
            if ($order->isDirty('status')) {
                $sent = in_array($order->status, ['shipped', 'delivered'], true);
                if ($sent && !$order->shipped_at) { $order->shipped_at = now(); }
                if ($order->status === 'delivered' && !$order->delivered_at) { $order->delivered_at = now(); }
                if ($order->status === 'shipped' && !$order->isDirty('delivered_at')) { $order->delivered_at = null; }
                if (in_array($order->status, self::AWAITING_STATES, true)) { $order->shipped_at = $order->delivered_at = null; }
                // An order that ended waits for no payment, one opened again does and was not canceled any more.
                $ended = in_array($order->status, self::STOCK_RELEASED_STATUSES, true);
                if ($ended && in_array($order->payment_status, ['pending', 'failed', 'cod'], true)) {
                    $order->payment_status = 'unpaid';
                }
                if (!$ended && in_array($order->getOriginal('status'), self::STOCK_RELEASED_STATUSES, true)) {
                    $order->canceled_by_buyer_at = $order->cancel_reason = $order->money_settled_at = null;
                    if ($order->payment_status === 'unpaid') {
                        $order->payment_status = 'pending';
                    }
                }
            }
            if ($order->isDirty('payment_status')) {
                if ($order->payment_status === 'paid') {
                    $order->paid_at ??= now();
                } elseif ($order->payment_status !== 'refunded') {
                    $order->paid_at = null;
                }
            }
            $order->countMoney();
        });
        $close = function (self $order) {
            if ($order->payments()->where('status', ShopPayment::OPEN)->exists()) {
                CloseOnlinePayments::dispatch($order->id)->afterCommit();
            }
        };
        static::updated(function (self $order) use ($close) {
            if ($order->wasChanged(['final_amount', 'currency', 'payment_method_id'])
                || ($order->wasChanged(['status', 'payment_status', 'amount_due']) && $order->amountToPay() <= 0)) {
                $close($order);
            }
        });
        // The documents of the order follow its money and states, once everything about the change is stored.
        static::saved(function (self $order): void {
            if ($order->wasRecentlyCreated || $order->wasChanged(Invoicing::WATCHED)) {
                DB::afterCommit(fn () => Invoicing::follow($order->id));
            }
        });
        static::deleted(fn (self $order) => $order->isForceDeleting() ? null : $close($order));
    }

    /**
     * @description Keeps the money of the order true: paid = the whole price arrived, returned = all of it went back, and a new price of
     *   an order that was already paid leaves a difference to settle. Values set by hand (OnlineRefunds) stay.
     * @return void
     */
    private function countMoney(): void
    {
        if ($this->isDirty('payment_status') || !$this->exists) {
            $paid = $this->payment_status === 'paid';
            $returned = $this->payment_status === 'refunded';
            $this->paid_amount = $paid || $returned ? $this->paid_amount ?? $this->final_amount : null;
            if (!$this->isDirty('refunded_amount')) {
                $this->refunded_amount = $returned ? $this->paid_amount : 0;
            }
            $this->amount_due = 0;
        } elseif ($this->payment_status === 'paid' && $this->isDirty('final_amount')) {
            $before = (float) $this->amount_due;
            $returned = $this->refundsBeyondPrice();
            $due = round($before + (float) $this->final_amount - (float) $this->getOriginal('final_amount'), 2);
            // Money returned before the price was lowered is not owed again.
            $owed = max(0, -$due) - max(0, -$before);
            $this->amount_due = round($due + ($this->countEarlierRefund ? min($returned, max(0, $owed)) : 0), 2);
        }
    }

    /** @var bool Whether money returned earlier covers a price lowered now (false = it was for something else, e.g. a complaint). */
    public bool $countEarlierRefund = true;

    /**
     * @description Money that was returned without a lower price of the order: the shop sent it back first and did not change the order yet.
     * @return float 0 = none.
     */
    public function refundsBeyondPrice(): float
    {
        if ($this->payment_status !== 'paid') {
            return 0.0;
        }

        return max(0.0, round((float) $this->getOriginal('final_amount') - (float) ($this->paid_amount ?? $this->getOriginal('final_amount')) + (float) $this->refunded_amount - (float) $this->amount_due, 2));
    }

    /**
     * @description The whole present price was paid: an order entered as paid gets its price only with its lines.
     * @return void
     */
    public function markPaidInFull(): void
    {
        $this->update(['paid_amount' => $this->final_amount, 'amount_due' => 0]);
    }

    /**
     * @description Counts money that went back to the buyer; it settles what the shop owed after a lower price first. A refund that failed
     *   in the end (negative) is owed again when the shop holds more than the price.
     * @param float $amount Returned money.
     * @return void
     */
    public function countRefund(float $amount): void
    {
        $this->refunded_amount = max(0, round((float) $this->refunded_amount + $amount, 2));
        $due = (float) $this->amount_due;
        if ($amount > 0) {
            $due = $due < 0 ? min(0, $due + $amount) : $due;
        } else {
            $due = min($due, (float) $this->final_amount - ((float) $this->paid_amount - (float) $this->refunded_amount));
        }
        $this->amount_due = round($due, 2);
    }

    /**
     * @description Whether the order is a business document that has to be kept (it was paid or sent) - it can be
     *   canceled, never deleted for good.
     * @return bool
     */
    public function mustBeKept(): bool
    {
        return $this->paid_at !== null || $this->shipped_at !== null || in_array($this->payment_status, ['paid', 'refunded'], true)
            || in_array($this->status, ['shipped', 'delivered', 'returned'], true) || ($this->invoices_exists ?? $this->invoices()->exists())
            || ($this->shipments_exists ?? $this->shipments()->exists());
    }

    /**
     * @description Coupon this order has used up: a canceled order and one in the trash give the use back.
     * @return int|null
     */
    public function usedCouponId(): ?int
    {
        return $this->status === 'canceled' || $this->trashed() || !$this->coupon_id ? null : (int) $this->coupon_id;
    }

    /**
     * @description Lines of the order for OrderTotals: price, VAT rate and whether the discount of the
     *   order applies to them (by the scope of the time of the sale).
     * @return \Illuminate\Support\Collection<int, array{total: float, vat_rate: float, discountable: bool}>
     */
    public function pricedLines(): \Illuminate\Support\Collection
    {
        $discounted = CouponScope::fromStored($this->discount_scope)->among($this->items->pluck('product_id')->all());

        return $this->items->values()->map(fn (ShopOrderItem $item) => [
            'total'        => (float) $item->total_price,
            'vat_rate'     => (float) $item->vat_rate,
            'discountable' => in_array((int) $item->product_id, $discounted, true),
        ]);
    }

    /**
     * @description VAT of the order by rate (goods after the discount, shipping and fee included).
     * @return array<int, array{rate: float, base: float, vat: float}>
     */
    public function vatByRate(): array
    {
        if ($this->without_vat) {
            return [];
        }
        $lines = $this->pricedLines();

        return OrderTotals::vat($lines, OrderTotals::lineDiscounts($lines, (float) $this->discount_amount), (float) $this->shipping_amount + (float) $this->payment_fee);
    }

    /**
     * @description Discount of this order for changed goods, by the rule and the scope of the time of the
     *   sale - never by today's coupon. An order without the stored rule uses its coupon only when it
     *   still gives the stored discount; otherwise the stored amount stays (at most the price of the goods).
     * @param float $goods New price of the discounted goods with VAT.
     * @return float EUR.
     */
    public function discountFor(float $goods): float
    {
        if ($this->discount_type !== null) {
            return OrderTotals::discount($goods, $this->discount_type, $this->discount_value);
        }

        $stored = (float) $this->discount_amount;
        $coupon = $this->coupon;
        if ($coupon && $stored > 0
            && abs(OrderTotals::discount((float) $this->total_amount, $coupon->discount_type, $coupon->valueIn($this->currency)) - $stored) < 0.01) {
            return OrderTotals::discount($goods, $coupon->discount_type, $coupon->valueIn($this->currency));
        }

        return OrderTotals::discount($goods, 'fixed', $stored);
    }

    /** @description Languages an order can have: the ones of the e-shop with the built-in Czech. @return array<int, string> */
    public static function languages(): array
    {
        return array_values(array_unique(['cz', ...TranslationController::languageCodes('shop')]));
    }

    /**
     * @description Language of a customer: the one of the last order, Czech for a new one.
     * @param string $email E-mail of the customer.
     * @return string
     */
    public static function languageOf(string $email): string
    {
        $lang = self::where('customer_email', $email)->whereNotNull('lang')->orderByDesc('id')->value('lang');

        return in_array($lang, self::languages(), true) ? $lang : 'cz';
    }

    /**
     * @description Snapshot columns from contact form fields (first_name, last_name, email,
     *   phone, company, ico, dic) - only the keys that are present.
     * @param array<string, mixed> $data Validated request data.
     * @return array<string, mixed> `customer_*` attributes.
     */
    public static function contactSnapshot(array $data): array
    {
        $snapshot = [];
        foreach (['first_name', 'last_name', 'email', 'phone', 'company', 'ico', 'dic'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field];
                $snapshot["customer_{$field}"] = $field === 'email' && is_string($value) ? trim(strtolower($value)) : $value;
            }
        }
        return $snapshot;
    }

    /**
     * @description Buyer contact of this order: the snapshot, or the customer record for orders
     *   without one.
     * @return array{first_name: ?string, last_name: ?string, full_name: string, email: ?string, phone: ?string, company: ?string, ico: ?string, dic: ?string}
     */
    public function contact(): array
    {
        $hasSnapshot = $this->customer_first_name !== null || $this->customer_email !== null;
        $source = $hasSnapshot ? null : $this->customer;

        $first = $hasSnapshot ? $this->customer_first_name : $source?->first_name;
        $last  = $hasSnapshot ? $this->customer_last_name : $source?->last_name;

        return [
            'first_name' => $first,
            'last_name'  => $last,
            'full_name'  => trim(($first ?? '') . ' ' . ($last ?? '')),
            'email'      => $hasSnapshot ? $this->customer_email : $source?->email,
            'phone'      => $hasSnapshot ? $this->customer_phone : $source?->phone,
            'company'    => $hasSnapshot ? $this->customer_company : $source?->company,
            'ico'        => $hasSnapshot ? $this->customer_ico : $source?->ico,
            'dic'        => $hasSnapshot ? $this->customer_dic : $source?->dic,
        ];
    }

    /** @description Store the goods are picked up in (also a closed one). */
    public function pickupWarehouse(): BelongsTo
    {
        return $this->belongsTo(ShopWarehouse::class, 'pickup_warehouse_id')->withTrashed();
    }

    /** @description Where to pick the goods up, with the opening hours of the store of the shop. */
    public function pickupText(): ?string
    {
        return implode(' – ', array_filter([$this->pickup_point, $this->pickupWarehouse?->opening_hours])) ?: null;
    }

    /**
     * @description Orders with something to do in some warehouses: goods wait there, a parcel left from there, or the buyer comes there.
     * @param Builder $query Query.
     * @param array<int, int|null> $places Warehouses, NULL = the main one.
     * @return Builder
     */
    public function scopeInWarehouses(Builder $query, array $places): Builder
    {
        $others = array_values(array_filter($places));

        return $query->where(function ($any) use ($places, $others): void {
            $any->whereIn('shop_orders.pickup_warehouse_id', $others)
                ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('shop_order_item_sources as s')->join('shop_order_items as i', 'i.id', '=', 's.order_item_id')
                    ->whereColumn('i.order_id', 'shop_orders.id')->whereIn('s.warehouse_id', $others))
                ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('shop_shipments as p')->whereColumn('p.order_id', 'shop_orders.id')->whereIn('p.warehouse_id', $others));
            if (in_array(null, $places, true)) {
                // Pieces of the main warehouse are the ones no other place has or has sent.
                $any->orWhere('shop_orders.pickup_warehouse_id', ShopWarehouse::main()->id)
                    ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('shop_order_items as i')->whereColumn('i.order_id', 'shop_orders.id')->whereRaw('i.quantity >
                        COALESCE((SELECT SUM(s.pieces) FROM shop_order_item_sources s WHERE s.order_item_id = i.id), 0)
                        + COALESCE((SELECT SUM(si.quantity) FROM shop_shipment_items si JOIN shop_shipments p ON p.id = si.shipment_id WHERE si.order_item_id = i.id AND p.warehouse_id IS NOT NULL), 0)'));
            }
        });
    }

    /**
     * @description Where the goods go and which address is on the document, when it is another one. Goods picked up in the shop go
     *   nowhere: the address a company gave with them is the one of the document.
     * @return array{delivery: array{address: string, city: ?string, postal_code: ?string, country: ?string}|null, billing: array{address: string, city: ?string, postal_code: ?string, country: ?string}|null}
     */
    public function addresses(): array
    {
        $of = fn (string $kind) => trim((string) $this->{"{$kind}_address"}) === '' ? null
            : ['address' => $this->{"{$kind}_address"}, 'city' => $this->{"{$kind}_city"}, 'postal_code' => $this->{"{$kind}_postal_code"}, 'country' => $this->{"{$kind}_country"}];
        $pickup = OrderProgress::isStorePickup($this);

        return ['delivery' => $pickup ? null : $of('shipping'), 'billing' => $of('billing') ?? ($pickup ? $of('shipping') : null)];
    }

    /** @description States in which the contact of the buyer is not needed for the delivery any more. */
    public const FINISHED_STATES = ['delivered', 'returned', 'canceled'];

    /** @description Data that are no part of the accounting document. */
    private const EXTRA_CONTACT = ['customer_phone', 'notes', 'customer_note'];

    /**
     * @description Canceled orders nobody ever paid - no accounting document, nothing to keep them for.
     */
    public function scopeNeverPaid($query)
    {
        return $query->where('status', 'canceled')->whereNull('paid_at')->whereNotIn('payment_status', ['paid', 'refunded'])->whereDoesntHave('invoices')
            ->whereDoesntHave('payments', fn ($payments) => $payments->whereNotNull('paid_at'));
    }

    /**
     * @description Orders whose personal data may be erased: not erased yet and no withdrawal or complaint waits for the shop.
     */
    public function scopeErasable($query)
    {
        return $query->withTrashed()->whereNull('anonymized_at')
            ->whereDoesntHave('withdrawals', fn ($withdrawals) => $withdrawals->where('status', '!=', ShopWithdrawal::STATUS_RESOLVED))
            ->whereDoesntHave('complaints', fn ($complaints) => $complaints->open());
    }

    /**
     * @description Erases the personal data of the order for good (the retention): who bought it, where it went, the messages, the
     *   answers of the gateway, its settled withdrawals and complaints and its history. The number, the goods, the amounts and the country stay.
     * @return void
     */
    public function anonymize(): void
    {
        DB::transaction(function (): void {
            RecordHistory::withoutRecording(fn () => $this->forceFill(array_fill_keys([
                ...self::AUDIT_MASKED, 'billing_country', 'tracking_number', 'cancel_reason', 'checkout_key',
            ], null) + ['anonymized_at' => now()])->forceFill([
                // A name keeps contact() away from the record of the customer.
                'customer_first_name' => 'Anonymized', 'customer_last_name' => 'customer',
            ])->save());
            $this->shipments()->update(['tracking_number' => null]);
            ShopInvoice::anonymizeOf($this->id);
            ShopReview::where('order_id', $this->id)->delete();
            $payments = $this->payments()->pluck('id');
            DB::table('shop_payments')->whereIn('id', $payments)->update(['gateway_response' => null]);
            DB::table('shop_payment_logs')->whereIn('payment_id', $payments)->update(['gateway_response' => null]);
            DB::table('shop_payment_refunds')->whereIn('payment_id', $payments)->update(['note' => null]);
            $this->withdrawals()->where('status', ShopWithdrawal::STATUS_RESOLVED)->delete();
            $this->complaints()->where('status', ShopComplaint::RESOLVED)->delete();
            RecordHistory::forget($this);
            RecordHistory::record($this, RecordHistory::ANONYMIZED, []);
        });
    }

    /**
     * @description Finished orders of the erased customers lose the phone and the notes: the name, the address and the e-mail
     *   are part of the document and of possible claims, these are not. An order on its way keeps them until it is finished.
     * @return int Number of changed orders.
     */
    public static function dropExtraContact(): int
    {
        $count = 0;
        self::withTrashed()->whereNull('anonymized_at')->whereIn('status', self::FINISHED_STATES)
            ->where(fn ($q) => $q->whereNotNull('customer_phone')->orWhereNotNull('notes')->orWhereNotNull('customer_note'))
            ->whereHas('customer', fn ($customer) => $customer->withTrashed()->where('email', 'like', '%@' . ShopCustomer::ANONYMIZED_EMAIL_DOMAIN))
            ->chunkById(200, function ($orders) use (&$count): void {
                foreach ($orders as $order) {
                    RecordHistory::withoutRecording(fn () => $order->forceFill(array_fill_keys(self::EXTRA_CONTACT, null))->save());
                    RecordHistory::hideFields($order, self::EXTRA_CONTACT);
                    $count++;
                }
            });

        return $count;
    }

    /** @description States of an order that still waits for the shop (calendar "waiting for you", list preset `open`). */
    public const AWAITING_STATES = ['pending', 'confirmed', 'processing'];

    /**
     * @description Orders the shop still has to process (AWAITING_STATES).
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeAwaitingProcessing($query)
    {
        return $query->whereIn('status', self::AWAITING_STATES);
    }
}
