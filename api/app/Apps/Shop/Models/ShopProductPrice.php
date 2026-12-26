<?php
/**
 * @file ShopProductPrice.php
 * @path app/Apps/Shop/Models/ShopProductPrice.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model for managing granular pricing data for products and variants.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - a part, its changes go into the history of
 *   its record (historyParent()).
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Apps\Shop\Services\SalePrices;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Support\CurrencyPrices;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;
use App\Support\Time\AppTime;

/**
 * @description Stores currency-specific pricing, VAT rates, and cost data for margin calculations.
 * * @property float $vat_rate The tax percentage applied.
 * @property array<string, float>|null $currency_prices Prices with VAT in the other currencies.
 * @property float $cost_price_eur The cost price of the item in EUR.
 * @property float|null $sale_price_eur Sale price with VAT, null = no sale.
 * @property array<string, float>|null $sale_currency_prices Sale prices with VAT in the other currencies.
 * @property \Illuminate\Support\Carbon|null $sale_from Start of the sale, null = at once.
 * @property \Illuminate\Support\Carbon|null $sale_to First moment without the sale, null = until it is ended.
 * @property array<string, float>|null $sale_reference Lowest price of the 30 days before the discount (SalePrices).
 */
class ShopProductPrice extends Model
{
    use HasAuthorship, HasHistory;

    /**
     * @var string The table associated with the model.
     */
    protected $table = 'shop_product_prices';

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    protected $fillable = [
        'product_id',
        'variant_id',
        'vat_rate',
        'price_eur_with_vat',
        'price_eur_without_vat',
        'cost_price_eur',
        'currency_prices',
        'sale_price_eur',
        'sale_currency_prices',
        'sale_from',
        'sale_to',
    ];

    /**
     * @var array<string, string> The attributes that should be cast to native types.
     */
    protected $casts = [
        'vat_rate'              => 'float',
        'price_eur_with_vat'    => 'float',
        'price_eur_without_vat' => 'float',
        'cost_price_eur'        => 'float',
        'currency_prices'       => CurrencyPrices::class,
        'sale_price_eur'        => 'float',
        'sale_currency_prices'  => CurrencyPrices::class,
        'sale_from'             => 'datetime',
        'sale_to'               => 'datetime',
        'sale_reference'        => 'array',
    ];

    /** @description Every price the goods are offered for is recorded (SalePrices). */
    protected static function booted(): void
    {
        static::saved(fn (self $row) => SalePrices::record($row));
    }

    /**
     * @description Price of one piece with VAT in a currency the customer pays now - the sale one while the sale applies.
     * @param string $currency Currency code.
     * @return float|null Null = not sold in it.
     */
    public function withVatIn(string $currency): ?float
    {
        $regular = $this->regularIn($currency);

        return $regular === null ? null : ($this->saleIn($currency) ?? $regular);
    }

    /**
     * @description Sale price of one piece with VAT in a currency.
     * @param string $currency Currency code.
     * @return float|null Null = no sale now.
     */
    public function saleIn(string $currency): ?float
    {
        $price = $currency === Currencies::BASE ? $this->sale_price_eur : ($this->sale_currency_prices[$currency] ?? null);

        return $price === null || $this->sale_from?->isFuture() || $this->sale_to?->lte(now()) ? null : (float) $price;
    }

    /**
     * @description What the customer is told about the discount: the lowest price of the 30 days before it and the percentage counted
     *   from it. No discount is announced when the goods were as cheap before, or were not offered at all.
     * @param string $currency Currency code.
     * @return array{reference: float, percent: int, until: ?string}|null
     */
    public function discountIn(string $currency): ?array
    {
        $price = $this->saleIn($currency);
        $reference = (float) ($this->sale_reference[$currency] ?? 0);
        $percent = $price === null || $reference <= 0 ? 0 : (int) floor(round(($reference - $price) / $reference * 100, 6));

        return $percent < 1 ? null : ['reference' => $reference, 'percent' => $percent, 'until' => $this->saleDays()[1]];
    }

    /**
     * @description First and last day of the sale in the zone of the installation.
     * @return array{0: ?string, 1: ?string} "Y-m-d", null = not limited.
     */
    public function saleDays(): array
    {
        return [AppTime::display($this->sale_from, 'Y-m-d'), AppTime::display($this->sale_to?->copy()->subSecond(), 'Y-m-d')];
    }

    /**
     * @description Regular price of one piece with VAT in a currency.
     * @param string $currency Currency code.
     * @return float|null Null = not sold in it.
     */
    public function regularIn(string $currency): ?float
    {
        $price = $currency === Currencies::BASE ? $this->price_eur_with_vat : ($this->currency_prices[$currency] ?? null);

        return $price === null ? null : (float) $price;
    }

    /**
     * @description Price of one piece without VAT in a currency.
     * @param string $currency Currency code.
     * @return float|null Null = not sold in it.
     */
    public function withoutVatIn(string $currency): ?float
    {
        $price = $this->withVatIn($currency);

        return $currency === Currencies::BASE && $this->saleIn($currency) === null ? $this->price_eur_without_vat : ($price === null ? null : round($price / (1 + (float) $this->vat_rate / 100), 2));
    }

    /**
     * Get the parent product.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(ShopProduct::class, 'product_id');
    }

    /**
     * @description The record whose history shows the changes of this part (HasHistory, issue #82).
     * @return array{0: class-string, 1: int|null}
     */
    public function historyParent(): ?array
    {
        return [ShopProduct::class, $this->product_id];
    }

    /**
     * @description The last purchase price as the purchase price of the goods - of the variant only when it has its
     *   own prices, else of the product.
     * @param int $productId Product id.
     * @param int|null $variantId Variant id.
     * @param float $cost Price of a piece in EUR without VAT.
     * @return void
     */
    public static function storeCost(int $productId, ?int $variantId, float $cost): void
    {
        $price = ($variantId ? self::where('variant_id', $variantId)->first() : null)
            ?? self::where('product_id', $productId)->whereNull('variant_id')->first();
        $price?->update(['cost_price_eur' => $cost]);
    }
}
