<?php
/**
 * @file ShopCustomer.php
 * @path app/Apps/Shop/Models/ShopCustomer.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model representing shop customers and their associated data.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - its own history (RecordHistory).
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;
use App\Apps\Shop\Support\Currencies;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;
use App\Support\History\RecordHistory;

/**
 * @description Stores customer profiles, contact info, and transaction history.
 *
 * @property int $id The unique identifier.
 * @property string $email Customer email address.
 * @property float $total_spent Aggregate of completed orders.
 */
class ShopCustomer extends Model
{
    use SoftDeletes, HasAuthorship, HasHistory;

    /**
     * @var string The table associated with the model.
     */
    protected $table = 'shop_customers';

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    /**
     * @description Personal data: the audit log notes that these attributes changed, never their
     *   values (App\Support\Audit\ModelChanges) - an erased / purged record leaves no copy in the logs.
     */
    public const AUDIT_MASKED = ['email', 'first_name', 'last_name', 'phone', 'company', 'ico', 'dic', 'address', 'city', 'postal_code', 'notes'];

    protected $fillable = [
        'user_id',
        'email',
        'first_name',
        'last_name',
        'phone',
        'company',
        'ico',
        'dic',
        'address',
        'city',
        'postal_code',
        'country',
        'is_active',
        'total_spent',
        'spent_by_currency',
        'notes',
    ];

    /**
     * @var array<string, string> The attributes that should be cast to native types.
     */
    protected $casts = [
        'is_active' => 'boolean',
        'total_spent' => 'decimal:2',
        'spent_by_currency' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /**
     * Get the orders associated with this customer.
     *
     * @return HasMany
     */
    public function orders(): HasMany
    {
        return $this->hasMany(ShopOrder::class, 'customer_id');
    }

    /**
     * Updates the total_spent field by calculating the sum of relevant customer orders.
     *
     * @return void
     */
    public function recalculateTotalSpent(): void
    {
        $sums = ShopOrder::where('customer_id', $this->id)
            ->whereIn('status', ['confirmed', 'processing', 'shipped', 'delivered'])
            ->groupBy('currency')
            ->selectRaw('currency, SUM(final_amount - shipping_amount - payment_fee) as total')
            ->pluck('total', 'currency')->map(fn ($total) => round((float) $total, 2));

        // Sums of different currencies are never added together; total_spent is the EUR one.
        $this->update(['total_spent' => $sums->get(Currencies::BASE, 0), 'spent_by_currency' => $sums->filter()->all() ?: null]);
    }

    /**
     * Returns the full name of the customer.
     *
     * @return string
     */
    public function getFullName(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    /**
     * Scope a query to only include active customers.
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** @var string Domain of the replacement e-mail of an anonymised customer (RFC 2606, never delivered). */
    public const ANONYMIZED_EMAIL_DOMAIN = 'anonymized.invalid';

    /**
     * @description Whether orders (also trashed ones) reference this customer - such a customer
     *   cannot be deleted permanently, the orders are accounting documents (finding #22).
     * @return bool
     */
    public function hasRetainedOrders(): bool
    {
        return ShopOrder::withTrashed()->where('customer_id', $this->id)->exists();
    }

    /**
     * @description Whether the customer was anonymised.
     * @return bool
     */
    public function isAnonymized(): bool
    {
        return str_ends_with((string) $this->email, '@' . self::ANONYMIZED_EMAIL_DOMAIN);
    }

    /**
     * @description GDPR erasure of a customer whose orders must be kept: every personal field
     *   of the master record is replaced / cleared, the account is deactivated and unlinked from
     *   the user account. The orders keep their own contact / address snapshot - that data is
     *   part of the accounting documents (legal obligation, GDPR Art. 17(3)(b)).
     * @note The history of the customer (issue #82) holds his old personal values - it is
     *   forgotten, only the entry "anonymised" (who, when; no values) stays.
     * @return void
     */
    public function anonymize(): void
    {
        RecordHistory::withoutRecording(fn () => $this->forceFill([
            'email'       => "customer-{$this->id}@" . self::ANONYMIZED_EMAIL_DOMAIN,
            'first_name'  => 'Anonymized',
            'last_name'   => 'customer',
            'phone'       => null,
            'company'     => null,
            'ico'         => null,
            'dic'         => null,
            'address'     => null,
            'city'        => null,
            'postal_code' => null,
            'country'     => null,
            'notes'       => null,
            'user_id'     => null,
            'is_active'   => false,
        ])->save());
        // Settled withdrawals hold a copy of the contact and are no accounting document; an open one
        // stays until the shop settles it (then the retention deletes it).
        ShopWithdrawal::where('status', ShopWithdrawal::STATUS_RESOLVED)
            ->whereIn('order_id', ShopOrder::withTrashed()->where('customer_id', $this->id)->select('id'))->delete();
        RecordHistory::forget($this);
        RecordHistory::record($this, RecordHistory::ANONYMIZED, []);
    }
}
