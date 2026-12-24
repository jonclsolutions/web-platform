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

use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Support\CurrencyPrices;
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
        'target_ids',
        'currency_prices',
        'valid_from',
        'valid_until',
        'is_active',
    ];

    /**
     * @var array<string, string> The attributes that should be cast to native types.
     */
    protected $casts = [
        'target_ids' => 'array',
        'currency_prices' => CurrencyPrices::class,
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

    /** @description Reasons why a coupon cannot be used (refusal()). */
    public const INVALID = 'invalid';
    public const NOT_STARTED = 'not_started';
    public const EXPIRED = 'expired';
    public const USED_UP = 'used_up';
    public const MIN_AMOUNT = 'min_amount';
    public const OTHER_GOODS = 'other_goods';
    public const OTHER_CURRENCY = 'other_currency';

    /**
     * @description Value of the discount in a currency: percent are the same everywhere, an amount has to be
     *   filled in for the currency.
     * @param string $currency Currency code.
     * @return float|null Null = the coupon has no value in it.
     */
    public function valueIn(string $currency): ?float
    {
        if ($this->discount_type === 'percent' || $currency === Currencies::BASE) {
            return (float) $this->discount_value;
        }

        return isset($this->currency_prices[$currency]['discount_value']) ? (float) $this->currency_prices[$currency]['discount_value'] : null;
    }

    /**
     * @description Minimum price of the goods in a currency.
     * @param string $currency Currency code.
     * @return float|null Null = there is a minimum, but not filled in for the currency.
     */
    public function minimumIn(string $currency): ?float
    {
        if ((float) $this->min_order_amount <= 0 || $currency === Currencies::BASE) {
            return (float) $this->min_order_amount;
        }

        return isset($this->currency_prices[$currency]['min_order_amount']) ? (float) $this->currency_prices[$currency]['min_order_amount'] : null;
    }

    /**
     * @description Why the coupon cannot be used - one check for the storefront and the administration.
     * @param float|null $goods Price of all goods (null = the amount is not checked).
     * @param float|null $discountable Price of the goods the coupon applies to (null = not checked).
     * @param string $currency Currency of the order.
     * @return string|null One of the reasons above, null = the coupon can be used.
     */
    public function refusal(?float $goods = null, ?float $discountable = null, string $currency = Currencies::BASE): ?string
    {
        return match (true) {
            !$this->is_active || $this->trashed()                                      => self::INVALID,
            $this->validity() !== null                                                 => $this->validity(),
            $this->max_usage > 0 && $this->usage_count >= $this->max_usage             => self::USED_UP,
            $this->valueIn($currency) === null || $this->minimumIn($currency) === null => self::OTHER_CURRENCY,
            $goods !== null && $goods < $this->minimumIn($currency)                    => self::MIN_AMOUNT,
            $discountable !== null && $discountable <= 0                               => self::OTHER_GOODS,
            default                                                                    => null,
        };
    }

    /**
     * @description English text of a reason for the API answers.
     * @param string $reason Reason of refusal().
     * @param string $currency Currency of the order.
     * @return string
     */
    public function refusalMessage(string $reason, string $currency = Currencies::BASE): string
    {
        return match ($reason) {
            self::NOT_STARTED => 'The coupon is not valid yet.',
            self::EXPIRED     => 'The coupon has already expired.',
            self::USED_UP     => 'The coupon has been exhausted.',
            self::MIN_AMOUNT  => 'The minimum order amount is ' . number_format((float) $this->minimumIn($currency), 2) . " {$currency}.",
            self::OTHER_GOODS => 'The coupon does not apply to the ordered goods.',
            self::OTHER_CURRENCY => 'The coupon cannot be used in this currency.',
            default           => 'The coupon is invalid or inactive.',
        };
    }
}
