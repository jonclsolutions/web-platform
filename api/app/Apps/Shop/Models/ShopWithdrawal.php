<?php

/**
 * @file ShopWithdrawal.php
 * @path app/Apps/Shop/Models/ShopWithdrawal.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A withdrawal from the contract sent by a consumer on the storefront
 *   (/shop/withdrawal): who, from which order, what it concerns and when - and whether the shop has
 *   settled it (goods returned, money refunded).
 * @dependencies ShopOrder, ShopWithdrawalController.
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $order_id Order found by its number AND the e-mail of the buyer (null = to be checked by hand).
 * @property string $order_number Number as written by the consumer.
 * @property string $name Name of the consumer.
 * @property string $email Address the confirmation went to.
 * @property string|null $scope Goods it concerns (null = the whole order).
 * @property string|null $lang Language of the storefront.
 * @property string $status STATUS_NEW / STATUS_RESOLVED.
 * @property string|null $note Internal note of the shop.
 * @property Carbon|null $resolved_at When it was settled (UTC).
 * @property Carbon $created_at Moment of sending (UTC) - the date and time of the confirmation.
 */
class ShopWithdrawal extends Model
{
    /** @description Waits for the shop. */
    public const STATUS_NEW = 'new';

    /** @description Settled (refunded, or refused - the note says why). */
    public const STATUS_RESOLVED = 'resolved';

    /** @var string[] All states. */
    public const STATUSES = [self::STATUS_NEW, self::STATUS_RESOLVED];

    /** @description Days the money must be back after the withdrawal (Directive 2011/83/EU Art. 13(1), § 1832 of the Czech Civil Code). */
    public const REFUND_DAYS = 14;

    /** @description Personal data: the audit log notes that they changed, never their values. */
    public const AUDIT_MASKED = ['name', 'email', 'scope', 'note'];

    /** @var string */
    protected $table = 'shop_withdrawals';

    /** @var array<int, string> */
    protected $fillable = ['order_id', 'order_number', 'name', 'email', 'scope', 'lang', 'status', 'note', 'resolved_at'];

    /** @var array<string, string> */
    protected $casts = ['resolved_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime'];

    /** @description The matched order (also in the trash). */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id')->withTrashed();
    }

    /**
     * @description Withdrawals the shop still has to settle.
     * @param Builder $query Query.
     * @return Builder
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_NEW);
    }

    /**
     * @description Last moment to refund the payment.
     * @return Carbon
     */
    public function refundBy(): Carbon
    {
        return $this->created_at->copy()->addDays(self::REFUND_DAYS);
    }

    /**
     * @description The order the consumer means: the number and the e-mail of the buyer must both
     *   match. The consumer is never told whether it was found - the form must not reveal who
     *   ordered what.
     * @param string $orderNumber Number as written.
     * @param string $email E-mail as written.
     * @return ShopOrder|null
     */
    public static function matchOrder(string $orderNumber, string $email): ?ShopOrder
    {
        $order = ShopOrder::with('customer')->where('order_number', preg_replace('/[\s#]+/', '', $orderNumber))->first();

        return $order && mb_strtolower((string) ($order->contact()['email'] ?? '')) === mb_strtolower($email) ? $order : null;
    }
}
