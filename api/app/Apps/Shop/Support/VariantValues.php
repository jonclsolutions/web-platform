<?php

/**
 * @file VariantValues.php
 * @path app/Apps/Shop/Support/VariantValues.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Values of the attributes of a variant in a request: the rules and the columns they are stored in.
 * @dependencies ShopAttributeValue, ShopProductVariant::VALUE_FIELDS
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopAttributeValue;
use App\Apps\Shop\Models\ShopProductVariant;
use Closure;

final class VariantValues
{
    /**
     * @description Rules of `attribute_value_ids`: known values, each of another attribute.
     * @param string $field Path of the field.
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $field): array
    {
        return [
            $field => ['nullable', 'array', 'max:' . count(ShopProductVariant::VALUE_FIELDS), function (string $path, mixed $ids, Closure $fail): void {
                $ids = is_array($ids) ? array_filter($ids, 'is_numeric') : [];
                if ($ids && ShopAttributeValue::whereKey($ids)->pluck('attribute_id')->unique()->count() !== count($ids)) {
                    $fail('Choose existing values, each of another attribute.');
                }
            }],
            "{$field}.*" => ['integer'],
        ];
    }

    /**
     * @description Columns of the variant.
     * @param array<string, mixed> $data Data of the variant; without `attribute_value_ids` nothing changes, empty = no values.
     * @return array<string, int|null>
     */
    public static function columns(array $data): array
    {
        if (!array_key_exists('attribute_value_ids', $data)) {
            return [];
        }
        $ids = array_values((array) ($data['attribute_value_ids'] ?? []));

        return array_combine(ShopProductVariant::VALUE_FIELDS, array_map(fn (int $n) => isset($ids[$n]) ? (int) $ids[$n] : null, array_keys(ShopProductVariant::VALUE_FIELDS)));
    }
}
