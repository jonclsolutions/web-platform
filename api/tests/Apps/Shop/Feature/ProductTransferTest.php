<?php

/**
 * @file ProductTransferTest.php
 * @path tests/Apps/Shop/Feature/ProductTransferTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Goods in a table: what goes out comes back without a change, changes and new products, pieces sold meanwhile, wrong rows, files of Excel, permissions.
 * @dependencies ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopManufacturer;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Support\ShopFeatures;
use App\Apps\Shop\Support\Stock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

class ProductTransferTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /** @var string */
    private const URL = '/api/shop/products';

    /** @var string[] */
    private const RIGHTS = ['view-eshop', 'shop-products-view', 'shop-products-update', 'shop-products-create', 'shop-costs-view'];

    /**
     * @description An e-shop in EUR and CZK with everything on.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        ShopSiteSetting::create(['is_shop_active' => true, 'switched_off' => [], 'currencies' => ['EUR', 'CZK']]);
        $this->signIn($this->userWith(self::RIGHTS));
    }

    /** @description Checks a table. */
    private function check(string $csv): TestResponse
    {
        return $this->post(self::URL . '/import', ['file' => UploadedFile::fake()->createWithContent('zbozi.csv', $csv)], ['Accept' => 'application/json']);
    }

    /** @description Checks and does a table. @return array<string, int> */
    private function import(string $csv): array
    {
        $token = $this->check($csv)->assertOk()->json('data.import_token');

        return $this->postJson(self::URL . '/import/commit', ['import_token' => $token])->assertOk()->json('data');
    }

    /**
     * @description The whole catalogue goes out; the same file changes nothing.
     * @input A product in a subcategory with a formula in its name and a long code; one with a variant; one in the trash.
     * @output Three rows with prices, pieces and codes safe for Excel; the check finds no change; nothing left to do.
     */
    public function test_export_and_back(): void
    {
        $shirts = $this->category(['name' => 'Trička', 'parent_id' => $this->category(['name' => 'Oblečení'])->id]);
        $this->product(['name' => '=Hrnek', 'sku' => '0012', 'ean' => '4006381333931', 'category_id' => $shirts->id, 'weight' => 0.35, 'stock_quantity' => 7, 'description' => "První řádek\nDruhý; s \"uvozovkou\""], ['currency_prices' => ['CZK' => 2990.5]]);
        $this->variant($this->product(['name' => 'Tričko', 'sku' => 'T-1']), ['variant_name' => 'M', 'sku_variant' => 'T-1-M', 'stock_quantity' => 4]);
        $this->product(['name' => 'Smazané'])->delete();

        $answer = $this->get(self::URL . '/export?lang=cz')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $csv = $answer->getContent();
        $this->assertStringContainsString('"ID produktu";"ID varianty";Název;Varianta;SKU;EAN;Kategorie', $csv);
        $this->assertStringContainsString("'=Hrnek", $csv);
        $this->assertStringContainsString('"=""0012""";"=""4006381333931"""', $csv);
        $this->assertStringContainsString('Oblečení > Trička', $csv);
        $this->assertStringContainsString('121;2990,5;21;60;7;7;', $csv);
        $this->assertStringNotContainsString('Smazané', $csv);

        $this->check($csv)->assertOk()->assertJsonPath('data.counts', ['same' => 3, 'create' => 0, 'update' => 0, 'error' => 0])->assertJsonPath('data.ignored', []);
        $this->check($this->get(self::URL . '/export?lang=en')->getContent())->assertOk()->assertJsonPath('data.counts.same', 3);
        $this->getJson(self::URL . '/export?lang=xx')->assertStatus(422);
        $this->assertShopLog('export', 'Exported the products');
    }

    /**
     * @description Changes of the present goods and a new product; what is not in the table stays.
     * @input Prices, category, SKU of a variant, the maker; a new product with pieces; an empty cell.
     * @output The check lists them before and after and changes nothing; then they are stored with the price without VAT, the history of prices and the opening stock.
     */
    public function test_changes_and_new_goods(): void
    {
        $maker = ShopManufacturer::create(['name' => 'Alfa', 'address' => 'Dlouhá 1, Praha', 'contact' => 'info@alfa.cz']);
        [$old, $new, $extra] = [$this->category(['name' => 'Staré']), $this->category(['name' => 'Nové']), $this->category(['name' => 'Akce'])];
        $mug = $this->product(['name' => 'Hrnek', 'sku' => 'H-1', 'category_id' => $old->id, 'short_description' => 'Zůstane'], ['currency_prices' => ['CZK' => 3000]]);
        $mug->categories()->attach($extra->id, ['is_primary' => 0, 'sort_order' => 1]);
        $variant = $this->variant($shirt = $this->product(['name' => 'Tričko', 'sku' => 'T-1']), ['variant_name' => 'M', 'sku_variant' => 'T-1-M', 'stock_quantity' => 4]);
        $csv = "SKU;Název;Cena EUR;Cena CZK;DPH %;Kategorie;Výrobce;Kusy;V prodeji;Krátký popis;Moje poznámka\n"
            . "H-1;Hrnek velký;24,20;;21;nové;Alfa;;ano;;x\nT-1-M;;130;;;;;9;;;\nN-1;Miska;12,10;299;21;Nové;;6;ano;Hluboká;\n";
        $check = $this->check($csv)->assertOk()->assertJsonPath('data.counts', ['update' => 2, 'create' => 1, 'same' => 0, 'error' => 0])->assertJsonPath('data.ignored', ['Moje poznámka']);
        $this->assertContains(['field' => 'price_EUR', 'from' => 121, 'to' => 24.2], $check->json('data.changed.0.changes'));
        $this->assertSame('Tričko – M', $check->json('data.changed.1.name'));
        $this->assertSame([2, 'Hrnek'], [ShopProduct::count(), $mug->fresh()->name]);

        $token = $check->json('data.import_token');
        $this->postJson(self::URL . '/import/commit', ['import_token' => $token])->assertOk()->assertJson(['data' => ['created' => 1, 'updated' => 2, 'skipped' => 0]]);
        $mug->refresh();
        $this->assertSame(['Hrnek velký', $new->id, $maker->id, 'Zůstane'], [$mug->name, $mug->category_id, $mug->manufacturer_id, $mug->short_description]);
        $this->assertEqualsCanonicalizing([$new->id, $extra->id], $mug->categories->modelKeys());
        $this->assertEquals([24.2, 20, 3000, 60], [$mug->prices->price_eur_with_vat, $mug->prices->price_eur_without_vat, $mug->prices->currency_prices['CZK'], $mug->prices->cost_price_eur]);
        $this->assertEquals([130, 9, 9], [$variant->fresh()->prices->price_eur_with_vat, $variant->fresh()->stock_quantity, $shirt->fresh()->stock_quantity]);
        $bowl = ShopProduct::where('sku', 'N-1')->first();
        $this->assertEquals(['miska', true, 6, 299, 10], [$bowl->slug, $bowl->is_active, $bowl->stock_quantity, $bowl->prices->currency_prices['CZK'], $bowl->prices->price_eur_without_vat]);
        $this->assertSame(ShopStockMovement::OPENING, ShopStockMovement::where('product_id', $bowl->id)->value('reason'));
        $this->assertDatabaseHas('shop_stock_movements', ['variant_id' => $variant->id, 'pieces' => 5, 'reason' => 'correction', 'document' => 'zbozi.csv']);
        $this->assertShopLog('import', '1 created, 2 changed, 0 skipped');
        // The token works once.
        $this->postJson(self::URL . '/import/commit', ['import_token' => $token])->assertNotFound();
    }

    /**
     * @description Pieces sold between the export and the import stay sold: only the written difference counts.
     * @input Exported with 10, the person writes 15, 3 sold meanwhile; then a table that takes more than there is.
     * @output 12; refused as short.
     */
    public function test_pieces_sold_meanwhile(): void
    {
        $mug = $this->product(['sku' => 'H-1', 'stock_quantity' => 10]);
        $token = $this->check("SKU;Kusy;Kusy při exportu\nH-1;15;10\n")->json('data.import_token');
        Stock::change($mug->id, null, -3, ShopStockMovement::ORDER);
        $this->postJson(self::URL . '/import/commit', ['import_token' => $token])->assertOk();
        $this->assertSame(12, $mug->fresh()->stock_quantity);
        $this->check("SKU;Kusy;Kusy při exportu\nH-1;0;20\n")->assertJsonPath('data.wrong.0.problems', [['field' => 'stock', 'code' => 'short']]);
    }

    /**
     * @description Wrong rows are named and skipped, the others go on.
     * @input Every kind of a mistake, one good row.
     * @output The code of each; one change done, the rest skipped.
     */
    public function test_wrong_rows(): void
    {
        $sale = $this->product(['name' => 'Akce', 'sku' => 'A-1'], ['sale_price_eur' => 100]);
        $this->variant($this->product(['name' => 'Tričko', 'sku' => 'T-1']), ['variant_name' => 'M', 'sku_variant' => 'T-1-M']);
        $this->product(['name' => 'Kód', 'sku' => 'K-1', 'ean' => '4006381333931']);
        $draft = $this->product(['name' => 'Bez kategorie', 'sku' => 'B-1', 'category_id' => null, 'is_active' => false]);
        $good = $this->product(['name' => 'Dobrý', 'sku' => 'D-1']);
        $rows = [
            ['A-1;;90;;;;;;', ['price_EUR' => 'below_sale']], ['T-1;;;;;;5;;', ['stock' => 'at_variants']], ['B-1;;;;;;;ano;', ['active' => 'no_category']], ['D-1;;;;;Neznámá;;;', ['category' => 'unknown']],
            ['X-1;;;;;;;;', ['name' => 'needed', 'price_EUR' => 'needed', 'vat_rate' => 'needed']], ['X-2;Nový;-5;21;;;;;', ['price_EUR' => 'value']], ['X-3;Nový;10;21;4006381333931;;;;', ['ean' => 'taken']],
            ['X-4;Nový;10;21;8,59E+12;;;;', ['ean' => 'value']], ['X-5;Nový;10;21;;;;možná;', ['active' => 'value']], ['X-6;Nový;10;21;;;;;L', ['variant' => 'new_variant']], [str_repeat('x', 51) . ';Nový;10;21;;;;;', ['sku' => 'long']],
            ['D-1;Dobrý lepší;;;;;;;', null], ['D-1;Podruhé;;;;;;;', ['name' => 'twice']],
        ];
        $csv = "SKU;Název;Cena EUR;DPH %;EAN;Kategorie;Kusy;V prodeji;Varianta\n" . implode("\n", array_column($rows, 0));
        // The first row of D-1 is wrong, so the second one is not its repetition of a change - but the goods were already there.
        $wrong = collect($this->check($csv)->assertOk()->json('data.wrong'))->mapWithKeys(fn (array $row) => [$row['row'] => collect($row['problems'])->pluck('code', 'field')->all()]);
        foreach ($rows as $i => [, $problems]) {
            if ($problems !== null && $i !== 12) {
                $this->assertEquals($problems, $wrong[$i + 2] ?? null, $rows[$i][0]);
            }
        }
        $this->assertSame('twice', $wrong[13]['name'] ?? null);

        $done = $this->import("SKU;Název;Kategorie\nD-1;Dobrý lepší;\nA-1;;Neznámá\n");
        $this->assertSame(['created' => 0, 'updated' => 1, 'skipped' => 1], $done);
        $this->assertSame(['Dobrý lepší', 121.0, false], [$good->fresh()->name, $sale->fresh()->prices->price_eur_with_vat, $draft->fresh()->is_active]);
    }

    /**
     * @description Files as people save them: the Windows encoding, commas or tabs; what is no table is refused.
     * @input Windows-1250 with semicolons; commas; an XLSX; unknown headings; a heading only.
     * @output Read right ×2; 422 with the reason.
     */
    public function test_files_of_excel(): void
    {
        $mug = $this->product(['sku' => 'H-1']);
        $this->import((string) iconv('UTF-8', 'WINDOWS-1250', "SKU;Název\r\nH-1;Žluťoučký kůň\r\n"));
        $this->assertSame('Žluťoučký kůň', $mug->fresh()->name);
        $this->import("sku,NAME,Price EUR\nH-1,\"Mug, big\",\"1 200.50\"\n");
        $this->assertEquals(['Mug, big', 1200.5], [$mug->fresh()->name, $mug->fresh()->prices->price_eur_with_vat]);
        foreach (["PK\x03\x04 xlsx" => 'SHOP_IMPORT_FILE', "Něco;Jiného\n1;2\n" => 'SHOP_IMPORT_COLUMNS', "SKU;Název\n" => 'SHOP_IMPORT_FILE'] as $content => $code) {
            $this->check($content)->assertStatus(422)->assertJson(['error_code' => $code]);
        }
        $this->postJson(self::URL . '/import', [])->assertStatus(422);
    }

    /**
     * @description Rights: purchase prices only for who sees them, new goods only for who may create them; a switched-off part has no endpoints and starts switched off.
     * @input An account without the costs and creating; view only; the part off; no choice made.
     * @output No column, the heading ignored, a new product refused; 403; 404 ×3; off.
     */
    public function test_rights_and_the_switch(): void
    {
        $mug = $this->product(['sku' => 'H-1']);
        $this->signIn($this->userWith(['view-eshop', 'shop-products-view', 'shop-products-update']));
        $this->assertStringNotContainsString('Nákupní cena', $this->get(self::URL . '/export')->getContent());
        $this->check("SKU;Název;Cena EUR;DPH %;Nákupní cena EUR\nH-1;Hrnek;;;1\nN-1;Nový;10;21;1\n")->assertOk()
            ->assertJsonPath('data.ignored', ['Nákupní cena EUR'])->assertJsonPath('data.wrong.0.problems', [['field' => 'name', 'code' => 'forbidden']]);
        $this->assertEquals(60, $mug->fresh()->prices->cost_price_eur);

        $this->signIn($this->userWith(['view-eshop', 'shop-products-view']));
        $this->check("SKU;Název\nH-1;X\n")->assertForbidden();
        ShopSiteSetting::first()->update(['switched_off' => ['transfers']]);
        $this->signIn($this->userWith(self::RIGHTS));
        $this->getJson(self::URL . '/export')->assertNotFound();
        $this->check("SKU;Název\nH-1;X\n")->assertNotFound();
        $this->postJson(self::URL . '/import/commit', ['import_token' => 1])->assertNotFound();
        ShopSiteSetting::query()->delete();
        $this->assertFalse(ShopFeatures::on(ShopFeatures::TRANSFERS));
    }

    /**
     * @description A large catalogue is checked and changed in a reasonable number of queries.
     * @input 60 products with the same table; then all of them with a new price.
     * @output The check does not ask for every product again; all changed.
     */
    public function test_large_table(): void
    {
        $category = $this->category();
        $csv = "SKU;Cena EUR\n";
        for ($i = 1; $i <= 60; $i++) {
            $this->product(['name' => "Zboží {$i}", 'sku' => "Z-{$i}", 'category_id' => $category->id]);
            $csv .= "Z-{$i};50\n";
        }
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $this->check($csv)->assertOk()->assertJsonPath('data.counts.update', 60);
        $this->assertLessThan(40, count(\Illuminate\Support\Facades\DB::getQueryLog()));
        \Illuminate\Support\Facades\DB::disableQueryLog();
        $this->assertSame(60, $this->import($csv)['updated']);
    }

    /**
     * @description A seller without VAT has no rate in the table; a description is as long as the database takes.
     * @input The export and new goods without a rate; a Czech description of 40 000 letters (80 000 bytes).
     * @output No column with VAT; created with the usual rate of the form; "long".
     */
    public function test_seller_without_vat_and_a_long_text(): void
    {
        ShopSiteSetting::first()->update(['is_vat_payer' => false]);
        $this->assertStringNotContainsString('DPH', $this->get(self::URL . '/export')->getContent());
        $this->assertSame(['created' => 1, 'updated' => 0, 'skipped' => 0], $this->import("SKU;Název;Cena EUR\nN-1;Nový;10\n"));
        $this->assertEquals([21, 10], [ShopProduct::first()->prices->vat_rate, ShopProduct::first()->prices->price_eur_with_vat]);
        $this->check("SKU;Popis\nN-1;" . str_repeat('ž', 40000) . "\n")->assertOk()->assertJsonPath('data.wrong.0.problems', [['field' => 'description', 'code' => 'long']]);
    }
}
