<?php

/**
 * @file ShopShipment.php
 * @path app/Apps/Shop/Models/ShopShipment.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A parcel of an order that is sent in more parts (Services/OrderParcels). An order sent at once has none, its number is in the order.
 * @dependencies ShopOrder, ShopShipmentItem
 */

namespace App\Apps\Shop\Models;

use App\Models\Concerns\HasAuthorship;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $order_id Order.
 * @property int|null $warehouse_id Warehouse it left from, NULL = the main one.
 * @property string|null $tracking_number Number of the parcel at the carrier.
 * @property \Illuminate\Support\Carbon $created_at When it was sent.
 */
class ShopShipment extends Model
{
    use HasAuthorship;

    /** @var string */
    protected $table = 'shop_shipments';

    /** @var array<int, string> */
    protected $fillable = ['order_id', 'warehouse_id', 'tracking_number'];

    /** @description The order. */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    /** @description Goods in the parcel. */
    public function items(): HasMany
    {
        return $this->hasMany(ShopShipmentItem::class, 'shipment_id')->orderBy('id');
    }
}
