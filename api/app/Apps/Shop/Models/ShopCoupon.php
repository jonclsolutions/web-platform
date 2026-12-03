<?php
/**
 * @file ShopCoupon.php
 * @path app/Apps/Shop/Models/ShopCoupon.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model representing discount coupons for the shop.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - its own history (RecordHistory).
 */

namespace App\Apps\Shop\Models;

use App\Support\Time\AppTime;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Carbon\Carbon;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;

/**
 * @description Manages discount codes, including validation logic for usage and time-based constraints.
 * 
 * @property string $code The unique coupon code.
 * @property bool $is_active Whether the coupon is enabled.
 */
class ShopCoupon extends Model
{
    use SoftDeletes, HasAuthorship, HasHistory;

    /** @description Attributes the application changes by itself - no author / history change (issue #82). */
    public const UNTRACKED_ATTRIBUTES = ['usage_count'];

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    protected $fillable = [
        'code',
        'description',
        'discount_type',
        'discount_value',
        'max_usage',
        'usage_count',
        'min_order_amount',
        'applies_to',
        'valid_from',
        'valid_until',
        'is_active',
    ];

    /**
     * @var array<string, string> The attributes that should be cast to native types.
     */
    protected $casts = [
        'is_active' => 'boolean',
        'discount_value' => 'decimal:2',
        'min_order_amount' => 'decimal:2',
        'valid_from' => 'datetime',
        'valid_until' => 'datetime',
        'max_usage' => 'integer',
        'usage_count' => 'integer',
    ];

    /**
     * @description "Platí od": a day of the form ("2026-12-01") is 00:00 of that day in the zone of
     *   the installation - the shop and its customers live there, whatever the zone of the admin
     *   (issue #86, audit 2026-12-03 U4); stored in UTC.
     * @return Attribute
     */
    protected function validFrom(): Attribute
    {
        return Attribute::make(set: fn ($value) => AppTime::installationDay($value)?->format('Y-m-d H:i:s'));
    }

    /**
     * @description "Platí do": a day of the form is valid as a whole - 23:59:59 of that day in the
     *   zone of the installation (audit U5; before, the last day did not count).
     * @return Attribute
     */
    protected function validUntil(): Attribute
    {
        return Attribute::make(set: fn ($value) => AppTime::installationDay($value, true)?->format('Y-m-d H:i:s'));
    }

    /**
     * @description A day of validity as the day of the installation ("2026-12-31") - the admin shows
     *   and edits days, never a time of another zone (audit U4).
     * @param \DateTimeInterface|null $value valid_from / valid_until.
     * @return string|null
     */
    public static function validityDay(?\DateTimeInterface $value): ?string
    {
        return AppTime::display($value, 'Y-m-d');
    }

    /**
     * @description Whether the coupon is within its validity now. Compared by whole seconds - the
     *   columns keep whole seconds, so "until 23:59:59" lasts to the end of that second instead of
     *   ending half a second early (audit 2026-12-03, 2nd round R7).
     * @param \DateTimeInterface|null $now Moment to check (default: now).
     * @return string|null "not_started", "expired", or null when within the validity.
     */
    public function validity(?\DateTimeInterface $now = null): ?string
    {
        $second = Carbon::instance($now ?? Carbon::now())->startOfSecond();
        if ($this->valid_from && $second->lt($this->valid_from)) {
            return 'not_started';
        }
        if ($this->valid_until && $second->gt($this->valid_until)) {
            return 'expired';
        }

        return null;
    }

    /**
     * Validate if the coupon is applicable based on activity, duration, usage limits, and order value.
     *
     * @param float $currentTotal The total amount of the current order.
     * @return bool
     */
    public function isValid(float $currentTotal = 0): bool
    {
        if (!$this->is_active) {
            return false;
        }

        if ($this->validity() !== null) {
            return false;
        }

        if ($this->max_usage > 0 && $this->usage_count >= $this->max_usage) {
            return false;
        }

        if ($this->min_order_amount > 0 && $currentTotal < (float)$this->min_order_amount) {
            return false;
        }

        return true;
    }
}