<?php

/**
 * @file ProductCopy.php
 * @path app/Apps/Shop/Services/ProductCopy.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A copy of a product for similar goods: texts, translations, categories, prices, variants and images. What belongs to one
 *   item only is not copied: pieces, EAN codes, codes of the supplier and a running sale; SKU codes get a number.
 * @dependencies ProductImages, HasUniqueSlug
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductImage;
use App\Apps\Shop\Models\ShopProductPrice;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Support\Audit\Authorship;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class ProductCopy
{
    /** @description Fields of a price that belong to a sale. */
    private const SALE = ['sale_price_eur', 'sale_currency_prices', 'sale_from', 'sale_to'];

    /**
     * @description Copies a product. It is switched off until somebody finishes it.
     * @param ShopProduct $product The original.
     * @return ShopProduct The copy.
     */
    public static function of(ShopProduct $product): ShopProduct
    {
        $files = [];
        try {
            return DB::transaction(function () use ($product, &$files): ShopProduct {
                $copy = $product->replicate(['stock_quantity', 'ean', 'supplier_code', ...Authorship::COLUMNS]);
                $copy->fill(['name' => Str::limit($product->name, 194, '') . ' (2)', 'is_active' => false, 'stock_quantity' => 0, 'sku' => self::freeSku($product->sku)]);
                $copy->slug = ShopProduct::uniqueSlug($product->name) ?: null;
                $copy->save();
                $copy->syncCategories($product->categories()->pluck('shop_categories.id')->all(), $product->category_id);
                self::copyPrices($product->id, null, $copy->id, null);
                ProductExtras::copy($product->id, $copy->id);
                $variants = [];
                foreach ($product->variants()->orderBy('id')->get() as $variant) {
                    $row = $variant->replicate(['stock_quantity', 'ean', 'supplier_code', ...Authorship::COLUMNS]);
                    $row->fill(['product_id' => $copy->id, 'stock_quantity' => 0, 'sku_variant' => self::freeSku($variant->sku_variant)])->save();
                    self::copyPrices($product->id, $variant->id, $copy->id, $row->id);
                    $variants[$variant->id] = $row->id;
                }
                foreach (ShopProductImage::where('product_id', $product->id)->orderBy('sort_order')->get() as $image) {
                    $file = ProductImages::copy((string) $image->image_path);
                    if ($file === null || ($image->variant_id && !isset($variants[$image->variant_id]))) {
                        continue;
                    }
                    $files[] = $file;
                    $image->replicate(Authorship::COLUMNS)->fill(['product_id' => $copy->id, 'variant_id' => $image->variant_id ? $variants[$image->variant_id] : null, 'image_path' => $file])->save();
                }

                return $copy->fresh();
            });
        } catch (\Throwable $e) {
            Storage::disk('public')->delete(array_map(fn (string $file) => ProductImages::FOLDER . $file, $files));
            throw $e;
        }
    }

    /**
     * @description Prices of a product or a variant without a sale.
     * @param int $from Original product.
     * @param int|null $fromVariant Its variant.
     * @param int $to Copy.
     * @param int|null $toVariant Its variant.
     * @return void
     */
    private static function copyPrices(int $from, ?int $fromVariant, int $to, ?int $toVariant): void
    {
        $price = ShopProductPrice::where('product_id', $from)->where('variant_id', $fromVariant)->first();
        $price?->replicate([...self::SALE, ...Authorship::COLUMNS])->fill(['product_id' => $to, 'variant_id' => $toVariant])->save();
    }

    /**
     * @description The code with a number nobody has ("MUG-2").
     * @param string|null $sku Code of the original.
     * @return string|null
     */
    private static function freeSku(?string $sku): ?string
    {
        if (!$sku) {
            return null;
        }
        $base = Str::limit($sku, 45, '');
        for ($n = 2; ; $n++) {
            $code = "{$base}-{$n}";
            if (!ShopProduct::withTrashed()->where('sku', $code)->exists() && !ShopProductVariant::withTrashed()->where('sku_variant', $code)->exists()) {
                return $code;
            }
        }
    }
}
