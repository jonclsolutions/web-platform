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

use App\Support\Time\AppTime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;
use App\Apps\Shop\Support\CouponScope;
use App\Apps\Shop\Support\CountryVat;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Support\OrderTotals;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;

/**
 * @description Manages order lifecycle, pricing, shipping information, and inventory interaction.
 * * @property int $id Unique order identifier.
 * @property string $order_number Chronological unique order number.
 * @property string $status Current status of the order.
 * @property string $currency Currency of all amounts of the order.
 * @property float $final_amount Total price including taxes and shipping.
 * @property string|null $discount_type Rule of the discount at the time of the sale: percent / fixed (null = none, or an order from before the column).
 * @property string|null $discount_value Percent or EUR of that rule.
 * @property array|null $discount_scope Goods of the discount at the time of the sale (CouponScope::toStored(), null = all).
 * @property float $payment_fee Fee of the payment (cash on delivery) with VAT.
 * @property string|null $pickup_point Pickup point of the carrier the buyer chose.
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
    public const AUDIT_MASKED = ['customer_first_name', 'customer_last_name', 'customer_email', 'customer_phone', 'customer_company', 'customer_ico', 'customer_dic', 'shipping_address', 'shipping_city', 'shipping_postal_code', 'pickup_point', 'notes'];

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
        'status',
        'payment_status',
        'currency',
        // Country whose VAT rates the lines have (CountryVat).
        'vat_country',
        'total_amount',
        'shipping_amount',
        'payment_fee',
        'tax_amount',
        'discount_amount',
        'discount_type',
        'discount_value',
        'discount_scope',
        'final_amount',
        'coupon_id',
        'payment_method_id',
        'shipping_method_id',
        'shipping_address',
        'shipping_city',
        'shipping_postal_code',
        'shipping_country',
        'pickup_point',
        'notes',
        'lang',
        'terms_accepted_at',
        'terms_version',
        'terms_hash',
        'payment_reminder_sent_at',
        'paid_at',
        'shipped_at',
        'delivered_at',
    ];

    /**
     * @var array<string, string> The attributes that should be cast to native types.
     */
    /** @description Defaults of a new order (the column default is not read back after the insert). */
    protected $attributes = ['currency' => Currencies::BASE, 'vat_country' => CountryVat::HOME];

    protected $casts = [
        'total_amount' => 'decimal:2',
        'shipping_amount' => 'decimal:2',
        'payment_fee' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'discount_value' => 'decimal:2',
        'discount_scope' => 'array',
        'final_amount' => 'decimal:2',
        'terms_accepted_at' => 'datetime',
        'payment_reminder_sent_at' => 'datetime',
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
     * @description Withdrawals from the contract the buyer sent for this order (oldest first).
     */
    public function withdrawals(): HasMany
    {
        return $this->hasMany(ShopWithdrawal::class, 'order_id')->orderBy('id');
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
     * Get the shipping method used.
     */
    public function shippingMethod(): BelongsTo
    {
        return $this->belongsTo(ShopShippingMethod::class, 'shipping_method_id');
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

    /**
     * Generates a new unique order number based on the current date sequence.
     * The month of the prefix is the month of the installation - an order at 0:30 on 1 January
     * (Prague) belongs to January, not to December of UTC (issue #86, audit 2026-12-03, 3rd round V1).
     */
    public static function generateOrderNumber(): string
    {
        $prefix = AppTime::display(now(), 'Ym');

        $lastOrder = self::withTrashed()
            ->where('order_number', 'like', $prefix . '%')
            ->orderBy('order_number', 'desc')
            ->first();

        $nextNumber = 1;
        if ($lastOrder) {
            $lastSequence = (int) substr($lastOrder->order_number, -4);
            $nextNumber = $lastSequence + 1;
        }

        return $prefix . str_pad($nextNumber, 4, '0', STR_PAD_LEFT);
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

    /** @var string[] Statuses in which the ordered pieces are taken out of stock. */
    public const STOCK_HOLDING_STATUSES = ['pending', 'confirmed', 'processing', 'shipped', 'delivered'];

    /** @var string[] Statuses in which the ordered pieces are back in stock. */
    public const STOCK_RELEASED_STATUSES = ['canceled', 'returned'];

    /** @var string[] Statuses in which the ordered pieces are still in the warehouse (taken out of the stock, not sent yet). */
    public const STOCK_ON_SITE_STATUSES = ['pending', 'confirmed', 'processing'];

    /**
     * @description Whether deleting the order for good puts its pieces back: only while they have
     *   not left the warehouse. A sent or delivered order is gone goods - its record can be deleted,
     *   the pieces do not come back by it.
     * @return bool
     */
    public function returnsStockWhenDeleted(): bool
    {
        return in_array($this->status, self::STOCK_ON_SITE_STATUSES, true);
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

    /**
     * @description Restores stock levels for all items in the order (cancel / return /
     *   permanent delete of a still active order).
     * @return void
     */
    public function restoreStock(): void
    {
        $this->moveStock(+1);
        Log::info("Stock restored for order: {$this->order_number}");
    }

    /**
     * @description Takes the ordered pieces out of stock again - a cancelled / returned
     *   order that is reopened (see ShopOrderController::update()).
     * @return void
     */
    public function deductStock(): void
    {
        $this->moveStock(-1);
        Log::info("Stock deducted again for order: {$this->order_number}");
    }

    /**
     * @description Adds (+1) or removes (-1) the quantity of every item to / from the
     *   variant (then re-sums the parent product) or the product.
     * @param int $direction +1 = back to stock, -1 = out of stock.
     * @return void
     */
    private function moveStock(int $direction): void
    {
        foreach ($this->items as $item) {
            $item->adjustStock($direction * $item->quantity);
        }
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
