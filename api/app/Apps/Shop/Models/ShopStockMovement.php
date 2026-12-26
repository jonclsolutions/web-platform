<?php

/**
 * @file ShopStockMovement.php
 * @path app/Apps/Shop/Models/ShopStockMovement.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One change of the pieces for sale of a product or a variant: how many, why, the state after it, who
 *   and when. Written only by Stock::change() and never changed or deleted - a mistake is corrected by
 *   another movement. The sum of the movements of an item = its stock.
 * @note The name and the code are kept as they were, so the history survives a deleted product.
 * @dependencies Stock (writes), HasAuthorship, shop_stock_movements
 */

namespace App\Apps\Shop\Models;

use App\Models\Concerns\HasAuthorship;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $product_id Product (may be deleted for good meanwhile).
 * @property int|null $variant_id Its variant, null = the product itself.
 * @property int|null $warehouse_id Warehouse, NULL = the main one.
 * @property int $pieces Added (positive) or taken pieces.
 * @property int $stock_after Pieces for sale after the movement.
 * @property string $reason One of REASONS.
 * @property int|null $order_id Order it belongs to.
 * @property float|null $unit_cost Purchase price of a piece without VAT in EUR (receipts).
 * @property string|null $document Number of the document (delivery note, record of damage).
 * @property string|null $note Internal note.
 */
class ShopStockMovement extends Model
{
    use HasAuthorship;

    /** @description Stock at the time the movements were introduced, or of a new product. */
    public const OPENING = 'opening';
    /** @description Goods received from a supplier. */
    public const RECEIPT = 'receipt';
    /** @description Correction of the number of pieces. */
    public const CORRECTION = 'correction';
    /** @description Damaged pieces written off. */
    public const DAMAGE = 'damage';
    /** @description Missing pieces written off. */
    public const LOSS = 'loss';
    /** @description Pieces set aside for an order. */
    public const ORDER = 'order';
    /** @description Pieces released from an order (cancelled or changed). */
    public const RELEASE = 'release';
    /** @description Pieces returned by the customer. */
    public const RETURN = 'return';
    /** @description Pieces of a product that got variants - they are counted at the variants since. */
    public const SPLIT = 'split';

    /** @description Difference found by a stock-taking (its name is the document). */
    public const INVENTORY = 'inventory';

    /** @description Pieces of a deleted variant, and the same pieces when it was restored. */
    public const REMOVED = 'removed';
    public const RESTORED = 'restored';

    /** @description Pieces moved between two warehouses. */
    public const TRANSFER = 'transfer';

    /** @description All reasons. */
    public const REASONS = [self::OPENING, self::RECEIPT, self::CORRECTION, self::DAMAGE, self::LOSS, self::ORDER, self::RELEASE, self::RETURN, self::SPLIT, self::INVENTORY, self::REMOVED, self::RESTORED, self::TRANSFER];

    /** @description Reasons an administrator may enter by hand. */
    public const MANUAL = [self::RECEIPT, self::CORRECTION, self::DAMAGE, self::LOSS];

    /** @var string */
    protected $table = 'shop_stock_movements';

    /** @var array<int, string> */
    protected $fillable = ['warehouse_id', 'product_id', 'variant_id', 'product_name', 'variant_name', 'sku', 'pieces', 'stock_after', 'reason', 'order_id', 'unit_cost', 'document', 'note'];

    /** @var array<string, string> */
    protected $casts = ['pieces' => 'integer', 'stock_after' => 'integer', 'unit_cost' => 'float', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
}
