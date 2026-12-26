<?php
/**
 * @file ShopSupplier.php
 * @path app/Apps/Shop/Models/ShopSupplier.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model representing a product supplier.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - its own history (RecordHistory).
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasEditVersion;
use App\Models\Concerns\HasHistory;

/**
 * @description Manages details for suppliers providing products to the shop.
 * * @property string $name Supplier business name.
 * @property bool $is_active Toggle for supplier status.
 */
class ShopSupplier extends Model
{
    use SoftDeletes, HasAuthorship, HasHistory, HasEditVersion;

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    protected $fillable = [
        'name',
        'ico',
        'contact_person',
        'email',
        'phone',
        'address',
        'city',
        'postal_code',
        'country',
        'payment_terms',
        'is_active',
        'notes',
    ];

    /**
     * @var array<string, string> The attributes that should be cast to native types.
     */
    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * Get the products provided by this supplier.
     */
    public function products(): HasMany
    {
        return $this->hasMany(ShopProduct::class, 'supplier_id');
    }
}
