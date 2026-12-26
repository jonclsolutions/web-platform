<?php

/**
 * @file ShopPurchaseOrder.php
 * @path app/Apps/Shop/Models/ShopPurchaseOrder.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description An order of goods at a supplier.
 * @dependencies ShopPurchaseOrderItem, ShopSupplier; written by Services/Purchasing
 */

namespace App\Apps\Shop\Models;

use App\Models\Concerns\HasAuthorship;
use App\Support\Time\AppTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $number Number of the document ("PO-2026-0001").
 * @property int|null $supplier_id
 * @property string $supplier_name Name at the time of the order.
 * @property string $status One of STATUSES.
 * @property int|null $warehouse_id Where the goods come, NULL = the main warehouse.
 * @property string|null $note
 * @property \Illuminate\Support\Carbon|null $expected_on Day the goods should come.
 * @property \Illuminate\Support\Carbon|null $ordered_at When it was sent to the supplier.
 * @property \Illuminate\Support\Carbon|null $closed_at When everything came, or nothing more is to come.
 */
class ShopPurchaseOrder extends Model
{
    use HasAuthorship;

    /** @description Being prepared, the supplier does not know about it. */
    public const DRAFT = 'draft';
    /** @description Sent to the supplier. */
    public const ORDERED = 'ordered';
    /** @description A part of the goods came. */
    public const PARTIAL = 'partial';
    /** @description Everything came, or the rest will not come. */
    public const RECEIVED = 'received';
    /** @description Nothing came and nothing will. */
    public const CANCELED = 'canceled';
    /** @description All states. */
    public const STATUSES = [self::DRAFT, self::ORDERED, self::PARTIAL, self::RECEIVED, self::CANCELED];
    /** @description States in which goods are on the way. */
    public const OPEN = [self::ORDERED, self::PARTIAL];

    /** @var string */
    protected $table = 'shop_purchase_orders';

    /** @var array<int, string> */
    protected $fillable = ['warehouse_id', 'number', 'supplier_id', 'supplier_name', 'status', 'note', 'expected_on', 'ordered_at', 'closed_at'];

    /** @var array<string, string> */
    protected $attributes = ['status' => self::DRAFT];

    /** @var array<string, string> */
    protected $casts = ['expected_on' => 'date', 'ordered_at' => 'datetime', 'closed_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime'];

    /** @description Ordered goods. */
    public function items(): HasMany
    {
        return $this->hasMany(ShopPurchaseOrderItem::class, 'purchase_order_id');
    }

    /** @description Where the goods come (also a closed place); none = the main warehouse. */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(ShopWarehouse::class, 'warehouse_id')->withTrashed();
    }

    /** @description The supplier (also from the trash). */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(ShopSupplier::class, 'supplier_id')->withTrashed();
    }

    /**
     * @description Orders whose goods did not come by the expected day.
     * @param Builder $query Query.
     * @return Builder
     */
    public function scopeLate(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN)->whereDate('expected_on', '<', AppTime::display(now(), 'Y-m-d'));
    }

    /**
     * @description Pieces and the price of the order.
     * @param Builder $query Query.
     * @return Builder
     */
    public function scopeWithTotals(Builder $query): Builder
    {
        return $query->withSum('items as pieces', 'quantity')->withSum('items as received_pieces', 'received')
            ->withSum('items as total_cost', \Illuminate\Support\Facades\DB::raw('quantity * COALESCE(unit_cost, 0)'));
    }
}
