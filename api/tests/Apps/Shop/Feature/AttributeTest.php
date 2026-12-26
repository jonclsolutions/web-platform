<?php

/**
 * @file AttributeTest.php
 * @path tests/Apps/Shop/Feature/AttributeTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the attributes of the variants: the list, the values of a product, the filter of the catalogue and the move of the typed texts.
 * @dependencies ShopSchema, ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopAttribute;
use App\Apps\Shop\Models\ShopAttributeValue;
use App\Apps\Shop\Models\ShopProductVariant;
use Illuminate\Support\Facades\DB;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/attributes, `attribute_value_ids` of a product and /api/shop/public/attributes.
 */
class AttributeTest extends TestCase
{
    use ShopFixtures;

    private const ALL = ['shop-products-view', 'shop-products-create', 'shop-products-update', 'shop-products-delete'];

    /**
     * @description Creates an attribute.
     * @param string $name Name.
     * @param array<int, string> $values Values.
     * @return array<int, int> Ids of the values.
     */
    private function attribute(string $name, array $values): array
    {
        $attribute = ShopAttribute::create(['name' => $name]);

        return array_map(fn (string $value) => $attribute->values()->create(['name' => $value])->id, $values);
    }

    /**
     * @description The list: values in their order, renamed, added, removed; names once whatever their case and accents; a used value stays.
     * @input Colour with three values; the same name in capitals; a value twice; reordered, one renamed, one new, one removed; the removed one used by a
     *   deleted variant; a foreign id; deleted; without the permissions.
     * @output 201; 422 ×2; the new order; 422 SHOP_ATTRIBUTE_USED ×2; a new value; 204 only without the variant; 403.
     */
    public function test_list(): void
    {
        $this->shopLanguages();
        $this->signIn($this->userWith(self::ALL));
        $body = ['name' => ' Barva ', 'translations' => ['name' => ['en' => 'Colour']], 'values' => [['name' => 'Černá', 'translations' => ['name' => ['en' => 'Black']]], ['name' => 'Bílá'], ['name' => 'Modrá']]];
        $data = $this->postJson('/api/shop/attributes', $body)->assertCreated()->assertJsonPath('data.name', 'Barva')->assertJsonPath('data.values.0.translations.name.en', 'Black')->json('data');
        [$black, $white, $blue] = array_column($data['values'], 'id');
        $this->postJson('/api/shop/attributes', ['name' => 'BÁRVA', 'values' => []])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $url = "/api/shop/attributes/{$data['id']}";
        $this->putJson($url, ['name' => 'Barva', 'values' => [['name' => 'Bílá'], ['name' => 'bila ']]])->assertStatus(422)->assertJsonValidationErrors(['values']);

        $foreign = $this->attribute('Velikost', ['M'])[0];
        $values = [['id' => $white, 'name' => 'Bílá'], ['id' => $black, 'name' => 'Černá matná'], ['id' => $foreign, 'name' => 'Zelená']];
        $variant = $this->variant($this->product(), ['attribute_value_2_id' => $blue]);
        $variant->delete();
        $this->putJson($url, ['name' => 'Barva', 'values' => $values])->assertStatus(422)->assertJsonPath('error_code', 'SHOP_ATTRIBUTE_USED');
        $this->deleteJson($url)->assertStatus(422);
        $variant->forceDelete();
        $saved = $this->putJson($url, ['name' => 'Barva', 'values' => $values])->assertOk()->json('data.values');
        $this->assertSame([['Bílá', $white], ['Černá matná', $black]], array_map(fn (array $value) => [$value['name'], $value['id']], array_slice($saved, 0, 2)));
        $this->assertSame(['Zelená', false, 'Velikost'], [$saved[2]['name'], $saved[2]['id'] === $foreign, ShopAttributeValue::find($foreign)->attribute->name]);
        $this->assertSame('Black', ShopAttributeValue::find($black)->textIn('name', 'en'));
        $this->assertSame([$data['id']], array_column($this->getJson('/api/shop/attributes?search=matná')->assertOk()->json('data'), 'id'));
        $this->getJson('/api/shop/attributes?no_pagination=true')->assertJsonCount(2, 'data');
        $this->assertShopLog('update', 'Updated attribute: Barva');
        $this->deleteJson($url)->assertNoContent();
        $this->assertSame(1, ShopAttributeValue::count());

        $this->signIn($this->userWith(['shop-products-view']));
        $this->postJson('/api/shop/attributes', $body)->assertForbidden();
        $this->putJson($url, $body)->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
    }

    /**
     * @description A variant has at most one value of an attribute; a form without the values keeps them, an empty list removes them.
     * @input A product with black M; two colours; an unknown value; four values; saved without the values; with an empty one.
     * @output options in their order with the names; 422 ×3; the same values; none.
     */
    public function test_values_of_a_variant(): void
    {
        $this->signIn($this->userWith(self::ALL));
        [$black, $white] = $this->attribute('Barva', ['Černá', 'Bílá']);
        [$m] = $this->attribute('Velikost', ['M']);
        $category = $this->category();
        $body = fn (array $variant) => ['name' => 'Tričko', 'sku' => 'T', 'category_id' => $category->id, 'category_ids' => [$category->id], 'is_active' => true, 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 10],
            'variants' => [$variant + ['variant_name' => 'Černá M', 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 10]]]];
        $data = $this->postJson('/api/shop/products', $body(['attribute_value_ids' => [$m, $black]]))->assertCreated()->json('data');
        $this->assertSame([['Velikost', 'M'], ['Barva', 'Černá']], array_map(fn (array $option) => [$option['attribute'], $option['value']], $data['variants'][0]['options']));

        $url = "/api/shop/products/{$data['id']}";
        $id = ['id' => $data['variants'][0]['id']];
        foreach ([[$black, $white], [999], [$black, $m, 1000, 1001]] as $wrong) {
            $this->putJson($url, $body($id + ['attribute_value_ids' => $wrong]))->assertStatus(422)->assertJsonValidationErrors(['variants.0.attribute_value_ids']);
        }
        $this->putJson($url, $body($id))->assertOk()->assertJsonCount(2, 'data.variants.0.options');
        $this->putJson($url, $body($id + ['attribute_value_ids' => '']))->assertOk()->assertJsonPath('data.variants.0.options', []);
    }

    /**
     * @description The filter of the catalogue: only values of goods on sale, one variant has to have all of the chosen attributes.
     * @input A shirt black M and white L, a jacket black L (switched off later), goods without variants; the values with a category; chosen black; black + L; both colours; nonsense.
     * @output Colour and Size with their values; the shirt and the jacket; only the jacket; both; nothing; an attribute with a single value left is not offered unless chosen.
     */
    public function test_catalogue_filter(): void
    {
        [$black, $white, $unused] = $this->attribute('Barva', ['Černá', 'Bílá', 'Fialová']);
        [$m, $l] = $this->attribute('Velikost', ['M', 'L']);
        $clothes = $this->category(['name' => 'Oblečení']);
        $shirt = $this->product(['name' => 'Tričko', 'category_id' => $clothes->id]);
        $this->variant($shirt, ['attribute_value_1_id' => $black, 'attribute_value_2_id' => $m]);
        $this->variant($shirt, ['attribute_value_1_id' => $l, 'attribute_value_2_id' => $white]);
        $jacket = $this->product(['name' => 'Bunda', 'category_id' => $clothes->id]);
        $this->variant($jacket, ['attribute_value_1_id' => $black, 'attribute_value_3_id' => $l]);
        $this->product(['name' => 'Kniha', 'category_id' => $this->category(['name' => 'Knihy'])->id]);

        $offer = fn (string $query = '') => array_map(fn (array $row) => [$row['name'], array_column($row['values'], 'id')], $this->getJson("/api/shop/public/attributes?{$query}")->assertOk()->json('data'));
        $this->assertSame([['Barva', [$black, $white]], ['Velikost', [$m, $l]]], $offer());
        $this->assertSame([], $offer('category=knihy'));
        $found = fn (string $values) => array_column($this->getJson("/api/shop/public/products?sort_by=name&sort_direction=asc&values={$values}")->assertOk()->json('data'), 'name');
        $this->assertSame(['Bunda', 'Tričko'], $found((string) $black));
        $this->assertSame(['Bunda'], $found("{$black},{$l}"));
        $this->assertSame(['Bunda', 'Tričko'], $found("{$black},{$white},{$l}"));
        $this->assertSame([], $found('99999'));
        $this->assertCount(3, $found('x'));

        $shirt->update(['is_active' => false]);
        $this->assertSame([], $offer());
        $this->assertSame([['Barva', [$black]]], $offer("values={$black}"));
    }

    /**
     * @description The typed texts become the list: one attribute whatever the case, accents and spaces, with the translations of the first variant.
     * @input Rolled back migration; "Barva" Černá (en), "barva " cerna, a half of a pair, a variant in the trash with "Velikost" L; migrated; rolled back again.
     * @output two attributes, one black; the variants linked, the name translation kept; the typed columns back.
     */
    public function test_migration(): void
    {
        $migration = require base_path('app/Apps/Shop/Database/Migrations/2026_12_27_000002_shop_attributes.php');
        $migration->down();
        $product = $this->product();
        $row = fn (array $texts) => DB::table('shop_product_variants')->insertGetId($texts + ['product_id' => $product->id, 'variant_name' => 'V', 'stock_quantity' => 1]);
        $first = $row(['attribute_1_name' => 'Barva', 'attribute_1_value' => 'Černá', 'translations' => json_encode(['variant_name' => ['en' => 'Black'], 'attribute_1_name' => ['en' => 'Colour'], 'attribute_1_value' => ['en' => 'Black']])]);
        $second = $row(['attribute_1_name' => 'Materiál', 'attribute_2_name' => 'barva ', 'attribute_2_value' => 'cerna', 'deleted_at' => null]);
        $third = $row(['attribute_1_name' => 'Velikost', 'attribute_1_value' => 'L', 'deleted_at' => now()]);
        $migration->up();

        $this->assertSame([['Barva', ['Černá']], ['Velikost', ['L']]], ShopAttribute::with('values')->orderBy('id')->get()->map(fn ($a) => [$a->name, $a->values->pluck('name')->all()])->all());
        $black = ShopAttributeValue::where('name', 'Černá')->sole();
        $this->assertSame(['Colour', 'Black'], [$black->attribute->textIn('name', 'en'), $black->textIn('name', 'en')]);
        $variants = ShopProductVariant::withTrashed()->get()->keyBy('id');
        $this->assertSame([$black->id, $black->id, 'L'], [$variants[$first]->attribute_value_1_id, $variants[$second]->attribute_value_1_id, $variants[$third]->options()[0]->name]);
        $this->assertSame(['variant_name' => ['en' => 'Black']], $variants[$first]->translations);

        $migration->down();
        $this->assertSame(['Barva', 'Černá'], array_values((array) DB::table('shop_product_variants')->where('id', $second)->first(['attribute_1_name', 'attribute_1_value'])));
        $migration->up();
    }
}
