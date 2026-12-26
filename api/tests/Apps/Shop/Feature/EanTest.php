<?php

/**
 * @file EanTest.php
 * @path tests/Apps/Shop/Feature/EanTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the EAN codes: the check digit, one code for one item, the search, the stock and a stock-taking.
 * @dependencies ShopSchema, ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Support\Ean;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description `ean` of products and variants.
 */
class EanTest extends TestCase
{
    use ShopFixtures;

    /**
     * @description Lengths and the check digit.
     * @input EAN-13, EAN-8, UPC-A, GTIN-14; a wrong last digit; 10 digits; letters; a typed code with spaces and a dash.
     * @output true ×4; false ×3; only the digits; null for spaces.
     */
    public function test_check_digit(): void
    {
        $this->assertSame([true, true, true, true, false, false, false], array_map(Ean::isValid(...), ['4006381333931', '96385074', '036000291452', '10614141000415', '4006381333930', '4006381333', '40063813339AB']));
        $this->assertSame(['4006381333931', null], [Ean::normalize(' 4006381-333931 '), Ean::normalize('  ')]);
    }

    /**
     * @description One code = one item: refused at other goods and twice in the form; goods in the trash do not block it.
     * @input A product with a variant with codes; the same codes at another product, twice in the form, a wrong digit; the first product in the trash;
     *   saved again without the field and with an empty one.
     * @output stored without spaces; 422 ×4; then accepted; kept; removed.
     */
    public function test_one_code_for_one_item(): void
    {
        $this->signIn($this->userWith(['shop-products-view', 'shop-products-create', 'shop-products-update']));
        $category = $this->category();
        $body = fn (string $sku, array $more = [], array $variants = []) => $more + ['name' => $sku, 'sku' => $sku, 'category_id' => $category->id, 'category_ids' => [$category->id], 'is_active' => true, 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 10]]
            + ($variants ? ['variants' => array_map(fn (array $variant) => $variant + ['variant_name' => 'V', 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 10]], $variants)] : []);
        $data = $this->postJson('/api/shop/products', $body('A', ['ean' => '4006381 333931'], [['ean' => '96385074']]))->assertCreated()->assertJsonPath('data.ean', '4006381333931')->assertJsonPath('data.variants.0.ean', '96385074')->json('data');

        $this->postJson('/api/shop/products', $body('B', ['ean' => '96385074']))->assertStatus(422)->assertJsonValidationErrors(['ean']);
        $this->postJson('/api/shop/products', $body('B', ['ean' => '4006381333930']))->assertStatus(422)->assertJsonValidationErrors(['ean']);
        $this->postJson('/api/shop/products', $body('B', [], [['ean' => '4006381333931']]))->assertStatus(422)->assertJsonValidationErrors(['variants.0.ean']);
        $this->postJson('/api/shop/products', $body('B', [], [['ean' => '036000291452'], ['ean' => '0360 0029 1452']]))->assertStatus(422)->assertJsonValidationErrors(['variants.0.ean', 'variants.1.ean']);

        $variant = ['id' => $data['variants'][0]['id']];
        $this->putJson("/api/shop/products/{$data['id']}", $body('A', [], [$variant]))->assertOk()->assertJsonPath('data.ean', '4006381333931')->assertJsonPath('data.variants.0.ean', '96385074');
        $this->putJson("/api/shop/products/{$data['id']}", $body('A', ['ean' => ''], [$variant + ['ean' => '']]))->assertOk()->assertJsonPath('data.ean', null)->assertJsonPath('data.variants.0.ean', null);
        $this->putJson("/api/shop/products/{$data['id']}", $body('A', ['ean' => '4006381333931'], [$variant + ['ean' => '96385074']]))->assertOk();
        ShopProduct::find($data['id'])->delete();
        $this->postJson('/api/shop/products', $body('B', ['ean' => '4006381333931']))->assertCreated();
        $this->postJson('/api/shop/products', $body('C', ['ean' => '96385074']))->assertCreated();
    }

    /**
     * @description The goods are found by the code of the package in the administration, the shop and the stock; a stock-taking knows the codes.
     * @input A lamp and a shirt with a variant, both with codes; the search by them; the stock; a stock-taking.
     * @output the lamp, the shirt ×2 (also by the code of the variant); in the stock only the code of the variant; the codes of the items.
     */
    public function test_search_and_stock(): void
    {
        $this->signIn($this->userWith(['shop-products-view', 'shop-stock-view', 'shop-stock-update']));
        $category = $this->category();
        $lamp = $this->product(['name' => 'Lamp', 'ean' => '4006381333931', 'category_id' => $category->id]);
        $shirt = $this->product(['name' => 'Shirt', 'ean' => '10614141000415', 'category_id' => $category->id]);
        $this->variant($shirt, ['ean' => '96385074', 'sku_variant' => 'SH-M']);
        foreach (['/api/shop/products', '/api/shop/public/products'] as $url) {
            $found = fn (string $code) => array_column($this->getJson("{$url}?search={$code}")->assertOk()->json('data'), 'id');
            $this->assertSame([[$lamp->id], [$shirt->id], [$shirt->id]], array_map($found, ['4006381333931', '96385074', 'SH-M']));
        }
        $this->getJson("/api/shop/public/products/{$lamp->id}")->assertJsonPath('data.ean', '4006381333931');
        $this->assertSame(['96385074'], array_column($this->getJson('/api/shop/stock?search=96385074')->json('data'), 'ean'));
        $id = $this->postJson('/api/shop/stocktakes', ['name' => 'Year end'])->assertCreated()->json('data.id');
        $this->assertSame(['4006381333931', '96385074'], array_column($this->getJson("/api/shop/stocktakes/{$id}")->json('data.items'), 'ean'));
    }
}
