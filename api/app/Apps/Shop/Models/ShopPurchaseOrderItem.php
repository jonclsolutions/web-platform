<?php

/**
 * @file ShopPurchaseOrderItem.php
 * @path app/Apps/Shop/Models/ShopPurchaseOrderItem.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Goods of an order at a supplier: ordered and received pieces.
 * @dependencies ShopPurchaseOrder
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $purchase_order_id
 * @property int $product_id
 * @property int|null $variant_id
 * @property string $product_name Name at the time of the order.
 * @property string|null $variant_name
 * @property string|null $sku
 * @property string|null $supplier_code Code of the goods at the supplier.
 * @property int $quantity Ordered pieces.
 * @property int $received Pieces that came.
 * @property float|null $unit_cost Purchase price of a piece in EUR without VAT.
 */
class ShopPurchaseOrderItem extends Model
{
    /** @var bool */
    public $timestamps = false;

    /** @var string */
    protected $table = 'shop_purchase_order_items';

    /** @var array<int, string> */
    protected $fillable = ['purchase_order_id', 'product_id', 'variant_id', 'product_name', 'variant_name', 'sku', 'supplier_code', 'quantity', 'received', 'unit_cost'];

    /** @var array<string, string> */
    protected $casts = ['product_id' => 'integer', 'variant_id' => 'integer', 'quantity' => 'integer', 'received' => 'integer', 'unit_cost' => 'float'];

    /**
     * @description Pieces that have not come yet.
     * @return int
     */
    public function missing(): int
    {
        return max(0, $this->quantity - $this->received);
    }
}
