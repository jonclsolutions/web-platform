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
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;

/**
 * @description Stores configuration for shipping options, including costs, weight limits, and delivery duration.
 */
class ShopShippingMethod extends Model
{
    use SoftDeletes, HasAuthorship, HasHistory;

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
