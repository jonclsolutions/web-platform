<?php
/**
 * @file ShopOrderItem.php
 * @path app/Apps/Shop/Models/ShopOrderItem.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model representing an individual line item in a customer order.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - a part, its changes go into the history of
 *   its record (historyParent()).
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Apps\Shop\Support\Stock;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;

/**
 * @description Manages details for specific products or variants purchased within an order.
 * * @property int $id Unique item identifier.
 * @property int $order_id Parent order relationship.
 * @property string $product_name Name of the product at time of purchase.
 * @property float $vat_rate VAT rate in % at the time of the sale.
 * @property float $discount_amount Share of the discount of the order on this line.
 */
class ShopOrderItem extends Model
{
    use HasAuthorship, HasHistory;

    /**
     * @var string The table associated with the model.
     */
    protected $table = 'shop_order_items';

    /** @description Not in the history of the order - the book of the stock movements has it with its reason. */
    public const UNTRACKED_ATTRIBUTES = ['restocked_quantity', 'discarded_quantity'];

    /** @var array<string, int> Defaults of a new line (the column default is not read back after the insert). */
    protected $attributes = ['restocked_quantity' => 0, 'discarded_quantity' => 0];

    /**
     * @var bool Indicates if the model should be timestamped.
     */
    public $timestamps = false;

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    protected $fillable = [
        'order_id',
        'product_id',
        'product_variant_id',
        'product_name',
        'variant_name',
        // Names in the language of the order (null = the same).
        'buyer_product_name',
        'buyer_variant_name',
        'quantity',
        // Pieces that came back to the stock / were written off (OrderStock).
        'restocked_quantity',
        'discarded_quantity',
        'unit_price',
        // Price of one piece before the sale (null = it was in none).
        'regular_price',
        'total_price',
        'vat_rate',
        'discount_amount',
        'created_at',
    ];

    /**
     * @var array<string, string> The attributes that should be cast to native types.
     */
    protected $casts = [
        'unit_price' => 'decimal:2',
        'regular_price' => 'decimal:2',
        'total_price' => 'decimal:2',
        'vat_rate' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'quantity' => 'integer',
        'restocked_quantity' => 'integer',
        'discarded_quantity' => 'integer',
        'created_at' => 'datetime',
    ];

    /**
     * Get the parent order.
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    /**
     * Get the product associated with this item.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(ShopProduct::class, 'product_id');
    }

    /**
     * Get the product variant associated with this item.
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ShopProductVariant::class, 'product_variant_id');
    }

    /** @description The product even when it is in the trash - its goods still wait on the shelf. */
    public function soldProduct(): BelongsTo
    {
        return $this->belongsTo(ShopProduct::class, 'product_id')->withTrashed();
    }

    /** @description The variant even when it is in the trash. */
    public function soldVariant(): BelongsTo
    {
        return $this->belongsTo(ShopProductVariant::class, 'product_variant_id')->withTrashed();
    }

    /**
     * @description Codes the goods are found by on the shelf and by a scanner (soldProduct and soldVariant are loaded).
     * @return array{sku: ?string, ean: ?string} Of a variant only its own ones: the ones of the product do not say which variant it is.
     */
    public function codes(): array
    {
        return [
            'sku' => $this->product_variant_id ? ($this->soldVariant?->sku_variant ?: null) : $this->soldProduct?->sku,
            'ean' => $this->product_variant_id ? $this->soldVariant?->ean : $this->soldProduct?->ean,
        ];
    }

    /**
     * @description Names of the goods for a new line: the Czech ones for the shop and the ones the buyer sees in the language of the order.
     * @param ShopProduct $product The goods.
     * @param ShopProductVariant|null $variant Their variant.
     * @param string|null $lang Language of the order.
     * @return array{product_name: string, variant_name: ?string, buyer_product_name: ?string, buyer_variant_name: ?string}
     */
    public static function namesOf(ShopProduct $product, ?ShopProductVariant $variant, ?string $lang): array
    {
        $names = ['product_name' => $product->name, 'variant_name' => $variant?->variant_name];
        [$name, $variantName] = [$product->textIn('name', $lang), $variant?->textIn('variant_name', $lang)];

        return $names + [
            'buyer_product_name' => $name === $names['product_name'] ? null : $name,
            'buyer_variant_name' => $variantName === $names['variant_name'] ? null : $variantName,
        ];
    }

    /**
     * @description Price of the goods before their present sale.
     * @param ShopProduct $product The goods.
     * @param ShopProductVariant|null $variant Their variant.
     * @param string $currency Currency of the order.
     * @param float $unit Price they are sold for.
     * @return float|null Null = they are in no sale, or not sold cheaper.
     */
    public static function regularPriceOf(ShopProduct $product, ?ShopProductVariant $variant, string $currency, float $unit): ?float
    {
        $prices = $variant?->prices?->withVatIn($currency) === null ? $product->prices : $variant->prices;
        $regular = $prices?->saleIn($currency) === null ? null : $prices->regularIn($currency);

        return $regular !== null && $regular > $unit ? $regular : null;
    }

    /**
     * @description Another language of the order: the names the buyer sees change to it. Goods that are no longer sold keep their names.
     * @param string|null $lang New language of the order.
     * @return void
     */
    public function nameForBuyer(?string $lang): void
    {
        if ($this->soldProduct && (!$this->product_variant_id || $this->soldVariant)) {
            $this->update(array_intersect_key(self::namesOf($this->soldProduct, $this->product_variant_id ? $this->soldVariant : null, $lang), ['buyer_product_name' => 1, 'buyer_variant_name' => 1]));
        }
    }

    /** @description Name of the goods for the buyer. */
    public function buyerName(): string
    {
        return $this->buyer_product_name ?? $this->product_name;
    }

    /** @description Name of the variant for the buyer. */
    public function buyerVariant(): ?string
    {
        return $this->buyer_variant_name ?? $this->variant_name;
    }

    /**
     * Returns a display-friendly name combining product and variant info.
     *
     * @return string
     */
    public function getDisplayName(): string
    {
        if ($this->variant_name) {
            return "{$this->product_name} - {$this->variant_name}";
        }
        return $this->product_name;
    }

    /**
     * @description Pieces the order still holds: ordered - returned to the stock - written off (OrderStock).
     * @return int
     */
    public function heldQuantity(): int
    {
        return max(0, (int) $this->quantity - (int) $this->restocked_quantity - (int) $this->discarded_quantity);
    }

    /**
     * @description Pieces in the parcels of an order sent in more parts (0 = the order is sent at once).
     * @return int
     */
    public function sentQuantity(): int
    {
        return (int) ShopShipmentItem::where('order_item_id', $this->id)->sum('quantity');
    }

    /**
     * @description VAT rate of a product / variant from the catalogue: the variant's own price
     *   row, else the product's price row, else the given fallback (e.g. sent by the admin form),
     *   else 21 %.
     * @param int $productId Product id.
     * @param int|null $variantId Variant id or null.
     * @param float|int|string|null $fallback Rate used when the catalogue has none.
     * @return float VAT rate in %.
     */
    public static function catalogueVatRate(int $productId, ?int $variantId, float|int|string|null $fallback = null): float
    {
        $rate = null;
        if ($variantId) {
            $rate = ShopProductPrice::where('variant_id', $variantId)->value('vat_rate');
        }
        $rate ??= ShopProductPrice::where('product_id', $productId)->whereNull('variant_id')->value('vat_rate');

        return (float) ($rate ?? $fallback ?? 21);
    }

    /**
     * @description The record whose history shows the changes of this part (HasHistory, issue #82).
     * @return array{0: class-string, 1: int|null}
     */
    public function historyParent(): ?array
    {
        return [ShopOrder::class, $this->order_id];
    }
}
