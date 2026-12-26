<?php

/**
 * @file ShopShipmentItem.php
 * @path app/Apps/Shop/Models/ShopShipmentItem.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Pieces of a line of an order in a parcel.
 * @dependencies ShopShipment, ShopOrderItem
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $shipment_id Parcel.
 * @property int $order_item_id Line of the order.
 * @property int $quantity Pieces.
 */
class ShopShipmentItem extends Model
{
    /** @var string */
    protected $table = 'shop_shipment_items';

    /** @var bool */
    public $timestamps = false;

    /** @var array<int, string> */
    protected $fillable = ['shipment_id', 'order_item_id', 'quantity'];

    /** @var array<string, string> */
    protected $casts = ['quantity' => 'integer'];

    /** @description Line of the order. */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(ShopOrderItem::class, 'order_item_id');
    }
}
