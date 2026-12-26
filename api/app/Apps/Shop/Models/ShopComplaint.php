<?php

/**
 * @file ShopComplaint.php
 * @path app/Apps/Shop/Models/ShopComplaint.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A complaint of a customer about a defect of the goods.
 * @note The law (§ 19 of the Czech Consumer Protection Act No. 634/1992 Coll.): settled and the consumer told within 30 days unless a
 *   longer time is agreed; a written confirmation of the receipt and of the settlement.
 * @dependencies ShopOrder, ShopComplaintController
 */

namespace App\Apps\Shop\Models;

use App\Models\Concerns\HasAuthorship;
use App\Support\Time\AppTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $number Number of the document ("REK-2026-0001").
 * @property int|null $order_id Null = the order is not in the e-shop.
 * @property string|null $order_number
 * @property int|null $product_id
 * @property int|null $variant_id
 * @property string $product_name Goods with the variant.
 * @property int $quantity
 * @property string $name Name of the customer.
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $lang Language of the order.
 * @property string $description What the customer claims.
 * @property string $demand One of DEMANDS.
 * @property \Illuminate\Support\Carbon $received_on
 * @property \Illuminate\Support\Carbon $due_on
 * @property string $status OPEN / RESOLVED.
 * @property string|null $resolution One of RESOLUTIONS.
 * @property string|null $statement Told to the customer.
 * @property int|null $repair_days How long the repair took.
 * @property \Illuminate\Support\Carbon|null $resolved_at
 * @property string|null $note Internal note.
 */
class ShopComplaint extends Model
{
    use HasAuthorship;

    /** @description Waits for the shop. */
    public const OPEN = 'open';
    /** @description Settled. */
    public const RESOLVED = 'resolved';
    /** @description All states. */
    public const STATUSES = [self::OPEN, self::RESOLVED];

    /** @description The goods were / are to be repaired. */
    public const REPAIR = 'repair';
    /** @description Other goods instead of the defective ones. */
    public const REPLACEMENT = 'replacement';
    /** @description What the customer may want. */
    public const DEMANDS = [self::REPAIR, self::REPLACEMENT, 'discount', 'refund'];
    /** @description The complaint is not justified. */
    public const REJECTED = 'rejected';
    /** @description How it may be settled. */
    public const RESOLUTIONS = [...self::DEMANDS, self::REJECTED];

    /** @description Days to settle a complaint of a consumer (§ 19 (3) of the Consumer Protection Act). */
    public const DAYS = 30;

    /** @description Days before the end of the period the shop is warned. */
    public const WARN_DAYS = 7;

    /** @description Personal data: the audit log notes that they changed, never their values. */
    public const AUDIT_MASKED = ['name', 'email', 'phone', 'description', 'statement', 'note'];

    /** @var string */
    protected $table = 'shop_complaints';

    /** @var array<int, string> */
    protected $fillable = ['number', 'order_id', 'order_number', 'product_id', 'variant_id', 'product_name', 'quantity', 'name', 'email', 'phone', 'lang',
        'description', 'demand', 'received_on', 'due_on', 'status', 'resolution', 'statement', 'repair_days', 'resolved_at', 'note'];

    /** @var array<string, string> */
    protected $attributes = ['status' => self::OPEN];

    /** @var array<string, string> */
    protected $casts = ['quantity' => 'integer', 'repair_days' => 'integer', 'received_on' => 'date', 'due_on' => 'date', 'resolved_at' => 'datetime',
        'created_at' => 'datetime', 'updated_at' => 'datetime'];

    /** @description The order (also from the trash). */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id')->withTrashed();
    }

    /** @description Line of the order with the goods (a complaint keeps the goods, not the line). */
    public function orderedLine(): ?ShopOrderItem
    {
        return ShopOrderItem::where('order_id', $this->order_id)->where('product_id', $this->product_id)->where('product_variant_id', $this->variant_id)->orderByDesc('quantity')->first();
    }

    /**
     * @description Complaints that wait for the shop.
     * @param Builder $query Query.
     * @return Builder
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::OPEN);
    }

    /**
     * @description Open complaints whose period ends within WARN_DAYS or is over.
     * @param Builder $query Query.
     * @return Builder
     */
    public function scopeDue(Builder $query): Builder
    {
        return $query->open()->whereDate('due_on', '<=', AppTime::display(now()->addDays(self::WARN_DAYS), 'Y-m-d'));
    }

    /**
     * @description Settled complaints of the erased customers lose the phone and the internal note. The name and the e-mail stay with
     *   the order as long as claims are possible (GDPR Art. 17(3)(e)); the retention then deletes the whole complaint.
     * @return int Number of changed complaints.
     */
    public static function dropExtraContact(): int
    {
        return self::where('status', self::RESOLVED)->where(fn ($q) => $q->whereNotNull('phone')->orWhereNotNull('note'))
            ->whereHas('order.customer', fn ($customer) => $customer->withTrashed()->where('email', 'like', '%@' . ShopCustomer::ANONYMIZED_EMAIL_DOMAIN))
            ->update(['phone' => null, 'note' => null]);
    }
}
