<?php

/**
 * @file OrderPricing.php
 * @path app/Apps/Shop/Services/OrderPricing.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Price of a cart from the catalogue - one calculation for the preview in the checkout
 *   (quote) and for the created order, so the buyer pays what the checkout showed. The prices
 *   sent by the browser are never read.
 * @dependencies OrderTotals (amounts), CouponScope (goods of a coupon), ShopProduct /
 *   ShopProductVariant with ShopProductPrice, ShopCoupon, ShopShippingMethod, ShopPaymentMethod
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopCoupon;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\CountryVat;
use App\Apps\Shop\Support\CouponScope;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Support\OrderTotals;

final class OrderPricing
{
    /** @description Why a line cannot be ordered (`problem` of a line). */
    public const UNAVAILABLE = 'unavailable';
    public const CHOOSE_VARIANT = 'choose_variant';
    public const OUT_OF_STOCK = 'out_of_stock';
    public const NO_PRICE = 'no_price';
    public const OVER_LIMIT = 'over_limit';

    /** @var int|null Pieces of one item in an order (setting of the sale), null = no limit. */
    private readonly ?int $maxPerItem;

    /** @var array<int, array<string, mixed>> Lines of line(). */
    public readonly array $lines;

    /** @var float Price of all goods. */
    public readonly float $goods;

    /** @var string|null Why the coupon does not apply (ShopCoupon::refusal()). */
    public readonly ?string $couponProblem;

    /** @var float Discount of the coupon (0 when it does not apply). */
    public readonly float $discount;

    /**
     * @param array<int, array<string, mixed>> $items Cart lines {product_id, product_variant_id?, quantity}.
     * @param ShopCoupon|null $coupon Coupon of the cart.
     * @param bool $lock Lock the rows of the stock (inside the transaction that creates the order).
     * @param string $currency Currency of the prices.
     * @param CountryVat|null $countryVat VAT of the country of the delivery, null = the Czech one.
     */
    public function __construct(array $items, private readonly ?ShopCoupon $coupon = null, bool $lock = false, private readonly string $currency = Currencies::BASE, private readonly ?CountryVat $countryVat = null)
    {
        $this->maxPerItem = ShopSiteSetting::first()?->max_per_item;
        $merged = self::merged($items);
        // The rows are always locked in the same order - two checkouts with the same goods cannot block
        // each other; the lines then keep the order of the cart.
        $priced = [];
        foreach (collect($merged)->sortKeys(SORT_NATURAL) as $key => $item) {
            $priced[$key] = $this->line($item, $lock);
        }
        $lines = array_values(array_map(fn (string $key) => $priced[$key], array_keys($merged)));
        $discounted = $coupon ? CouponScope::ofCoupon($coupon)->among(array_column($lines, 'product_id')) : [];
        $this->lines = array_map(fn (array $line) => $line + ['discountable' => in_array($line['product_id'], $discounted, true)], $lines);
        $this->goods = round(array_sum(array_column($this->lines, 'total')), 2);

        $discountable = OrderTotals::discountable($this->lines);
        $this->couponProblem = $coupon?->refusal($this->goods, $discountable, $currency);
        $this->discount = $coupon && $this->couponProblem === null
            ? OrderTotals::discount($discountable, $coupon->discount_type, $coupon->valueIn($currency))
            : 0.0;
    }

    /**
     * @description Price of the goods after the discount - it decides about the free shipping.
     * @return float
     */
    public function discountedGoods(): float
    {
        return round($this->goods - $this->discount, 2);
    }

    /**
     * @description Weight of the goods; what has no weight filled in counts as nothing.
     * @return float Kilograms.
     */
    public function weight(): float
    {
        return round(array_sum(array_map(fn (array $line) => $line['quantity'] * (float) ($line['variant']?->weight ?? $line['product']?->weight ?? 0), $this->lines)), 3);
    }

    /**
     * @description All amounts of the order with the chosen shipping and payment.
     * @param ShopShippingMethod|null $shipping Shipping method (null = not chosen, 0).
     * @param ShopPaymentMethod|null $payment Payment method (null = not chosen, no fee).
     * @return array<string, float> OrderTotals::of().
     */
    public function totals(?ShopShippingMethod $shipping, ?ShopPaymentMethod $payment): array
    {
        return OrderTotals::of(
            $this->lines,
            $this->discount,
            $shipping?->priceFor($this->discountedGoods(), $this->currency) ?? 0.0,
            $payment?->feeWith($shipping, $this->currency) ?? 0.0,
            (bool) $payment?->rounds($this->currency),
        );
    }

    /**
     * @description VAT by rate of the amounts of totals().
     * @param array<string, float> $totals Amounts.
     * @return array<int, array{rate: float, base: float, vat: float}>
     */
    public function vat(array $totals): array
    {
        return OrderTotals::vat($this->lines, $this->lineDiscounts(), $totals['shipping_amount'] + $totals['payment_fee']);
    }

    /**
     * @description Shares of the discount by line.
     * @return array<int, float>
     */
    public function lineDiscounts(): array
    {
        return OrderTotals::lineDiscounts($this->lines, $this->discount);
    }

    /**
     * @description Rule of the discount stored with the order (the order keeps it, whatever happens to
     *   the coupon later).
     * @return array{coupon_id: ?int, discount_type: ?string, discount_value: mixed, discount_scope: ?array}
     */
    public function discountRule(): array
    {
        $applies = $this->coupon && $this->couponProblem === null;

        return [
            'coupon_id'      => $applies ? $this->coupon->id : null,
            'discount_type'  => $applies ? $this->coupon->discount_type : null,
            'discount_value' => $applies ? $this->coupon->valueIn($this->currency) : null,
            'discount_scope' => $applies ? CouponScope::ofCoupon($this->coupon)->toStored() : null,
        ];
    }

    /**
     * @description Cart lines of the same product and variant joined into one line with the
     *   summed quantity - the availability check then sees the whole quantity (two lines of 5 pcs
     *   must not pass against a stock of 6).
     * @param array<int, array<string, mixed>> $items Validated cart lines.
     * @return array<string, array{product_id: int, product_variant_id: ?int, quantity: int}> By 'product:variant', in the order of the cart.
     */
    private static function merged(array $items): array
    {
        $merged = [];
        foreach ($items as $item) {
            $variantId = empty($item['product_variant_id']) ? null : (int) $item['product_variant_id'];
            $key = $item['product_id'] . ':' . ($variantId ?? '');
            $merged[$key] = [
                'product_id'         => (int) $item['product_id'],
                'product_variant_id' => $variantId,
                'quantity'           => ($merged[$key]['quantity'] ?? 0) + (int) $item['quantity'],
            ];
        }

        return $merged;
    }

    /**
     * @description Prices one line from the catalogue. A product with variants is ordered only as one of
     *   its variants - its own stock is the sum of the variants.
     * @param array{product_id: int, product_variant_id: ?int, quantity: int} $item Line of merged().
     * @param bool $lock Lock the rows of the stock.
     * @return array<string, mixed> {product_id, product_variant_id, quantity, product, variant, unit_price,
     *   price_without_vat, vat_rate, total, available (most pieces that can be ordered), problem (null = can be ordered), message (its English text)}
     */
    private function line(array $item, bool $lock): array
    {
        $product = ShopProduct::onSale()->with('prices')->when($lock, fn ($query) => $query->lockForUpdate())->find($item['product_id']);
        $variant = $product && $item['product_variant_id']
            ? ShopProductVariant::with('prices')->when($lock, fn ($query) => $query->lockForUpdate())->where('product_id', $product->id)->find($item['product_variant_id'])
            : null;
        $price = $variant?->prices ?? $product?->prices;
        // A variant without a price in the currency has the price of the product.
        $price = $price?->withVatIn($this->currency) === null ? $product?->prices : $price;
        $unit = $price?->withVatIn($this->currency);
        [$problem, $message] = $this->problem($item, $product, $variant, $unit);
        $home = (float) ($price->vat_rate ?? 21);
        // The price with VAT is the same in every country, only the VAT inside it differs.
        $rate = $this->countryVat?->rate($home) ?? $home;

        $available = min($stock = max(0, (int) ($variant ?? $product)?->stock_quantity), $this->maxPerItem ?? $stock);
        // Nothing of it can be ordered (sold out, not sold any more): it is no part of the price, of the free shipping, of the coupon.
        $orderable = $problem === null || ($available > 0 && in_array($problem, [self::OUT_OF_STOCK, self::OVER_LIMIT], true));

        return $item + [
            'product'           => $product,
            'variant'           => $variant,
            'unit_price'        => (float) $unit,
            'price_without_vat' => $rate === $home ? (float) $price?->withoutVatIn($this->currency) : round((float) $unit / (1 + $rate / 100), 2),
            'vat_rate'          => $rate,
            'total'             => $orderable ? round($item['quantity'] * (float) $unit, 2) : 0.0,
            'available'         => $available,
            'problem'           => $problem,
            'message'           => $message,
        ];
    }

    /**
     * @description Why the line cannot be ordered.
     * @param array{product_id: int, product_variant_id: ?int, quantity: int} $item The line.
     * @param ShopProduct|null $product Active product.
     * @param ShopProductVariant|null $variant Its variant.
     * @param float|null $unit Price of one piece.
     * @return array{0: ?string, 1: ?string} Code and English text, both null = it can be ordered.
     */
    private function problem(array $item, ?ShopProduct $product, ?ShopProductVariant $variant, ?float $unit): array
    {
        if (!$product) {
            return [self::UNAVAILABLE, 'One of the products is no longer available.'];
        }
        if ($item['product_variant_id'] && !$variant) {
            return [self::UNAVAILABLE, "The selected variant of '{$product->name}' is not available."];
        }
        if (!$variant && $product->variants()->exists()) {
            return [self::CHOOSE_VARIANT, "Choose a variant of '{$product->name}'."];
        }
        if ($this->maxPerItem !== null && $item['quantity'] > $this->maxPerItem) {
            return [self::OVER_LIMIT, "At most {$this->maxPerItem} pcs of '{$product->name}' can be ordered."];
        }
        $stock = $variant ?? $product;
        if ($stock->stock_quantity < $item['quantity']) {
            $name = $variant ? "{$product->name} ({$variant->variant_name})" : $product->name;

            return [self::OUT_OF_STOCK, "The product '{$name}' was sold out in the meantime. Available quantity: {$stock->stock_quantity} pcs."];
        }

        return $unit === null ? [self::NO_PRICE, "The product '{$product->name}' has no price and cannot be ordered."] : [null, null];
    }
}
