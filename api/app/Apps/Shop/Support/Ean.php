<?php

/**
 * @file Ean.php
 * @path app/Apps/Shop/Support/Ean.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Code of the package (EAN-8, UPC-A, EAN-13, GTIN-14): its form, the check digit and that no other goods have it - a scanner must find one item.
 * @dependencies ShopProduct, ShopProductVariant
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductVariant;
use Closure;
use Illuminate\Http\Request;

final class Ean
{
    /**
     * @description The code without spaces and dashes.
     * @param mixed $code Typed code.
     * @return string|null Null = empty.
     */
    public static function normalize(mixed $code): ?string
    {
        $code = is_scalar($code) ? preg_replace('/[\s-]+/', '', (string) $code) : '';

        return $code === '' ? null : $code;
    }

    /**
     * @description Whether the code has a possible length and the right check digit.
     * @param string $code Normalized code.
     * @return bool
     */
    public static function isValid(string $code): bool
    {
        if (!preg_match('/^(\d{8}|\d{12,14})$/', $code)) {
            return false;
        }
        $sum = 0;
        // From the right: the digit before the check one counts three times, the next once and so on.
        foreach (array_reverse(str_split(substr($code, 0, -1))) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === (int) substr($code, -1);
    }

    /**
     * @description Rules of the codes in the form of a product.
     * @param Request $request The request.
     * @param int|null $productId The edited product, null = a new one.
     * @return array<string, array<int, mixed>>
     */
    public static function rules(Request $request, ?int $productId): array
    {
        $rule = function (string $path, mixed $value, Closure $fail) use ($request, $productId): void {
            $code = self::normalize($value);
            if ($code === null) {
                return;
            }
            if (!self::isValid($code)) {
                $fail('The EAN is not right - check the digits.');
            } elseif (count(array_keys(array_map(self::normalize(...), array_column((array) $request->input('variants', []), 'ean')), $code, true)) > ($path === 'ean' ? 0 : 1)) {
                $fail('The EAN is there twice.');
            } elseif (self::isTaken($code, $productId)) {
                $fail('Other goods have this EAN.');
            }
        };

        return ['ean' => ['nullable', 'string', 'max:30', $rule], 'variants.*.ean' => ['nullable', 'string', 'max:30', $rule]];
    }

    /**
     * @description Takes the codes away from restored goods when other goods have got them meanwhile: a scanner must find one item only.
     * @param ShopProduct|null $product Restored product, null = only the variants.
     * @param \Illuminate\Support\Collection<int, ShopProductVariant> $variants Restored variants.
     * @return array<int, string> Codes that were taken away.
     */
    public static function release(?ShopProduct $product, \Illuminate\Support\Collection $variants): array
    {
        $freed = [];
        foreach (collect([$product])->filter()->concat($variants) as $row) {
            $code = $row->ean;
            $own = $row instanceof ShopProduct ? $row->id : $row->product_id;
            $twin = $row instanceof ShopProductVariant && ShopProductVariant::where('ean', $code)->where('product_id', $own)->whereKeyNot($row->id)->exists();
            if ($code !== null && ($twin || self::isTaken($code, $own))) {
                $row->update(['ean' => null]);
                $freed[] = $code;
            }
        }

        return $freed;
    }

    /**
     * @description Whether other goods have the code; the ones in the trash do not count.
     * @param string $code Code.
     * @param int|null $productId Goods that may have it.
     * @return bool
     */
    private static function isTaken(string $code, ?int $productId): bool
    {
        return ShopProduct::where('ean', $code)->whereKeyNot($productId ?? 0)->exists()
            || ShopProductVariant::where('ean', $code)->where('product_id', '!=', $productId ?? 0)->whereHas('product')->exists();
    }
}
