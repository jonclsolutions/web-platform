<?php

/**
 * @file DemoShopCatalogue.php
 * @path app/Apps/Shop/Console/Demo/DemoShopCatalogue.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Demo goods of the e-shop with everything around them: categories, attributes, variants, prices, pictures, parameters, files, suppliers, manufacturers, warehouses, coupons, shipping methods, purchase orders and stock-takings.
 */

namespace App\Apps\Shop\Console\Demo;

use App\Apps\Shop\Models\ShopPurchaseOrder;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Models\ShopStocktake;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Services\ProductExtras;
use App\Apps\Shop\Services\ProductImages;
use App\Apps\Shop\Support\ShopFeatures;
use App\Apps\Shop\Support\Stock;
use App\Models\User;
use App\Support\Auth\AccountAuthority;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class DemoShopCatalogue
{
    use DemoShopRows;

    /** @description Marks: codes, slugs, names. */
    public const CODE = 'DEMO-';
    public const SLUG = 'demo-';
    public const NAME = ' (demo)';

    /** @description Pieces of every item received at the start, and the ones carried to the demo store. */
    private const RECEIVED = 400;
    private const IN_STORE = 60;

    /** @description Colours of the variants: name => [English, red, green, blue]. */
    private const COLOURS = ['Černá' => ['Black', 38, 38, 42], 'Bílá' => ['White', 252, 252, 252], 'Modrá' => ['Blue', 52, 98, 168]];

    /** @description Categories: slug => [name, English, parent]. */
    private const CATEGORIES = [
        'obleceni' => ['Oblečení', 'Clothing', null], 'tricka' => ['Trička', 'T-shirts', 'obleceni'], 'domacnost' => ['Domácnost', 'Home', null],
        'papir' => ['Knihy a papír', 'Books and paper', null],
    ];

    /**
     * @description The goods: code => name, English name, category, shape, colour, price in EUR and CZK, purchase price, VAT rate, weight, short text, its English.
     *   More keys: colours / sizes (variants), sale (EUR, CZK), unit (code, contents), stock (a number instead of the usual one), off (not offered).
     */
    private const GOODS = [
        'TRICKO'   => ['name' => 'Bavlněné tričko', 'en' => 'Cotton T-shirt', 'in' => 'tricka', 'shape' => 'shirt', 'rgb' => [38, 38, 42], 'eur' => 19.9, 'czk' => 499, 'cost' => 8, 'vat' => 21, 'kg' => 0.2, 'text' => 'Tričko ze stoprocentní bavlny.', 'text_en' => 'A T-shirt of pure cotton.', 'colours' => ['Černá', 'Bílá', 'Modrá'], 'sizes' => ['S', 'M', 'L']],
        'MIKINA'   => ['name' => 'Mikina s kapucí', 'en' => 'Hoodie', 'in' => 'obleceni', 'shape' => 'hoodie', 'rgb' => [122, 66, 84], 'eur' => 49, 'czk' => 1229, 'cost' => 21, 'vat' => 21, 'kg' => 0.6, 'text' => 'Teplá mikina s kapucí a kapsou.', 'text_en' => 'A warm hoodie with a pocket.', 'sizes' => ['S', 'M', 'L', 'XL'], 'sale' => [39, 979]],
        'HRNEK'    => ['name' => 'Keramický hrnek', 'en' => 'Ceramic mug', 'in' => 'domacnost', 'shape' => 'mug', 'rgb' => [196, 92, 60], 'eur' => 12.9, 'czk' => 329, 'cost' => 4.5, 'vat' => 21, 'kg' => 0.4, 'text' => 'Hrnek na 300 ml.', 'text_en' => 'A mug for 300 ml.'],
        'BATOH'    => ['name' => 'Městský batoh', 'en' => 'City backpack', 'in' => 'obleceni', 'shape' => 'backpack', 'rgb' => [66, 104, 88], 'eur' => 59, 'czk' => 1479, 'cost' => 27, 'vat' => 21, 'kg' => 0.9, 'text' => 'Batoh s přihrádkou na notebook.', 'text_en' => 'A backpack with a place for a laptop.'],
        'ZAPISNIK' => ['name' => 'Linkovaný zápisník', 'en' => 'Lined notebook', 'in' => 'papir', 'shape' => 'book', 'rgb' => [58, 92, 140], 'eur' => 7.9, 'czk' => 199, 'cost' => 2.4, 'vat' => 21, 'kg' => 0.25, 'text' => 'Zápisník A5, 160 stran.', 'text_en' => 'A5 notebook, 160 pages.'],
        'KUCHARKA' => ['name' => 'Kuchařka pro začátečníky', 'en' => 'Cookbook for beginners', 'in' => 'papir', 'shape' => 'book', 'rgb' => [176, 60, 56], 'eur' => 17.9, 'czk' => 449, 'cost' => 9, 'vat' => 0, 'kg' => 0.7, 'text' => 'Šedesát jednoduchých receptů.', 'text_en' => 'Sixty simple recipes.'],
        'MYDLO'    => ['name' => 'Levandulové mýdlo', 'en' => 'Lavender soap', 'in' => 'domacnost', 'shape' => 'soap', 'rgb' => [150, 128, 190], 'eur' => 4.5, 'czk' => 115, 'cost' => 1.3, 'vat' => 21, 'kg' => 0.12, 'text' => 'Tuhé mýdlo, 100 g.', 'text_en' => 'A bar of soap, 100 g.', 'unit' => ['kg', 100]],
        'SVICKA'   => ['name' => 'Sójová svíčka', 'en' => 'Soy candle', 'in' => 'domacnost', 'shape' => 'candle', 'rgb' => [214, 170, 84], 'eur' => 14.9, 'czk' => 369, 'cost' => 5.2, 'vat' => 21, 'kg' => 0.35, 'text' => 'Hoří asi 35 hodin.', 'text_en' => 'Burns for about 35 hours.', 'stock' => 3],
        'LAMPA'    => ['name' => 'Stolní lampa', 'en' => 'Desk lamp', 'in' => 'domacnost', 'shape' => 'lamp', 'rgb' => [70, 78, 92], 'eur' => 79, 'czk' => 1979, 'cost' => 38, 'vat' => 21, 'kg' => 1.8, 'text' => 'Lampa s nastavitelným ramenem.', 'text_en' => 'A lamp with an adjustable arm.', 'stock' => 0],
        'PLAKAT'   => ['name' => 'Plakát Hory', 'en' => 'Poster Mountains', 'in' => 'domacnost', 'shape' => 'poster', 'rgb' => [96, 130, 160], 'eur' => 9.9, 'czk' => 249, 'cost' => 3, 'vat' => 21, 'kg' => 0.1, 'text' => 'Rozpracovaný produkt, zatím vypnutý.', 'text_en' => 'A product being prepared.', 'off' => true],
    ];

    /** @var array<int, array<string, mixed>> Items with their prices (offer()). */
    private array $goods = [];

    private ?int $supplier = null;
    private ?int $store = null;

    /**
     * @description Writes the goods as they were before the first order.
     * @param Carbon $start Moment the goods were first received.
     * @return array{goods: array<int, array<string, mixed>>, store: int|null, shipping: array<string, int>, coupon: int|null} What the orders need.
     */
    public function write(Carbon $start): array
    {
        $on = ShopFeatures::on(...);
        $this->supplier = $supplier = $on(ShopFeatures::SUPPLIERS) ? $this->keep('shop_suppliers', ['name' => 'Velkoobchod Vzor' . self::NAME], ['contact_person' => 'Karel Vzorný', 'email' => 'demo-dodavatel@example.com', 'phone' => '+420601000900', 'address' => 'Skladová 1', 'city' => 'Brno', 'postal_code' => '60200', 'country' => 'CZ', 'payment_terms' => '14 dní', 'is_active' => true], $start) : null;
        $makers = $on(ShopFeatures::MANUFACTURERS) ? [
            $this->keep('shop_manufacturers', ['name' => 'Dílna Vzor' . self::NAME], ['address' => 'Dílenská 5, 602 00 Brno, Česko', 'contact' => 'demo-vyrobce@example.com', 'outside_eu' => false], $start),
            $this->keep('shop_manufacturers', ['name' => 'Sample Works Ltd.' . self::NAME], ['address' => '1 Sample Street, London, UK', 'contact' => 'demo-works@example.com', 'outside_eu' => true, 'eu_person_name' => 'Zástupce Vzor', 'eu_person_address' => 'Zástupná 2, 110 00 Praha, Česko', 'eu_person_contact' => 'demo-zastupce@example.com'], $start),
        ] : [];
        $this->store = $store = $this->warehouses($start);
        $categories = $this->categories($start);
        $values = $on(ShopFeatures::VARIANTS) ? $this->attributes($start) : [];
        $products = [];
        foreach (array_keys(self::GOODS) as $index => $code) {
            $products[$code] = $this->product($code, $index, $categories, $values, ['supplier_id' => $supplier, 'manufacturer_id' => $makers[$index % 4 === 3 ? 1 : 0] ?? null, 'gpsr_exempt' => $makers === []], $start);
        }
        $this->extras($products, $start);
        $this->stock($start);
        $coupon = $on(ShopFeatures::COUPONS) ? $this->coupons($categories, $start) : null;

        return ['goods' => array_values(array_filter($this->goods, fn (array $item) => $item['sold'])), 'store' => $store, 'shipping' => $this->shipping($start), 'coupon' => $coupon];
    }

    /**
     * @description Deletes the demo goods and everything around them. What other records use (an order made during the test, an own product in a demo
     *   category) stays, and the next run uses it again.
     * @return int Number of the deleted records.
     */
    public function remove(): int
    {
        $sets = [];
        DB::table('shop_purchase_orders')->where('number', 'like', self::CODE . '%')->delete();
        DB::table('shop_stocktakes')->where('name', 'like', '%' . self::NAME)->delete();
        $ids = $this->marked('shop_products', 'sku', self::CODE . '%');
        $files = DB::table('shop_product_images')->whereIn('product_id', $ids)->pluck('image_path', 'id');
        $downloads = DB::table('shop_product_files')->whereIn('product_id', $ids)->pluck('file_path', 'id');
        $sets[] = $products = $this->drop('shop_products', $ids, [['shop_order_items', 'product_id'], ['shop_purchase_order_items', 'product_id'], ['shop_stocktake_items', 'product_id']]);
        DB::table('shop_stock_movements')->whereIn('product_id', $products)->delete();
        // The rows went with the goods; a file nobody has any more goes too, a picture added by hand to a demo product as well.
        Storage::disk('public')->delete($files->diff(DB::table('shop_product_images')->pluck('image_path'))->map(fn (string $file) => ProductImages::FOLDER . basename($file))->values()->all());
        ProductExtras::deleteFiles($downloads->diff(DB::table('shop_product_files')->pluck('file_path'))->values()->all());

        $sets[] = $this->drop('shop_coupons', $this->marked('shop_coupons', 'code', 'DEMO%'), [['shop_orders', 'coupon_id']]);
        $sets[] = $this->drop('shop_shipping_methods', $this->marked('shop_shipping_methods', 'code', self::SLUG . '%'), [['shop_orders', 'shipping_method_id']]);
        $sets[] = $this->drop('shop_suppliers', $this->marked('shop_suppliers', 'name', '%' . self::NAME), [['shop_products', 'supplier_id'], ['shop_purchase_orders', 'supplier_id']]);
        $sets[] = $this->drop('shop_manufacturers', $this->marked('shop_manufacturers', 'name', '%' . self::NAME), [['shop_products', 'manufacturer_id']]);
        $attributes = $this->marked('shop_attributes', 'name', '%' . self::NAME);
        $values = DB::table('shop_attribute_values')->whereIn('attribute_id', $attributes)->pluck('attribute_id', 'id');
        $used = $values->only(collect([1, 2, 3])->flatMap(fn (int $place) => DB::table('shop_product_variants')->whereIn("attribute_value_{$place}_id", $values->keys())->pluck("attribute_value_{$place}_id"))->all());
        $sets[] = $this->drop('shop_attributes', array_values(array_diff($attributes, $used->all())));
        // From the deepest one.
        foreach (array_reverse($this->marked('shop_categories', 'slug', self::SLUG . '%')) as $id) {
            $sets[] = $this->drop('shop_categories', [$id], [['shop_product_categories', 'category_id'], ['shop_products', 'category_id'], ['shop_categories', 'parent_id']]);
        }
        $sets[] = $this->drop('shop_warehouses', $this->marked('shop_warehouses', 'name', '%' . self::NAME), [
            ['shop_orders', 'pickup_warehouse_id'], ['shop_order_item_sources', 'warehouse_id'], ['shop_purchase_orders', 'warehouse_id'], ['shop_shipments', 'warehouse_id'],
            ['shop_stocktakes', 'warehouse_id'], ['shop_stock_movements', 'warehouse_id'], ['shop_warehouse_stock', 'warehouse_id'],
        ]);

        return count(array_merge(...$sets));
    }

    /**
     * @description The main warehouse and a store with a pickup; the first system administrator belongs to it, which limits nothing.
     * @param Carbon $start Moment.
     * @return int|null The store; null = the e-shop has one place only.
     */
    private function warehouses(Carbon $start): ?int
    {
        ShopWarehouse::main();
        if (!ShopFeatures::on(ShopFeatures::WAREHOUSES)) {
            return null;
        }
        $store = $this->keep('shop_warehouses', ['name' => 'Prodejna Brno' . self::NAME], ['type' => ShopWarehouse::STORE, 'address' => 'Vzorová 10, 602 00 Brno', 'opening_hours' => 'Po–Pá 9–17', 'phone' => '+420601000800', 'pickup' => true, 'sort_order' => 10], $start);
        $admin = User::query()->orderBy('id')->get()->first(AccountAuthority::isSysadmin(...));
        if ($admin) {
            DB::table('shop_warehouse_users')->insertOrIgnore(['warehouse_id' => $store, 'user_id' => $admin->id]);
        }

        return $store;
    }

    /**
     * @description The categories; the first one had another address before.
     * @param Carbon $start Moment.
     * @return array<string, int> Key => id.
     */
    private function categories(Carbon $start): array
    {
        $ids = [];
        foreach (self::CATEGORIES as $slug => [$name, $english, $parent]) {
            $ids[$slug] = $this->keep('shop_categories', ['slug' => self::SLUG . $slug], ['name' => $name, 'description' => "Ukázková kategorie {$name}.", 'parent_id' => $parent ? $ids[$parent] : null, 'is_active' => true, 'sort_order' => 900 + count($ids), 'translations' => ['name' => ['en' => $english]]], $start);
        }
        DB::table('shop_category_old_slugs')->insertOrIgnore(['category_id' => $ids['obleceni'], 'slug' => self::SLUG . 'moda', 'created_at' => $start->copy()->utc()]);

        return $ids;
    }

    /**
     * @description Attributes the variants differ in.
     * @param Carbon $start Moment.
     * @return array<string, int> Name of the value => id.
     */
    private function attributes(Carbon $start): array
    {
        $ids = [];
        $sets = ['Barva' => ['Colour', array_map(fn (array $colour) => $colour[0], self::COLOURS)], 'Velikost' => ['Size', array_combine(['S', 'M', 'L', 'XL'], ['S', 'M', 'L', 'XL'])]];
        foreach ($sets as $name => [$english, $values]) {
            $attribute = $this->keep('shop_attributes', ['name' => $name . self::NAME], ['translations' => ['name' => ['en' => $english]]], $start);
            foreach (array_keys($values) as $order => $value) {
                $ids[$value] = $this->keep('shop_attribute_values', ['attribute_id' => $attribute, 'name' => $value], ['sort_order' => $order, 'translations' => ['name' => ['en' => $values[$value]]]], $start);
            }
        }

        return $ids;
    }

    /**
     * @description One product with its variants, prices and pictures; one kept from the last run stays as it is.
     * @param string $code Key of GOODS.
     * @param int $index Its place.
     * @param array<string, int> $categories Categories.
     * @param array<string, int> $values Values of the attributes, [] = the e-shop has no variants.
     * @param array<string, mixed> $links Supplier and manufacturer.
     * @param Carbon $start Moment.
     * @return int Id.
     */
    private function product(string $code, int $index, array $categories, array $values, array $links, Carbon $start): int
    {
        $about = self::GOODS[$code];
        $variants = $values === [] ? [] : $this->variantsOf($about);
        if ($id = DB::table('shop_products')->where('sku', self::CODE . $code)->value('id')) {
            DB::table('shop_products')->where('id', $id)->update(['deleted_at' => null]);
            foreach (DB::table('shop_product_variants')->where('product_id', $id)->whereNull('deleted_at')->get() as $row) {
                $this->offer((int) $id, $about, (int) $row->id, $row->variant_name, (string) $row->sku_variant, false);
            }
            if (!DB::table('shop_product_variants')->where('product_id', $id)->exists()) {
                $this->offer((int) $id, $about, null, null, self::CODE . $code, false);
            }

            return (int) $id;
        }
        $slug = self::SLUG . mb_strtolower($code);
        $id = $this->row('shop_products', $links + [
            'category_id' => $categories[$about['in']], 'name' => $about['name'], 'slug' => $slug, 'sku' => self::CODE . $code, 'ean' => $variants ? null : self::ean($index, 0),
            'short_description' => $about['text'], 'description' => "{$about['text']}\n\nUkázkový produkt k vyzkoušení e-shopu.", 'model_type' => 'Vzor ' . ($index + 1), 'weight' => $about['kg'],
            'safety_info' => $code === 'SVICKA' ? 'Hořící svíčku nenechávejte bez dozoru.' : null, 'stock_quantity' => 0, 'stock_warning_level' => 5,
            'is_active' => empty($about['off']), 'is_featured' => $index < 2, 'supplier_code' => $links['supplier_id'] ? 'V-' . (100 + $index) : null, 'supplier_min_quantity' => $links['supplier_id'] ? 10 : null, 'supplier_delivery_days' => $links['supplier_id'] ? 7 : null,
            'unit_code' => $about['unit'][0] ?? null, 'unit_quantity' => $about['unit'][1] ?? null,
            'translations' => ['name' => ['en' => $about['en']], 'short_description' => ['en' => $about['text_en']], 'description' => ['en' => "{$about['text_en']}\n\nA sample product for trying the e-shop."]],
        ], $start);
        DB::table('shop_product_categories')->insert(['product_id' => $id, 'category_id' => $categories[$about['in']], 'is_primary' => true, 'sort_order' => 0, 'created_at' => $start->copy()->utc(), 'updated_at' => $start->copy()->utc()]);
        $this->price($id, null, $about, $start);
        $this->row('shop_product_images', ['product_id' => $id, 'image_path' => DemoShopPictures::store(mb_strtolower($code), $about['shape'], $about['rgb']), 'alt_text' => $about['name'], 'is_primary' => true, 'sort_order' => 0], $start);
        foreach ($variants as $place => $names) {
            $sku = self::CODE . $code . '-' . ($place + 1);
            $variant = $this->row('shop_product_variants', ['product_id' => $id, 'variant_name' => implode(' - ', $names), 'sku_variant' => $sku, 'ean' => self::ean($index, $place + 1), 'stock_quantity' => 0, 'stock_warning_level' => 3,
                'attribute_value_1_id' => $values[$names[0]], 'attribute_value_2_id' => isset($names[1]) ? $values[$names[1]] : null,
                'translations' => ['variant_name' => ['en' => implode(' - ', array_map(fn (string $name) => self::COLOURS[$name][0] ?? $name, $names))]]], $start);
            $this->price($id, $variant, $about, $start);
            if (isset($names[1])) {
                $colour = self::COLOURS[$names[0]];
                $file = DemoShopPictures::PREFIX . mb_strtolower("{$code}-{$colour[0]}");
                $this->row('shop_product_images', ['product_id' => $id, 'variant_id' => $variant, 'alt_text' => "{$about['name']}, " . mb_strtolower($names[0]), 'is_primary' => true, 'sort_order' => 0,
                    'image_path' => Storage::disk('public')->exists(ProductImages::FOLDER . "{$file}.webp") ? "{$file}.webp" : DemoShopPictures::store(mb_strtolower("{$code}-{$colour[0]}"), $about['shape'], array_slice($colour, 1))], $start);
            }
            $this->offer($id, $about, $variant, implode(' - ', $names), $sku);
        }
        if ($variants === []) {
            $this->offer($id, $about, null, null, self::CODE . $code);
        }

        return $id;
    }

    /** @description Variants of a product as lists of values: every colour with every size. */
    private function variantsOf(array $about): array
    {
        $sizes = $about['sizes'] ?? [];

        return isset($about['colours']) ? collect($about['colours'])->crossJoin($sizes)->all() : array_map(fn (string $size) => [$size], $sizes);
    }

    /**
     * @description Remembers an item for the stock and the orders.
     * @param int $product Product.
     * @param array<string, mixed> $about Row of GOODS.
     * @param int|null $variant Variant.
     * @param string|null $name Name of the variant.
     * @param string $sku Code.
     * @param bool $new It has no pieces yet.
     * @return void
     */
    private function offer(int $product, array $about, ?int $variant, ?string $name, string $sku, bool $new = true): void
    {
        $this->goods[] = ['product' => $product, 'variant' => $variant, 'name' => $about['name'], 'variant_name' => $name, 'sku' => $sku, 'en' => $about['en'], 'vat' => $about['vat'], 'cost' => $about['cost'],
            'EUR' => $about['eur'], 'CZK' => $about['czk'], 'pieces' => $about['stock'] ?? self::RECEIVED, 'new' => $new, 'sold' => !isset($about['stock']) && empty($about['off'])];
    }

    /**
     * @description Prices of a product or a variant with their record; a discount has the lowest price of the 30 days before it.
     * @param int $product Product.
     * @param int|null $variant Variant.
     * @param array<string, mixed> $about Row of GOODS.
     * @param Carbon $start Moment.
     * @return void
     */
    private function price(int $product, ?int $variant, array $about, Carbon $start): void
    {
        $payer = ShopSiteSetting::first()->is_vat_payer ?? true;
        $rate = $payer ? $about['vat'] : 0;
        $sale = isset($about['sale']) ? ['sale_price_eur' => $about['sale'][0], 'sale_currency_prices' => ['CZK' => $about['sale'][1]], 'sale_from' => now()->subDays(5)->startOfDay()->utc(), 'sale_to' => now()->addDays(25)->startOfDay()->utc()] : [];
        $this->row('shop_product_prices', ['product_id' => $product, 'variant_id' => $variant, 'vat_rate' => $about['vat'], 'price_eur_with_vat' => $about['eur'], 'price_eur_without_vat' => round($about['eur'] / (1 + $rate / 100), 2), 'cost_price_eur' => $about['cost'],
            'currency_prices' => ['CZK' => $about['czk']]] + $sale + ($sale ? ['sale_reference' => ['EUR' => $about['eur'], 'CZK' => $about['czk']]] : []), $start);
        $log = ['product_id' => $product, 'variant_id' => $variant, 'offered' => empty($about['off']), 'prices' => ['EUR' => $about['eur'], 'CZK' => $about['czk']]];
        $this->row('shop_price_log', $log + ['valid_from' => $start->copy()->utc()], $start);
        if ($sale) {
            $this->row('shop_price_log', $log + ['sale_prices' => ['EUR' => $about['sale'][0], 'CZK' => $about['sale'][1]], 'sale_from' => $sale['sale_from'], 'sale_to' => $sale['sale_to'], 'valid_from' => now()->subDays(5)->startOfDay()->utc()], $start);
        }
    }

    /**
     * @description Parameters, a file to download, related goods and an old address of the goods.
     * @param array<string, int> $products Code => id.
     * @param Carbon $start Moment.
     * @return void
     */
    private function extras(array $products, Carbon $start): void
    {
        DB::table('shop_product_old_slugs')->insertOrIgnore(['product_id' => $products['HRNEK'], 'slug' => self::SLUG . 'salek', 'created_at' => $start->copy()->utc()]);
        $without = fn (string $table, string $code) => !DB::table($table)->where('product_id', $products[$code])->exists();
        if (ShopFeatures::on(ShopFeatures::PARAMETERS) && $without('shop_product_parameters', 'TRICKO')) {
            foreach ([['Materiál', 'Material', '100 % bavlna', '100% cotton'], ['Praní', 'Washing', 'na 40 °C', 'at 40 °C'], ['Gramáž', 'Weight', '180 g/m²', '180 g/m²']] as $order => [$name, $nameEn, $value, $valueEn]) {
                $this->row('shop_product_parameters', ['product_id' => $products['TRICKO'], 'name' => $name, 'value' => $value, 'sort_order' => $order, 'translations' => ['name' => ['en' => $nameEn], 'value' => ['en' => $valueEn]]], $start);
            }
        }
        if (ShopFeatures::on(ShopFeatures::DOWNLOADS) && $without('shop_product_files', 'LAMPA')) {
            $pdf = new Dompdf(new Options(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'fontCache' => sys_get_temp_dir(), 'tempDir' => sys_get_temp_dir()]));
            $pdf->loadHtml('<html><body><h1>Stolní lampa</h1><p>Ukázkový návod: připojte lampu do zásuvky a zapněte ji vypínačem na podstavci.</p></body></html>', 'UTF-8');
            $pdf->render();
            $file = (string) $pdf->output();
            $path = 'shop/product_files/demo-lampa.pdf';
            Storage::disk('local')->put($path, $file);
            $this->row('shop_product_files', ['product_id' => $products['LAMPA'], 'name' => 'Návod k použití', 'translations' => ['name' => ['en' => 'Instructions']], 'file_path' => $path, 'size' => strlen($file), 'sort_order' => 0], $start);
        }
        if (ShopFeatures::on(ShopFeatures::RELATED)) {
            foreach ([['TRICKO', 'MIKINA'], ['TRICKO', 'BATOH'], ['HRNEK', 'SVICKA'], ['ZAPISNIK', 'KUCHARKA']] as $order => [$from, $to]) {
                if ($without('shop_product_related', $from) || $order === 1) {
                    DB::table('shop_product_related')->insertOrIgnore(['product_id' => $products[$from], 'related_id' => $products[$to], 'sort_order' => $order]);
                }
            }
        }
    }

    /**
     * @description The pieces at the start: received from the supplier, a part carried to the store, a few damaged, and a closed stock-taking.
     * @param Carbon $start Moment of the receipt.
     * @return void
     */
    private function stock(Carbon $start): void
    {
        [$supplier, $store] = [$this->supplier, $this->store];
        $document = $supplier ? self::CODE . 'PO-1' : 'Počáteční stav' . self::NAME;
        $lines = [];
        foreach ($this->goods as $item) {
            $pieces = $item['new'] ? $item['pieces'] : 100;
            if ($pieces > 0 && ($item['sold'] || $item['new'])) {
                $this->move($start, $item, $pieces, ShopStockMovement::RECEIPT, ['unit_cost' => $item['cost'], 'document' => $document]);
                $lines[] = [$item, $pieces, $pieces];
            }
        }
        $sold = array_values(array_filter($this->goods, fn (array $item) => $item['sold']));
        if ($store) {
            foreach ($sold as $item) {
                $this->move($start->copy()->addHours(3), $item, -self::IN_STORE, ShopStockMovement::TRANSFER, ['document' => 'Na prodejnu' . self::NAME]);
                $this->move($start->copy()->addHours(3), $item, self::IN_STORE, ShopStockMovement::TRANSFER, ['document' => 'Na prodejnu' . self::NAME, 'warehouse_id' => $store]);
            }
        }
        $this->move($start->copy()->addDay(), $sold[count($sold) - 1], -2, ShopStockMovement::DAMAGE, ['note' => 'Poškozený obal' . self::NAME]);
        if ($supplier) {
            $this->purchase(1, $supplier, ShopPurchaseOrder::RECEIVED, $start->copy()->subDays(6), $start, $lines);
        }
        if (ShopFeatures::on(ShopFeatures::STOCK)) {
            $this->stocktake('Inventura čtvrtletí' . self::NAME, ShopStocktake::CLOSED, $start->copy()->addDays(2), array_slice($sold, 0, 6), $store, true);
        }
    }

    /**
     * @description What waits in the warehouse now, after the orders: a purchase order received in part, a new one, and an open stock-taking.
     * @return void
     */
    public function finish(): void
    {
        [$supplier, $store] = [$this->supplier, $this->store];
        $sold = array_values(array_filter($this->goods, fn (array $item) => $item['sold']));
        if ($supplier) {
            $this->purchase(2, $supplier, ShopPurchaseOrder::PARTIAL, now()->subDays(6), null, [[$sold[0], 40, 15], [$sold[1], 40, 0]], $store);
            $this->move(now()->subDays(2), $sold[0], 15, ShopStockMovement::RECEIPT, ['unit_cost' => $sold[0]['cost'], 'document' => self::CODE . 'PO-2', 'warehouse_id' => $store]);
            $this->purchase(3, $supplier, ShopPurchaseOrder::DRAFT, now()->subHours(5), null, array_map(fn (array $item) => [$item, 30, 0], array_values(array_filter($this->goods, fn (array $item) => $item['pieces'] < 10))));
        }
        if (ShopFeatures::on(ShopFeatures::STOCK)) {
            // One place is counted once at a time - an open stock-taking of the main warehouse stays alone.
            $this->stocktake('Kontrola skladu' . self::NAME, DB::table('shop_stocktakes')->where('status', ShopStocktake::OPEN)->whereNull('warehouse_id')->exists() ? ShopStocktake::CANCELED : ShopStocktake::OPEN, now()->subHours(3), array_slice($this->goods, 0, 12), null, false);
        }
    }

    /**
     * @description A movement of the stock at a moment.
     * @param Carbon $at Moment.
     * @param array<string, mixed> $item Item of $goods.
     * @param int $pieces Pieces.
     * @param string $reason Reason.
     * @param array<string, mixed> $details More of the movement; without a warehouse it is the main one.
     * @return void
     */
    private function move(Carbon $at, array $item, int $pieces, string $reason, array $details): void
    {
        $movement = Stock::change($item['product'], $item['variant'], $pieces, $reason, $details + ['warehouse_id' => null]);
        DB::table('shop_stock_movements')->where('id', $movement?->id)->update(['created_at' => $at->copy()->utc(), 'updated_at' => $at->copy()->utc()]);
    }

    /**
     * @description A purchase order.
     * @param int $number Number after the mark.
     * @param int $supplier Supplier.
     * @param string $status State.
     * @param Carbon $at Moment it was made.
     * @param Carbon|null $closed Moment everything came.
     * @param array<int, array{0: array<string, mixed>, 1: int, 2: int}> $lines Item, ordered and received pieces.
     * @param int|null $store Place the goods come to.
     * @return void
     */
    private function purchase(int $number, int $supplier, string $status, Carbon $at, ?Carbon $closed, array $lines, ?int $store = null): void
    {
        $id = $this->row('shop_purchase_orders', ['number' => self::CODE . "PO-{$number}", 'supplier_id' => $supplier, 'supplier_name' => 'Velkoobchod Vzor' . self::NAME, 'status' => $status, 'note' => 'Ukázková objednávka', 'warehouse_id' => $store,
            'expected_on' => $status === ShopPurchaseOrder::DRAFT ? null : $at->copy()->addDays(9)->toDateString(), 'ordered_at' => $status === ShopPurchaseOrder::DRAFT ? null : $at->copy()->utc(), 'closed_at' => $closed?->copy()->utc()], $at);
        foreach ($lines as [$item, $ordered, $received]) {
            $this->row('shop_purchase_order_items', ['purchase_order_id' => $id, 'product_id' => $item['product'], 'variant_id' => $item['variant'], 'product_name' => $item['name'], 'variant_name' => $item['variant_name'], 'sku' => $item['sku'], 'quantity' => $ordered, 'received' => $received, 'unit_cost' => $item['cost']], $at);
        }
    }

    /**
     * @description A stock-taking; the closed one found one piece less of its first item.
     * @param string $name Name.
     * @param string $status State.
     * @param Carbon $at Start.
     * @param array<int, array<string, mixed>> $items Items.
     * @param int|null $place Warehouse, null = the main one.
     * @param bool $counted Whether everything is counted; otherwise only the first four items are.
     * @return void
     */
    private function stocktake(string $name, string $status, Carbon $at, array $items, ?int $place, bool $counted): void
    {
        $id = $this->row('shop_stocktakes', ['name' => $name, 'status' => $status, 'note' => 'Ukázková inventura', 'warehouse_id' => $place, 'closed_at' => $status === ShopStocktake::OPEN ? null : $at->copy()->addHours(2)->utc()], $at);
        foreach ($items as $i => $item) {
            $have = (int) DB::table($item['variant'] ? 'shop_product_variants' : 'shop_products')->where('id', $item['variant'] ?? $item['product'])->value('stock_quantity');
            $outside = (int) DB::table('shop_warehouse_stock')->where(['product_id' => $item['product'], 'variant_id' => (int) $item['variant']])->when($place, fn ($query) => $query->where('warehouse_id', $place))->sum('pieces');
            $expected = $place ? $outside : $have - $outside;
            $done = $counted || $i < 4;
            $missing = $status === ShopStocktake::CLOSED && $i === 0 ? 1 : 0;
            $this->row('shop_stocktake_items', ['stocktake_id' => $id, 'product_id' => $item['product'], 'variant_id' => $item['variant'], 'product_name' => $item['name'], 'variant_name' => $item['variant_name'], 'sku' => $item['sku'],
                'expected' => $done ? $expected : null, 'counted' => $done ? $expected - $missing : null, 'counted_at' => $done ? $at->copy()->addMinutes(10 + $i)->utc() : null], $at);
            if ($missing) {
                $this->move($at->copy()->addHours(2), $item, -1, ShopStockMovement::INVENTORY, ['document' => $name, 'warehouse_id' => $place]);
            }
        }
    }

    /**
     * @description Coupons: a percentage for everything, a fixed amount from a minimum, one for a category, one that has ended.
     * @param array<string, int> $categories Categories.
     * @param Carbon $start Moment.
     * @return int The first one, the orders use it.
     */
    private function coupons(array $categories, Carbon $start): int
    {
        $first = $this->keep('shop_coupons', ['code' => 'DEMO10'], ['description' => 'Sleva 10 % na všechno', 'discount_type' => 'percent', 'discount_value' => 10, 'applies_to' => 'all', 'usage_count' => 0, 'is_active' => true], $start);
        $this->keep('shop_coupons', ['code' => 'DEMO5EUR'], ['description' => 'Sleva 5 € od 40 €', 'discount_type' => 'fixed', 'discount_value' => 5, 'min_order_amount' => 40, 'applies_to' => 'all', 'usage_count' => 0, 'max_usage' => 100, 'is_active' => true, 'currency_prices' => ['CZK' => ['discount_value' => 125, 'min_order_amount' => 1000]]], $start);
        $this->keep('shop_coupons', ['code' => 'DEMOTRICKA'], ['description' => 'Sleva 20 % na trička', 'discount_type' => 'percent', 'discount_value' => 20, 'applies_to' => 'categories', 'target_ids' => [(string) $categories['tricka']], 'usage_count' => 0, 'is_active' => true], $start);
        $this->keep('shop_coupons', ['code' => 'DEMOKONEC'], ['description' => 'Sleva, která už skončila', 'discount_type' => 'percent', 'discount_value' => 15, 'applies_to' => 'all', 'usage_count' => 0, 'valid_from' => $start->copy()->utc(), 'valid_until' => now()->subDays(3)->utc(), 'is_active' => true], $start);

        return $first;
    }

    /**
     * @description A courier and a pickup point besides the methods of the e-shop.
     * @param Carbon $start Moment.
     * @return array<string, int> courier, point, and store when the e-shop has the default pickup.
     */
    private function shipping(Carbon $start): array
    {
        $common = ['countries' => ['CZ', 'SK'], 'delivery_days_min' => 1, 'delivery_days_max' => 3, 'is_active' => true, 'max_weight' => 30, 'free_shipping_threshold' => 80];

        return array_filter([
            'courier' => $this->keep('shop_shipping_methods', ['code' => self::SLUG . 'kuryr'], $common + ['name' => 'Kurýr' . self::NAME, 'description' => 'Doručení na adresu.', 'shipping_type' => 'address', 'base_price' => 4.9, 'allows_cod' => true, 'cod_price' => 1.2, 'tracking_url' => 'https://example.com/tracking/{T}', 'sort_order' => 90,
                'currency_prices' => ['CZK' => ['base_price' => 119, 'cod_price' => 30, 'free_shipping_threshold' => 2000]], 'translations' => ['name' => ['en' => 'Courier' . self::NAME], 'description' => ['en' => 'Delivery to your address.']]], $start),
            'point' => $this->keep('shop_shipping_methods', ['code' => self::SLUG . 'vydejna'], $common + ['name' => 'Výdejní místo' . self::NAME, 'description' => 'Vyzvednutí na výdejním místě dopravce.', 'shipping_type' => 'pickup_point', 'requires_pickup_point' => true, 'base_price' => 2.9, 'allows_cod' => false, 'sort_order' => 91,
                'currency_prices' => ['CZK' => ['base_price' => 69, 'cod_price' => 30, 'free_shipping_threshold' => 2000]], 'translations' => ['name' => ['en' => 'Pickup point' . self::NAME], 'description' => ['en' => 'Pickup at a point of the carrier.']]], $start),
            'store' => (int) DB::table('shop_shipping_methods')->where('code', 'local_pickup')->whereNull('deleted_at')->value('id'),
        ]);
    }

    /** @description A made-up code of the range for internal use (starts with 2), with the right check digit. */
    private static function ean(int $product, int $variant): string
    {
        $digits = '2099' . str_pad((string) $product, 4, '0', STR_PAD_LEFT) . str_pad((string) $variant, 4, '0', STR_PAD_LEFT);
        $sum = 0;
        foreach (str_split($digits) as $place => $digit) {
            $sum += (int) $digit * ($place % 2 ? 3 : 1);
        }

        return $digits . (10 - $sum % 10) % 10;
    }
}
