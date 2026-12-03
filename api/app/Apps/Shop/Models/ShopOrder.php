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
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;

/**
 * @description Manages order lifecycle, pricing, shipping information, and inventory interaction.
 * * @property int $id Unique order identifier.
 * @property string $order_number Chronological unique order number.
 * @property string $status Current status of the order.
 * @property float $final_amount Total price including taxes and shipping.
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
    public const AUDIT_MASKED = ['customer_first_name', 'customer_last_name', 'customer_email', 'customer_phone', 'customer_company', 'customer_ico', 'customer_dic', 'shipping_address', 'shipping_city', 'shipping_postal_code', 'notes'];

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
        'total_amount',
        'shipping_amount',
        'tax_amount',
        'discount_amount',
        'final_amount',
        'coupon_id',
        'payment_method_id',
        'shipping_method_id',
        'shipping_address',
        'shipping_city',
        'shipping_postal_code',
        'shipping_country',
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
    protected $casts = [
        'total_amount' => 'decimal:2',
        'shipping_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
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
