<?php

/**
 * @file ProductCareTest.php
 * @path tests/Apps/Shop/Feature/ProductCareTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the care of the products: two forms at once, photos without hidden data, addresses from before, a copy of
 *   a product and a category whose goods are only in the trash.
 * @dependencies ShopSchema, ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopCategory;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductImage;
use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Support\Stock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/products (update, copy, public detail), shop:convert-images, /api/shop/categories/{id}.
 */
class ProductCareTest extends TestCase
{
    use ShopFixtures;

    /** @description A person who takes care of the goods; files in a stand-in. */
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->signIn($this->userWith(['shop-products-view', 'shop-products-create', 'shop-products-update', 'shop-products-delete', 'shop-categories-view', 'shop-categories-delete']));
    }

    /**
     * @description A JPEG photo 2000 × 1000 with a hidden text in its EXIF part.
     * @return string Raw file.
     */
    private function photo(): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(2000, 1000), null, 60);
        $jpeg = (string) ob_get_clean();
        $exif = "Exif\0\0GPS-SECRET-PLACE";

        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
    }

    /** @description Body of an edit. */
    private function body(array $more = []): array
    {
        return $more + ['name' => 'Mug', 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 121]];
    }

    /**
     * @description A form opened before a change of another person is refused, whatever part of the product changed; a sale in between is no change.
     * @input The version of the detail; pieces sold; saved; saved again with the old version; a variant, a price and an image changed meanwhile; a form without the version.
     * @output 200; 409 SHOP_PRODUCT_CHANGED and nothing stored; another version each time; 200.
     */
    public function test_two_forms_at_once(): void
    {
        $product = $this->product(['name' => 'Mug', 'stock_quantity' => 9]);
        $url = "/api/shop/products/{$product->id}";
        $version = $this->getJson($url)->assertOk()->json('data.edit_version');
        Stock::change($product->id, null, -2, ShopStockMovement::ORDER);

        $this->putJson($url, $this->body(['edit_version' => $version, 'short_description' => 'New']))->assertOk();
        $this->putJson($url, $this->body(['edit_version' => $version, 'short_description' => 'Old']))->assertStatus(409)->assertJsonPath('error_code', 'SHOP_PRODUCT_CHANGED');
        $this->assertSame('New', $product->fresh()->short_description);

        $seen = [$product->editVersion()];
        $variant = $this->variant($product, [], ['price_eur_with_vat' => 60.5]);
        $seen[] = $product->editVersion();
        $variant->prices()->update(['price_eur_with_vat' => 5]);
        $seen[] = $product->editVersion();
        $this->image($product);
        $seen[] = $product->editVersion();
        $product->syncCategories([$this->category(['slug' => 'other'])->id], null);
        $seen[] = $product->editVersion();
        $this->assertCount(5, array_unique($seen));
        $this->putJson($url, $this->body())->assertOk();
    }

    /**
     * @description PRIVACY: a stored photo has a sensible size and none of its hidden data; the older ones are converted by the command.
     * @input A new photo with a place in its EXIF; an older file, a missing one and a broken one; the command twice.
     * @output WebP 1600 × 800 without the text; converted 1, failed 2, the old file gone, the author untouched; the second run converts nothing.
     */
    public function test_photos_without_hidden_data(): void
    {
        $product = $this->product();
        $this->post("/api/shop/products/{$product->id}", $this->body(['_method' => 'PUT', 'images' => [['file' => UploadedFile::fake()->createWithContent('a.jpg', $this->photo())]]]), ['Accept' => 'application/json'])->assertOk();
        $disk = Storage::disk('public');
        $stored = $disk->get('products/' . ShopProductImage::value('image_path'));
        $this->assertStringNotContainsString('GPS-SECRET', $stored);
        $this->assertSame([1600, 800, 'image/webp'], [getimagesizefromstring($stored)[0], getimagesizefromstring($stored)[1], getimagesizefromstring($stored)['mime']]);

        $old = $this->image($product, 'old.jpg');
        $this->image($product, 'broken.jpg');
        $this->image($product, 'missing.jpg');
        $disk->put('products/old.jpg', $this->photo());
        $disk->put('products/broken.jpg', 'x');
        $disk->delete('products/missing.jpg');
        $before = $old->fresh()->updated_at;
        $this->artisan('shop:convert-images')->expectsOutput('Converted: 1, left as they are: 2.')->assertSuccessful();
        $new = $old->fresh();
        $this->assertStringStartsWith('p-', $new->image_path);
        $this->assertEquals($before, $new->updated_at);
        $this->assertStringNotContainsString('GPS-SECRET', $disk->get("products/{$new->image_path}"));
        $disk->assertMissing('products/old.jpg');
        $this->artisan('shop:convert-images')->expectsOutput('Converted: 0, left as they are: 2.')->assertSuccessful();
    }

    /**
     * @description A link to the address a product had before finds it; an address in use belongs to its present owner.
     * @input Address a → b → c; another product takes a; the first one gets b back; the product off sale.
     * @output a and b answer with c; a shows the other product; b is its own again; 404.
     */
    public function test_addresses_from_before(): void
    {
        $product = $this->product(['slug' => 'a', 'name' => 'First']);
        $product->update(['slug' => 'b']);
        $product->update(['slug' => 'c']);
        $slug = fn (string $address) => $this->getJson("/api/shop/public/products/{$address}")->assertOk()->json('data.slug');
        $this->assertSame(['c', 'c', 'c'], [$slug('a'), $slug('b'), $slug('c')]);

        $this->product(['slug' => 'a', 'name' => 'Second', 'sku' => 'S2']);
        $this->assertSame('a', $slug('a'));
        $product->update(['slug' => 'b']);
        $this->assertSame(['b', 'b'], [$slug('b'), $slug('c')]);
        $product->update(['is_active' => false]);
        $this->getJson('/api/shop/public/products/c')->assertNotFound();
        $migration = require base_path('app/Apps/Shop/Database/Migrations/2026_12_28_000002_shop_product_old_addresses.php');
        $migration->up();
        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('shop_product_old_slugs'));
    }

    /**
     * @description A copy has everything that is typed and nothing that belongs to one item only.
     * @input A product on sale with a code, pieces, a category, a variant with its price, images of both, one of them missing; without the permission.
     * @output Off, no pieces, no codes, no sale; SKU with a number; own files; the original untouched; a second copy with the next number; 403.
     */
    public function test_copy_of_a_product(): void
    {
        $category = $this->category();
        $product = $this->product(['name' => 'Mug', 'sku' => 'MUG', 'ean' => '4006381333931', 'stock_quantity' => 5, 'short_description' => 'Nice', 'category_id' => $category->id], ['sale_price_eur' => 90]);
        $product->syncCategories([$category->id], $category->id);
        $variant = $this->variant($product, ['sku_variant' => 'MUG-R', 'stock_quantity' => 5], ['price_eur_with_vat' => 60.5]);
        $this->image($product, 'one.webp', ['is_primary' => true]);
        $this->image($product, 'two.webp', ['variant_id' => $variant->id]);
        $this->image($product, 'missing.webp');
        Storage::disk('public')->delete('products/missing.webp');

        $data = $this->postJson("/api/shop/products/{$product->id}/copy")->assertCreated()->assertJsonPath('data.name', 'Mug (2)')->assertJsonPath('data.sku', 'MUG-2')->assertJsonPath('data.ean', null)
            ->assertJsonPath('data.is_active', false)->assertJsonPath('data.stock_quantity', 0)->assertJsonPath('data.short_description', 'Nice')->assertJsonPath('data.category_id', $category->id)
            ->assertJsonPath('data.prices.sale_price_eur', null)->assertJsonPath('data.variants.0.sku_variant', 'MUG-R-2')->assertJsonPath('data.variants.0.stock_quantity', 0)
            ->assertJsonCount(2, 'data.images')->json('data');
        $this->assertEquals([121, 60.5], [$data['prices']['price_eur_with_vat'], $data['variants'][0]['prices']['price_eur_with_vat']]);
        $this->assertSame([5, 2], [$product->fresh()->stock_quantity, ShopProductImage::where('product_id', $data['id'])->pluck('image_path')->filter(fn ($file) => Storage::disk('public')->exists("products/{$file}"))->count()]);
        $this->assertNotSame($product->slug, $data['slug']);
        $this->postJson("/api/shop/products/{$product->id}/copy")->assertCreated()->assertJsonPath('data.sku', 'MUG-3');
        $this->postJson('/api/shop/products/999/copy')->assertNotFound();
        $this->signIn($this->userWith(['shop-products-view', 'shop-products-update']));
        $this->postJson("/api/shop/products/{$product->id}/copy")->assertForbidden();
    }

    /**
     * @description A category whose goods are only in the trash is deleted after a confirmation: restored goods would have none.
     * @input Without and with the confirmation.
     * @output 409 with the number; 204.
     */
    public function test_category_with_goods_in_the_trash(): void
    {
        $category = $this->category();
        $product = $this->product(['category_id' => $category->id]);
        $product->syncCategories([$category->id], $category->id);
        $product->delete();

        $this->deleteJson("/api/shop/categories/{$category->id}")->assertStatus(409)->assertJsonPath('error_code', 'SHOP_CATEGORY_TRASH')->assertJsonPath('goods', 1);
        $this->deleteJson("/api/shop/categories/{$category->id}", ['confirmed' => true])->assertNoContent();
        $this->assertSame([0, 1], [ShopCategory::count(), ShopProduct::withTrashed()->count()]);
    }
}
