<?php

/**
 * @file ProductTransfer.php
 * @path app/Apps/Shop/Services/ProductTransfer.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Goods in a table (CSV): the whole catalogue out with prices and pieces, and back with the changes. A row is a product or its variant.
 * @note Pieces: the table carries the number at the time of the export, so only the difference the person wrote is applied and goods sold meanwhile are not
 *   put back.
 * @note New products can be made from the table, new variants cannot - they are made in the product, with their attributes.
 * @dependencies ProductTable (cells), Stock, ShopProduct, ShopProductVariant, ShopProductPrice
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopCategory;
use App\Apps\Shop\Models\ShopManufacturer;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductPrice;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Models\ShopSupplier;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Support\Ean;
use App\Apps\Shop\Support\ProductTable;
use App\Apps\Shop\Support\ShopFeatures;
use App\Apps\Shop\Support\Stock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ProductTransfer
{
    /** @var string What a row does. */
    public const CREATE = 'create';
    public const UPDATE = 'update';
    public const SAME = 'same';
    public const ERROR = 'error';

    /** @var int The most characters of a text. */
    private const LENGTHS = ['name' => 200, 'variant' => 100, 'sku' => 50, 'short_description' => 500, 'description' => 65535];

    /** @var int VAT rate of new goods of a seller who is no VAT payer. */
    private const USUAL_VAT = 21;

    /** @var array<int, string> Full names of the categories by id. */
    private array $categories;

    /** @var bool A seller without VAT has no column with the rate. */
    private readonly bool $vatPayer;

    /**
     * @param bool $seesCosts The account may see and change the purchase prices.
     * @param bool $mayCreate The account may create products.
     * @param array{warehouse_id?: int|null} $place Where the changed pieces belong (WarehouseAccess::home()).
     */
    public function __construct(private readonly bool $seesCosts, private readonly bool $mayCreate = true, private readonly array $place = [])
    {
        $this->vatPayer = (bool) (ShopSiteSetting::first()->is_vat_payer ?? true);
        $this->categories = self::categoryPaths();
    }

    /**
     * @description Columns of the table for this e-shop and account.
     * @return array<int, string>
     */
    public function columns(): array
    {
        $prices = array_map(fn (string $currency) => 'price_' . $currency, array_values(array_unique([Currencies::BASE, ...Currencies::shown()])));

        return array_values(array_filter([
            'product_id', ShopFeatures::on(ShopFeatures::VARIANTS) ? 'variant_id' : null, 'name', ShopFeatures::on(ShopFeatures::VARIANTS) ? 'variant' : null, 'sku', 'ean', 'category',
            ShopFeatures::on(ShopFeatures::MANUFACTURERS) ? 'manufacturer' : null, ShopFeatures::on(ShopFeatures::SUPPLIERS) ? 'supplier' : null, ...$prices, $this->vatPayer ? 'vat_rate' : null,
            $this->seesCosts ? 'cost_price' : null, 'stock', 'stock_exported', 'warning_level', 'weight', 'active', 'short_description', 'description',
        ]));
    }

    /**
     * @description The catalogue without the trash; the variants follow their product.
     * @param string $lang Language of the headings (cz | en).
     * @return string CSV.
     */
    public function export(string $lang): string
    {
        $columns = $this->columns();
        $out = fopen('php://temp', 'r+');
        ProductTable::write($out, array_map(fn (string $column) => ProductTable::heading($column, $lang), $columns));
        ShopProduct::with(['prices', 'variants.prices', 'manufacturer', 'supplier'])->orderBy('id')->chunkById(200, function (Collection $products) use ($out, $columns, $lang): void {
            foreach ($products as $product) {
                foreach ([[$product, null], ...$product->variants->sortBy('id')->map(fn (ShopProductVariant $variant) => [$product, $variant])->all()] as [$one, $variant]) {
                    $values = $this->valuesOf($one, $variant);
                    ProductTable::write($out, array_map(fn (string $column) => ProductTable::cell($column, $values[$column] ?? null, $lang), $columns));
                }
            }
        });
        rewind($out);

        return "\u{FEFF}" . stream_get_contents($out);
    }

    /**
     * @description What the rows of a table would do. Only the columns that are in the table are looked at and an empty cell changes nothing.
     * @param array<int, array<string, string>> $rows Rows of ProductTable::read(), keys = numbers of the lines.
     * @return array<int, array{row: int, action: string, name: string, changes: array<string, array{0: mixed, 1: mixed}>, problems: array<string, string>, product: ?ShopProduct, variant: ?ShopProductVariant}>
     */
    public function plan(array $rows): array
    {
        $products = ShopProduct::with(['prices', 'variants.prices', 'manufacturer', 'supplier'])->get()->keyBy('id');
        $variants = $products->flatMap(fn (ShopProduct $product) => $product->variants)->keyBy('id');
        $bySku = $products->filter(fn (ShopProduct $product) => (string) $product->sku !== '')->keyBy(fn (ShopProduct $product) => mb_strtolower($product->sku));
        $variantBySku = $variants->filter(fn (ShopProductVariant $variant) => (string) $variant->sku_variant !== '')->keyBy(fn (ShopProductVariant $variant) => mb_strtolower($variant->sku_variant));
        $seen = $codes = $plan = [];
        foreach ($rows as $line => $cells) {
            $problems = [];
            $row = $this->parse($cells, $problems);
            [$product, $variant] = $this->find($row, $products, $variants, $bySku, $variantBySku, $problems);
            $key = $variant ? "v{$variant->id}" : ($product ? "p{$product->id}" : 'new' . mb_strtolower($row['sku'] ?? "#{$line}"));
            if (!$problems && isset($seen[$key])) {
                $problems['name'] = 'twice';
            }
            $seen[$key] = true;
            $changes = $problems ? [] : $this->changes($row, $product, $variant, $problems, $codes);
            $plan[] = [
                'row' => $line, 'product' => $product, 'variant' => $variant, 'changes' => $changes, 'problems' => $problems,
                'name'   => trim(($product->name ?? $row['name'] ?? $row['sku'] ?? '') . ($variant ? " – {$variant->variant_name}" : '')),
                'action' => $problems ? self::ERROR : ($product ? ($changes ? self::UPDATE : self::SAME) : self::CREATE),
            ];
        }

        return $plan;
    }

    /**
     * @description Does what the plan says, every row as one whole of its own.
     * @param array<int, array<string, mixed>> $plan Plan of plan().
     * @param string $document Name of the file, for the stock movements.
     * @return array{created: int, updated: int, skipped: int}
     */
    public function run(array $plan, string $document): array
    {
        $done = ['created' => 0, 'updated' => 0, 'skipped' => 0];
        foreach ($plan as $row) {
            if ($row['action'] === self::SAME) {
                continue;
            }
            if ($row['action'] === self::ERROR) {
                $done['skipped']++;
                continue;
            }
            try {
                DB::transaction(fn () => $row['action'] === self::CREATE ? $this->create($row['changes']) : $this->update($row, $document));
                $done[$row['action'] === self::CREATE ? 'created' : 'updated']++;
            } catch (\Throwable $e) {
                // Somebody sold or changed the goods since the check; the others go on.
                report($e);
                $done['skipped']++;
            }
        }

        return $done;
    }

    /** @description Present values of a row. @return array<string, mixed> */
    private function valuesOf(ShopProduct $product, ?ShopProductVariant $variant): array
    {
        $goods = $variant ?? $product;
        $prices = $goods->prices;
        $values = [
            'product_id' => $product->id, 'variant_id' => $variant?->id, 'name' => $product->name, 'variant' => $variant?->variant_name, 'sku' => $variant ? $variant->sku_variant : $product->sku, 'ean' => $goods->ean,
            'vat_rate' => $prices?->vat_rate, 'cost_price' => $prices?->cost_price_eur, 'warning_level' => $goods->stock_warning_level, 'weight' => $goods->weight,
            // Pieces of a product with variants are the ones of the variants.
            'stock' => $pieces = $variant || $product->variants->isEmpty() ? (int) $goods->stock_quantity : null, 'stock_exported' => $pieces,
        ];
        foreach (Currencies::SUPPORTED as $currency) {
            $values['price_' . $currency] = $prices?->regularIn($currency);
        }

        return $variant ? $values : $values + [
            'category' => $this->categories[$product->category_id] ?? null, 'manufacturer' => $product->manufacturer?->name, 'supplier' => $product->supplier?->name,
            'active' => (bool) $product->is_active, 'short_description' => $product->short_description, 'description' => $product->description,
        ];
    }

    /**
     * @description Cells as values; an empty one is left out.
     * @param array<string, string> $cells Cells by column.
     * @param array<string, string> $problems Column => what is wrong (filled in).
     * @return array<string, mixed>
     */
    private function parse(array $cells, array &$problems): array
    {
        $row = [];
        foreach ($cells as $column => $cell) {
            if ($cell === '') {
                continue;
            }
            $value = match (true) {
                in_array($column, ['product_id', 'variant_id', 'stock', 'stock_exported', 'warning_level'], true) => ProductTable::whole($cell),
                str_starts_with($column, 'price_'), in_array($column, ['vat_rate', 'cost_price', 'weight'], true) => ProductTable::decimal($cell),
                $column === 'active' => ProductTable::yes($cell),
                default => $cell,
            };
            $limit = match (true) {
                str_starts_with($column, 'price_') => $value === null || $value < 0.01 || $value > 99999999,
                $column === 'vat_rate'  => $value === null || $value > 100,
                $column === 'weight'    => $value === null || $value > 99999,
                // The column of the database counts bytes, a Czech letter takes two.
                $column === 'description' => strlen((string) $value) > self::LENGTHS[$column],
                isset(self::LENGTHS[$column]) => mb_strlen((string) $value) > self::LENGTHS[$column],
                in_array($column, ['stock', 'stock_exported', 'warning_level'], true) => $value === null || $value > 1000000,
                default => $value === null,
            };
            if ($limit) {
                $problems[$column] = isset(self::LENGTHS[$column]) ? 'long' : 'value';
            } else {
                $row[$column] = $value;
            }
        }

        return $row;
    }

    /**
     * @description Goods of a row: by the ids, else by the SKU of a product or of a variant.
     * @param array<string, mixed> $row Values.
     * @param Collection<int, ShopProduct> $products Products by id.
     * @param Collection<int, ShopProductVariant> $variants Variants by id.
     * @param Collection<string, ShopProduct> $bySku Products by SKU.
     * @param Collection<string, ShopProductVariant> $variantBySku Variants by SKU.
     * @param array<string, string> $problems Column => what is wrong (filled in).
     * @return array{0: ?ShopProduct, 1: ?ShopProductVariant} Nothing = new goods.
     */
    private function find(array $row, Collection $products, Collection $variants, Collection $bySku, Collection $variantBySku, array &$problems): array
    {
        $sku = isset($row['sku']) ? mb_strtolower($row['sku']) : null;
        if (isset($row['variant_id'])) {
            $variant = $variants->get($row['variant_id']);
            if (!$variant || (isset($row['product_id']) && $variant->product_id !== $row['product_id'])) {
                $problems['variant_id'] = 'unknown';
            }

            return $problems ? [null, null] : [$products[$variant->product_id], $variant];
        }
        if (isset($row['product_id']) && !$products->has($row['product_id'])) {
            $problems['product_id'] = 'unknown';

            return [null, null];
        }
        $product = isset($row['product_id']) ? $products[$row['product_id']] : ($sku !== null ? $bySku->get($sku) : null);
        $variant = !isset($row['product_id']) && !$product && $sku !== null ? $variantBySku->get($sku) : null;
        if (!$variant && isset($row['variant'])) {
            $problems['variant'] = 'new_variant';
        }

        return [$variant ? $products[$variant->product_id] : $product, $variant];
    }

    /**
     * @description What of the row differs from the goods, checked like the form checks it.
     * @param array<string, mixed> $row Values.
     * @param ShopProduct|null $product The product, null = a new one.
     * @param ShopProductVariant|null $variant The variant.
     * @param array<string, string> $problems Column => what is wrong (filled in).
     * @param array<string, bool> $codes Codes given by the rows before (filled in).
     * @return array<string, array{0: mixed, 1: mixed}> Column => [before, after].
     */
    private function changes(array $row, ?ShopProduct $product, ?ShopProductVariant $variant, array &$problems, array &$codes): array
    {
        $now = $product ? $this->valuesOf($product, $variant) : [];
        unset($row['product_id'], $row['variant_id']);
        if ($variant) {
            // The product has a row of its own.
            $row = array_diff_key($row, array_flip(['name', 'category', 'manufacturer', 'supplier', 'active', 'short_description', 'description']));
        }
        if (isset($row['stock'])) {
            if ($product && $now['stock'] === null) {
                $problems['stock'] = 'at_variants';
            } elseif ($product) {
                // Pieces sold since the export stay sold: only the difference written into the table counts.
                $row['stock'] = $now['stock'] + $row['stock'] - ($row['stock_exported'] ?? $now['stock']);
                $row['stock'] < 0 && $problems['stock'] = 'short';
            }
        }
        unset($row['stock_exported']);
        isset($row['ean']) && $row['ean'] = Ean::normalize($row['ean']);

        $changes = [];
        foreach ($row as $column => $value) {
            if (!self::isSame($now[$column] ?? null, $value)) {
                $changes[$column] = [$now[$column] ?? null, $value];
            }
        }
        foreach (['category' => fn (string $name) => $this->categoryId($name), 'manufacturer' => fn (string $name) => self::idOf(ShopManufacturer::class, $name), 'supplier' => fn (string $name) => self::idOf(ShopSupplier::class, $name)] as $column => $id) {
            if (isset($changes[$column]) && $id($changes[$column][1]) === null) {
                $problems[$column] = 'unknown';
            }
        }
        $this->checkCodes($changes, $product, $variant, $problems, $codes);
        $this->checkPrices($row, $changes, $variant ? $variant->prices : $product?->prices, $product, $problems);
        if (($changes['active'][1] ?? false) && !isset($row['category']) && !$product?->category_id) {
            $problems['active'] = 'no_category';
        }
        if (!$product) {
            foreach (['name', 'price_EUR', ...($this->vatPayer ? ['vat_rate'] : [])] as $column) {
                isset($row[$column]) || isset($problems[$column]) || $problems[$column] = 'needed';
            }
            $this->mayCreate || $problems['name'] = 'forbidden';
        }

        return $problems ? [] : $changes;
    }

    /** @description A code belongs to one piece of goods, in the e-shop and in the table. */
    private function checkCodes(array $changes, ?ShopProduct $product, ?ShopProductVariant $variant, array &$problems, array &$codes): void
    {
        foreach (['sku', 'ean'] as $column) {
            $code = $changes[$column][1] ?? null;
            if ($code === null) {
                continue;
            }
            $taken = match (true) {
                $column === 'ean' => Ean::isTaken($code, $product?->id) || ($product && self::hasEan($product, $variant, $code)),
                $variant !== null => ShopProductVariant::withTrashed()->where('sku_variant', $code)->whereKeyNot($variant->id)->exists(),
                default           => ShopProduct::withTrashed()->where('sku', $code)->whereKeyNot($product->id ?? 0)->exists(),
            };
            $key = $column . ($column === 'sku' && $variant ? '_variant' : '') . mb_strtolower($code);
            if ($column === 'ean' && !Ean::isValid($code)) {
                $problems['ean'] = 'value';
            } elseif ($taken || isset($codes[$key])) {
                $problems[$column] = 'taken';
            }
            $codes[$key] = true;
        }
    }

    /** @description Whether other goods of the same product have the code. */
    private static function hasEan(ShopProduct $product, ?ShopProductVariant $variant, string $code): bool
    {
        return ($variant && $product->ean === $code) || $product->variants->contains(fn (ShopProductVariant $other) => $other->id !== $variant?->id && $other->ean === $code);
    }

    /** @description A price in another currency needs the one in euro; a running sale stays lower than the new price. */
    private function checkPrices(array $row, array $changes, ?ShopProductPrice $prices, ?ShopProduct $product, array &$problems): void
    {
        foreach (array_filter(array_keys($changes), fn (string $column) => str_starts_with($column, 'price_')) as $column) {
            $currency = substr($column, 6);
            $sale = $currency === Currencies::BASE ? $prices?->sale_price_eur : ($prices?->sale_currency_prices[$currency] ?? null);
            if ($sale !== null && $changes[$column][1] <= (float) $sale) {
                $problems[$column] = 'below_sale';
            } elseif ($product && !$prices && !isset($row['price_EUR'])) {
                $problems['price_EUR'] = 'needed';
            }
        }
        if ($product && !$prices && !isset($row['price_EUR']) && (isset($changes['vat_rate']) || isset($changes['cost_price']))) {
            $problems['price_EUR'] = 'needed';
        }
    }

    /**
     * @description A new product; shown only when the table says so and it has a category.
     * @param array<string, array{0: mixed, 1: mixed}> $changes Values.
     * @return void
     */
    private function create(array $changes): void
    {
        $row = array_map(fn (array $change) => $change[1], $changes);
        $maker = isset($row['manufacturer']) ? self::idOf(ShopManufacturer::class, $row['manufacturer']) : (ShopFeatures::on(ShopFeatures::MANUFACTURERS) ? null : ShopManufacturer::own()->id);
        $category = isset($row['category']) ? $this->categoryId($row['category']) : null;
        $product = ShopProduct::create([
            'slug' => ShopProduct::uniqueSlug($row['name']), 'category_id' => $category, 'manufacturer_id' => $maker, 'supplier_id' => isset($row['supplier']) ? self::idOf(ShopSupplier::class, $row['supplier']) : null,
            'is_active' => $row['active'] ?? false, 'stock_quantity' => 0, 'stock_warning_level' => $row['warning_level'] ?? 10,
        ] + array_intersect_key($row, array_flip(['name', 'sku', 'ean', 'weight', 'short_description', 'description'])));
        $product->syncCategories(array_filter([$category]), $category);
        // The rate a seller without VAT does not see is the same as in the form.
        $product->prices()->create(self::priceRow($row + ['vat_rate' => self::USUAL_VAT], null));
        Stock::change($product->id, null, $row['stock'] ?? 0, ShopStockMovement::OPENING, $this->place);
    }

    /**
     * @description Changes goods.
     * @param array<string, mixed> $row Row of the plan.
     * @param string $document Name of the file.
     * @return void
     */
    private function update(array $row, string $document): void
    {
        [$product, $variant] = [$row['product'], $row['variant']];
        $values = array_map(fn (array $change) => $change[1], $row['changes']);
        $goods = $variant ?? $product;
        if (isset($row['changes']['stock'])) {
            Stock::change($product->id, $variant?->id, $values['stock'] - $row['changes']['stock'][0], ShopStockMovement::CORRECTION, $this->place + ['document' => mb_substr($document, 0, 100)]);
        }
        $columns = [];
        foreach (['name' => 'name', 'sku' => $variant ? 'sku_variant' : 'sku', 'ean' => 'ean', 'variant' => 'variant_name', 'warning_level' => 'stock_warning_level', 'weight' => 'weight', 'active' => 'is_active',
            'short_description' => 'short_description', 'description' => 'description'] as $column => $field) {
            array_key_exists($column, $values) && $columns[$field] = $values[$column];
        }
        isset($values['manufacturer']) && $columns['manufacturer_id'] = self::idOf(ShopManufacturer::class, $values['manufacturer']);
        isset($values['supplier']) && $columns['supplier_id'] = self::idOf(ShopSupplier::class, $values['supplier']);
        if (isset($values['category'])) {
            // Another main category; the other ones stay.
            $main = $this->categoryId($values['category']);
            $others = $product->categories()->pluck('shop_categories.id')->reject(fn ($id) => $id === $product->category_id)->all();
            $product->syncCategories(array_values(array_unique([$main, ...$others])), $main);
        }
        if ($columns) {
            // The pieces were moved in the database meanwhile; the model must not write the old number back.
            $goods->refresh()->update($columns);
        }
        $prices = array_filter($values, fn (string $column) => str_starts_with($column, 'price_') || in_array($column, ['vat_rate', 'cost_price'], true), ARRAY_FILTER_USE_KEY);
        if ($prices) {
            $present = $goods->prices()->first();
            $base = $present ?? $product->prices()->first();
            $data = self::priceRow($prices + ['vat_rate' => $base?->vat_rate], $present);
            $present ? $present->update($data) : $goods->prices()->create($data + ['product_id' => $product->id]);
        }
    }

    /**
     * @description Data of a price row; what is not in the table stays.
     * @param array<string, mixed> $row Values of the table.
     * @param ShopProductPrice|null $present Present row.
     * @return array<string, mixed>
     */
    private static function priceRow(array $row, ?ShopProductPrice $present): array
    {
        $price = (float) ($row['price_EUR'] ?? $present?->price_eur_with_vat);
        $rate = (float) ($row['vat_rate'] ?? $present?->vat_rate);
        $others = $present?->currency_prices ?? [];
        foreach (array_diff(Currencies::SUPPORTED, [Currencies::BASE]) as $currency) {
            isset($row['price_' . $currency]) && $others[$currency] = $row['price_' . $currency];
        }

        return ['vat_rate' => $rate, 'price_eur_with_vat' => $price, 'price_eur_without_vat' => round($price / (1 + $rate / 100), 2), 'currency_prices' => Currencies::clean($others)]
            + (isset($row['cost_price']) ? ['cost_price_eur' => $row['cost_price']] : []);
    }

    /** @description The same value, whatever way it is written ("12,50" and 12.5, a line break of Windows). */
    private static function isSame(mixed $before, mixed $after): bool
    {
        if ($before === null || is_bool($after)) {
            return $before === $after;
        }

        return is_numeric($before) && (is_int($after) || is_float($after)) ? abs((float) $before - $after) < 0.00001 : preg_replace('/\R/u', "\n", trim((string) $before)) === preg_replace('/\R/u', "\n", trim((string) $after));
    }

    /** @description Category by its full name ("Clothes > Shirts"). */
    private function categoryId(string $name): ?int
    {
        $plain = fn (string $path) => mb_strtolower(preg_replace('/\s*>\s*/', ' > ', trim($path)));
        $ids = array_keys(array_map($plain, $this->categories), $plain($name), true);

        return count($ids) === 1 ? $ids[0] : null;
    }

    /** @description Record of a code list by its name; two of the same name are no answer. @param class-string<\Illuminate\Database\Eloquent\Model> $model */
    private static function idOf(string $model, string $name): ?int
    {
        $ids = $model::query()->where('name', $name)->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    /** @description Full names of the categories by id. @return array<int, string> */
    private static function categoryPaths(): array
    {
        $all = ShopCategory::query()->get(['id', 'parent_id', 'name'])->keyBy('id');

        return $all->map(function (ShopCategory $category) use ($all): string {
            $names = [];
            // At most as many steps as there are categories - a circle in the data must not hang.
            for ($steps = $all->count(); $category && $steps >= 0; $steps--) {
                array_unshift($names, $category->name);
                $category = $category->parent_id ? $all->get($category->parent_id) : null;
            }

            return implode(' > ', $names);
        })->all();
    }
}
