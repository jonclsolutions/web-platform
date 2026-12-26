<?php

/**
 * @file ProductExtrasTest.php
 * @path tests/Apps/Shop/Feature/ProductExtrasTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Related goods, parameters and files of the products: saving, translations, what the customer gets, files that are refused, parts switched off, copy and deletion.
 * @dependencies ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductFile;
use App\Apps\Shop\Models\ShopProductParameter;
use App\Apps\Shop\Models\ShopSiteSetting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

class ProductExtrasTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /**
     * @description An e-shop with everything on.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        $this->shopLanguages();
        ShopSiteSetting::create(['is_shop_active' => true, 'switched_off' => []]);
        $this->signIn($this->userWith(['view-eshop', 'shop-products-view', 'shop-products-update', 'shop-products-create', 'shop-products-delete', 'shop-delete-permanently']));
    }

    /** @description Saves the window of a product. */
    private function send(ShopProduct $product, array $data): TestResponse
    {
        return $this->post("/api/shop/products/{$product->id}/extras", ['_method' => 'PUT'] + $data, ['Accept' => 'application/json']);
    }

    /** @description A real file, so that its type is read from the content. */
    private function file(string $name, string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'extra');
        file_put_contents($path, $content);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, $name, null, null, true);
    }

    /** @description Instructions of the goods. */
    private function pdf(string $name = 'navod.pdf'): UploadedFile
    {
        return $this->file($name, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
    }

    /**
     * @description Saving and what the customer sees.
     * @input Two related goods (one not on sale), a parameter with an English text, a file; then another order, a changed value and the file taken away.
     * @output The page of the goods has them in Czech and in English, only goods on sale; the rows keep their ids; the file is gone from the disk.
     */
    public function test_save_and_show(): void
    {
        [$mug, $cup, $hidden] = [$this->product(['name' => 'Hrnek']), $this->product(['name' => 'Podšálek']), $this->product(['name' => 'Skryté', 'is_active' => false])];
        $saved = $this->send($mug, [
            'related'    => [$hidden->id, $cup->id, $mug->id],
            'parameters' => [['name' => 'Objem', 'value' => '350 ml', 'translations' => ['name' => ['en' => 'Volume']]], ['name' => 'Barva', 'value' => '<b>modrá</b>']],
            'downloads'  => [['name' => 'Návod / péče', 'file' => $this->pdf(), 'translations' => ['name' => ['en' => 'Care']]]],
        ])->assertOk()->json('data');
        $this->assertSame([$hidden->id, $cup->id], array_column($saved['related'], 'id'));
        $path = ShopProductFile::first()->file_path;
        Storage::disk('local')->assertExists($path);

        $page = $this->getJson("/api/shop/public/products/{$mug->slug}?lang=en")->assertOk()->json('meta');
        $this->assertSame(['Podšálek'], array_column($page['related'], 'name'));
        $this->assertArrayHasKey('list_price', $page['related'][0]);
        $this->assertSame([['name' => 'Volume', 'value' => '350 ml'], ['name' => 'Barva', 'value' => '<b>modrá</b>']], $page['parameters']);
        $file = $saved['downloads'][0]['id'];
        $this->assertSame([['id' => $file, 'name' => 'Care', 'type' => 'pdf', 'size' => ShopProductFile::first()->size]], $page['downloads']);

        $answer = $this->get("/api/shop/public/products/{$mug->id}/files/{$file}")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('attachment; filename="Navod pece.pdf"', $answer->headers->get('Content-Disposition'));
        $this->get("/api/shop/public/products/{$cup->id}/files/{$file}")->assertNotFound();

        [$volume, $colour] = array_column($saved['parameters'], 'id');
        $this->send($mug, ['related' => [], 'parameters' => [['id' => $colour, 'name' => 'Barva', 'value' => 'zelená'], ['id' => $volume, 'name' => 'Objem', 'value' => '350 ml']]])
            ->assertOk()->assertJsonPath('data.parameters.0.id', $colour)->assertJsonPath('data.downloads', []);
        $this->assertSame(2, ShopProductParameter::count());
        Storage::disk('local')->assertMissing($path);
        $this->assertArrayNotHasKey('related', $this->getJson("/api/shop/public/products/{$mug->slug}")->assertOk()->json('meta') ?? []);
    }

    /**
     * @description What is refused.
     * @input A web page, a page renamed to a PDF, a PDF named as a page, a new row without a file, a file of other goods, an unknown product, a parameter without a value.
     * @output 422 and nothing is stored; a parameter id of other goods makes a new row and leaves theirs alone.
     */
    public function test_refused_input(): void
    {
        [$mug, $cup] = [$this->product(['name' => 'Hrnek']), $this->product(['name' => 'Podšálek'])];
        $this->send($cup, ['parameters' => [['name' => 'Barva', 'value' => 'bílá']], 'downloads' => [['name' => 'Návod', 'file' => $this->pdf()]]])->assertOk();
        $html = fn (string $name) => $this->file($name, '<!DOCTYPE html><html><script>alert(1)</script></html>');
        foreach ([$html('a.html'), $html('a.pdf'), $this->pdf('a.html')] as $file) {
            $this->send($mug, ['downloads' => [['name' => 'X', 'file' => $file]]])->assertStatus(422);
        }
        $this->send($mug, ['downloads' => [['name' => 'X']]])->assertStatus(422);
        $this->send($mug, ['downloads' => [['id' => ShopProductFile::first()->id, 'name' => 'X']]])->assertStatus(422);
        $this->send($mug, ['related' => [99999]])->assertStatus(422);
        $this->send($mug, ['parameters' => [['name' => 'Barva', 'value' => '']]])->assertStatus(422);
        $this->assertSame(1, ShopProductFile::count());

        $this->send($mug, ['parameters' => [['id' => ShopProductParameter::first()->id, 'name' => 'Barva', 'value' => 'černá']]])->assertOk();
        $this->assertSame('bílá', ShopProductParameter::first()->value);
        $this->signIn($this->userWith(['view-eshop', 'shop-products-view']));
        $this->send($mug, [])->assertForbidden();
    }

    /**
     * @description Each part by itself; what is off is neither shown nor touched.
     * @input A product with all three; the parameters and the files switched off; all three switched off.
     * @output The page has only the related goods, the file is not handed out, a save leaves the parameters; 404 of the window.
     */
    public function test_switched_off_parts(): void
    {
        [$mug, $cup] = [$this->product(['name' => 'Hrnek']), $this->product(['name' => 'Podšálek'])];
        $file = $this->send($mug, ['related' => [$cup->id], 'parameters' => [['name' => 'Barva', 'value' => 'bílá']], 'downloads' => [['name' => 'Návod', 'file' => $this->pdf()]]])->assertOk()->json('data.downloads.0.id');

        ShopSiteSetting::first()->update(['switched_off' => ['parameters', 'downloads']]);
        $this->assertSame(['related'], array_keys($this->getJson("/api/shop/public/products/{$mug->slug}")->assertOk()->json('meta')));
        $this->get("/api/shop/public/products/{$mug->id}/files/{$file}")->assertNotFound();
        $this->send($mug, ['related' => [], 'parameters' => [], 'downloads' => []])->assertOk();
        $this->assertSame([1, 1], [ShopProductParameter::count(), ShopProductFile::count()]);

        ShopSiteSetting::first()->update(['switched_off' => ['related', 'parameters', 'downloads']]);
        $this->getJson("/api/shop/products/{$mug->id}/extras")->assertNotFound();
    }

    /**
     * @description A copy, a deleted language and a product deleted for good.
     * @input A product with everything copied; English deleted; the original deleted for good.
     * @output The copy has the related goods and the parameters, not the file; the English text is gone; the file is gone from the disk.
     */
    public function test_copy_language_and_deletion(): void
    {
        [$mug, $cup] = [$this->product(['name' => 'Hrnek']), $this->product(['name' => 'Podšálek'])];
        $this->send($mug, ['related' => [$cup->id], 'parameters' => [['name' => 'Barva', 'value' => 'bílá', 'translations' => ['name' => ['en' => 'Colour']]]], 'downloads' => [['name' => 'Návod', 'file' => $this->pdf()]]])->assertOk();
        $copy = $this->postJson("/api/shop/products/{$mug->id}/copy")->assertCreated()->json('data.id');
        $extras = $this->getJson("/api/shop/products/{$copy}/extras")->assertOk()->json('data');
        $this->assertSame([[$cup->id], 'Colour', []], [array_column($extras['related'], 'id'), $extras['parameters'][0]['translations']['name']['en'], $extras['downloads']]);

        ShopProductParameter::forgetLanguage('en');
        $this->assertNull(ShopProductParameter::first()->translations);

        $path = ShopProductFile::first()->file_path;
        $this->permanently("/api/shop/products/{$mug->id}", ['force_delete' => true])->assertNoContent();
        $this->assertSame([0, 1], [ShopProductFile::count(), ShopProductParameter::count()]);
        Storage::disk('local')->assertMissing($path);
    }

    /**
     * @description Two people with the same window.
     * @input Both open it, the first saves, then the second.
     * @output 409 for the second and the first one's data stay; after opening again it is saved.
     */
    public function test_two_people_do_not_overwrite_each_other(): void
    {
        $mug = $this->product(['name' => 'Hrnek']);
        $open = fn () => $this->getJson("/api/shop/products/{$mug->id}/extras")->assertOk()->json('data.edit_version');
        $version = $open();
        $this->send($mug, ['edit_version' => $version, 'parameters' => [['name' => 'Barva', 'value' => 'bílá']]])->assertOk();
        $this->send($mug, ['edit_version' => $version, 'parameters' => []])->assertStatus(409)->assertJsonPath('error_code', 'SHOP_PRODUCT_CHANGED');
        $this->assertSame(1, ShopProductParameter::count());
        $this->send($mug, ['edit_version' => $open(), 'parameters' => []])->assertOk();
        $this->assertSame(0, ShopProductParameter::count());
    }
}
