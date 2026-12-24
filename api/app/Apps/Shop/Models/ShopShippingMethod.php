<?php
/**
 * @file ShopShippingMethod.php
 * @path app/Apps/Shop/Models/ShopShippingMethod.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model representing available shipping methods for the shop.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - its own history (RecordHistory).
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Support\CurrencyPrices;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;

/**
 * @description Stores configuration for shipping options, including costs, weight limits, and delivery duration.
 */
class ShopShippingMethod extends Model
{
    use SoftDeletes, HasAuthorship, HasHistory;

    /** @description `shipping_type` of the pickup in the store of the shop. */
    public const STORE_PICKUP = 'store';

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    protected $fillable = [
        'code',
        'name',
        'description',
        'shipping_type',
        'countries',
        'base_price',
        'free_shipping_threshold',
        'max_weight',
        'requires_pickup_point',
        'tracking_url',
        'logo_path',
        'delivery_days_min',
        'delivery_days_max',
        'is_active',
        'sort_order',
        'allows_cod',
        'cod_price',
        'currency_prices',
    ];

    /**
     * @var array<string, string> The attributes that should be cast to native types.
     */
    protected $casts = [
        'countries' => 'array',
        'base_price' => 'decimal:2',
        'free_shipping_threshold' => 'decimal:2',
        'max_weight' => 'decimal:2',
        'requires_pickup_point' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
        'delivery_days_min' => 'integer',
        'delivery_days_max' => 'integer',
        'allows_cod' => 'boolean',
        'cod_price' => 'decimal:2',
        'currency_prices' => CurrencyPrices::class,
    ];

    /**
     * Check if the shipping method is hardcoded system-wide.
     * * @return bool
     */
    public function isHardcoded(): bool
    {
        return in_array($this->code, ['local_pickup', 'closest_carrier']);
    }

    /**
     * @description An amount of the method in a currency; what is free in EUR is free everywhere.
     * @param string $field base_price, cod_price or free_shipping_threshold.
     * @param string $currency Currency code.
     * @return float|null Null = not filled in for the currency.
     */
    public function amountIn(string $field, string $currency): ?float
    {
        $base = (float) $this->{$field};
        if ($currency === Currencies::BASE || $base <= 0) {
            return $base;
        }
        $amount = $this->currency_prices[$currency][$field] ?? null;

        return $amount === null ? null : (float) $amount;
    }

    /**
     * @description Whether the method has its price in the currency (otherwise it is not offered in it).
     * @param string $currency Currency code.
     * @return bool
     */
    public function availableIn(string $currency): bool
    {
        return $this->amountIn('base_price', $currency) !== null;
    }

    /**
     * @description Price of the shipping for the given goods: free from the threshold up (0 / not filled in = never).
     * @param float $goods Price of the goods after the discount.
     * @param string $currency Currency of the order.
     * @return float
     */
    public function priceFor(float $goods, string $currency = Currencies::BASE): float
    {
        $threshold = (float) $this->amountIn('free_shipping_threshold', $currency);

        return $threshold > 0 && $goods >= $threshold ? 0.0 : (float) $this->amountIn('base_price', $currency);
    }

    /**
     * @description Whether an order may be sent this way and paid that way: cash on delivery only
     *   with a carrier that collects it (and has its fee in the currency), cash only when the goods are
     *   picked up in the store.
     * @param ShopPaymentMethod $payment Payment method.
     * @param string $currency Currency of the order.
     * @return bool
     */
    public function allowsPayment(ShopPaymentMethod $payment, string $currency = Currencies::BASE): bool
    {
        return match ($payment->code) {
            ShopPaymentMethod::CASH_ON_DELIVERY => $this->allows_cod && $this->amountIn('cod_price', $currency) !== null,
            ShopPaymentMethod::CASH             => $this->shipping_type === self::STORE_PICKUP,
            default                             => true,
        };
    }

    /**
     * @description Whether the method delivers to the country (no countries stored = everywhere,
     *   a method from before the countries).
     * @param string $code ISO code of the country.
     * @return bool
     */
    public function deliversTo(string $code): bool
    {
        return empty($this->countries) || in_array($code, $this->countries, true);
    }
}
