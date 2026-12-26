<?php
/**
 * @file ListPrice.php
 * @path app/Apps/Shop/Support/ListPrice.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Price of a product in the catalogue: the lowest one of its variants in stock (of all of them when none is), a product
 *   without variants has its own. One SQL expression, so the shown price, the filter and the sorting never differ.
 * @note A variant without a price in the currency has the price of the product - the same rule as in OrderPricing.
 * @dependencies Currencies (the currency is one of its codes, never the text of the visitor), ShopProduct
 */

namespace App\Apps\Shop\Support;

use Illuminate\Database\Eloquent\Builder;

final class ListPrice
{
    /**
     * @description Adds the columns `list_price` (lowest) and `list_price_max` (highest) to the products of a query.
     * @param Builder $products Query of ShopProduct.
     * @param string $currency Currency code.
     * @return Builder
     */
    public static function select(Builder $products, string $currency): Builder
    {
        return $products->select('shop_products.*')
            ->selectRaw(self::sql($products, $currency, 'MIN') . ' as list_price')
            ->selectRaw(self::sql($products, $currency, 'MAX') . ' as list_price_max');
    }

    /**
     * @description The price as an SQL expression.
     * @param Builder $products Query of ShopProduct (its grammar).
     * @param string $currency Currency code.
     * @param string $function MIN | MAX.
     * @return string
     */
    public static function sql(Builder $products, string $currency, string $function = 'MIN'): string
    {
        // `+ 0`: a price of the JSON column is a text, it must be compared as a number.
        $json = fn (string $path) => $products->getQuery()->getGrammar()->wrap($path);
        [$regular, $sale] = $currency === Currencies::BASE
            ? [fn (string $table) => "{$table}.price_eur_with_vat", fn (string $table) => "{$table}.sale_price_eur"]
            : [fn (string $table) => "({$json("{$table}.currency_prices->{$currency}")} + 0)", fn (string $table) => $json("{$table}.sale_currency_prices->{$currency}")];
        // The sale price while the sale applies - the same rule as ShopProductPrice::withVatIn().
        $now = "'" . now()->utc()->format('Y-m-d H:i:s') . "'";
        $column = fn (string $table) => "(CASE WHEN {$regular($table)} IS NOT NULL AND {$sale($table)} IS NOT NULL AND ({$table}.sale_from IS NULL OR {$table}.sale_from <= {$now})"
            . " AND ({$table}.sale_to IS NULL OR {$table}.sale_to > {$now}) THEN ({$sale($table)} + 0) ELSE {$regular($table)} END)";
        $own = '(SELECT ' . $column('own_price') . ' FROM shop_product_prices own_price WHERE own_price.product_id = shop_products.id AND own_price.variant_id IS NULL ORDER BY own_price.id LIMIT 1)';
        $variant = 'COALESCE(' . $column('variant_price') . ", {$own})";

        return "COALESCE((SELECT COALESCE({$function}(CASE WHEN list_variant.stock_quantity > 0 THEN {$variant} END), {$function}({$variant}))"
            . ' FROM shop_product_variants list_variant LEFT JOIN shop_product_prices variant_price ON variant_price.variant_id = list_variant.id'
            . " WHERE list_variant.product_id = shop_products.id AND list_variant.deleted_at IS NULL), {$own})";
    }
}
