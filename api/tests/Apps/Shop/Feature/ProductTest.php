<?php

/**
 * @file ProductTest.php
 * @path api/tests/Apps/Shop/Feature/ProductTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the product administration (ShopProductController): list
 *   with filters, create with categories / prices / images / variants, edit (stock, images,
 *   variants - only of the edited product), quick category change, delete / restore / trash.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures; Storage fake (public disk).
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductImage;
use App\Apps\Shop\Models\ShopProductPrice;
use App\Apps\Shop\Models\ShopProductVariant;
use Illuminate\Support\Facades\Storage;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/products.
 */
class ProductTest extends TestCase
{
    use ShopFixtures;

    /** @var string[] All product permissions. */
    private const ALL = ['shop-products-view', 'shop-products-create', 'shop-products-update', 'shop-products-delete', 'shop-delete-permanently'];

    /**
     * @description Fake product image disk.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    /**
     * @description A valid product form body (price 100 + 21 %).
     * @param array<string, mixed> $overrides Field overrides.
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge(['name' => 'Desk Lamp', 'prices' => ['vat_rate' => 21, 'price_eur_without_vat' => 100, 'price_eur_with_vat' => 121, 'cost_price_eur' => 60]], $overrides);
    }

    /**
     * @description List: permission, newest first, search, category (any assigned), supplier,
     *   flags, low stock, price range, trash, pagination, export; purchase price for the admin.
     * @input A (Lamp, cat X, supplier S, featured, 2 pcs, 121 EUR, yesterday), B (Chair, cat Y + X,
     *        inactive, 50 pcs, 242 EUR), C trashed.
     * @output Each filter returns the expected product; prices.cost_price_eur present.
     */
    public function test_index(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/shop/products')->assertStatus(403);

        $this->signIn($this->userWith(['shop-products-view', 'shop-costs-view']));
        $x = $this->category(['name' => 'X']);
        $supplier = $this->supplier();
        $a = $this->product(['name' => 'Lamp', 'category_id' => $x->id, 'supplier_id' => $supplier->id, 'is_featured' => true, 'stock_quantity' => 2, 'sku' => 'L-1']);
        $a->forceFill(['created_at' => now()->subDay()])->save();
        $b = $this->product(['name' => 'Chair', 'stock_quantity' => 50], ['price_eur_with_vat' => 242]);
        $b->categories()->attach($x->id);
        $b->update(['is_active' => false]);
        $this->product(['name' => 'Gone'])->delete();

        $ids = fn (string $q) => array_column($this->getJson("/api/shop/products?{$q}")->json('data'), 'id');
        $this->assertSame([$b->id, $a->id], $ids(''));
        $this->assertSame([$a->id], $ids('search=L-1'));
        $this->assertSame([$b->id, $a->id], $ids("category_id={$x->id}"));
        $this->assertSame([$a->id], $ids("supplier_id={$supplier->id}"));
        $this->assertSame([$b->id], $ids('is_active=0'));
        $this->assertSame([$a->id], $ids('is_featured=1'));
        $this->assertSame([$a->id], $ids('low_stock=1'));
        $this->assertSame([$b->id], $ids('price_from=200'));
        $this->assertSame([$a->id], $ids('price_to=200'));
        $this->assertSame(['Gone'], array_column($this->getJson('/api/shop/products?only_trashed=1')->json('data'), 'name'));
        $this->getJson("/api/shop/products?id={$a->id}&search=Lamp")->assertJsonPath('data.0.prices.cost_price_eur', fn ($v) => $v == 60)
            ->assertJsonPath('data.0.supplier.id', $supplier->id)->assertJsonPath('data.0.categories.0.is_primary', true);
        $this->getJson('/api/shop/products?per_page=1')->assertJson(['meta' => ['total' => 2, 'last_page' => 2]]);
        $this->getJson('/api/shop/products?no_pagination=1')->assertOk()->assertJsonCount(2, 'data');
    }

    /**
     * @description Create: slug from the name, categories (first = primary), only the known
     *   price fields are stored, images on the public disk, variants with prices + image, stock
     *   = sum of the variants.
     * @input POST multipart {name, category_ids [Y, X], prices (+ unknown key), images [photo], variants
     *        [{M, 3 pcs, prices, images [v.jpg]}, {L, 4 pcs, prices}]}.
     * @output 201 slug 'desk-lamp', active, category_id Y primary, 2 categories, 1 product image,
     *   2 variants, stock 7, variant image linked; price row without the unknown key; files exist.
     */
    public function test_store_with_categories_images_and_variants(): void
    {
        $this->signIn($this->userWith(['shop-products-create']));
        [$x, $y] = [$this->category(['name' => 'X']), $this->category(['name' => 'Y'])];
        $variantPrice = ['vat_rate' => 21, 'price_eur_without_vat' => 50, 'price_eur_with_vat' => 60.5];

        $response = $this->post('/api/shop/products', $this->payload([
            'category_ids' => [$y->id, $x->id], 'is_active' => '1',
            'prices' => ['vat_rate' => 21, 'price_eur_without_vat' => 100, 'price_eur_with_vat' => 121, 'price_czk_with_vat' => 3000],
            'images' => [['file' => $this->imageUpload('main.jpg'), 'is_primary' => '1', 'alt_text' => 'Front']],
            'variants' => [
                ['variant_name' => 'M', 'stock_quantity' => 3, 'sku_variant' => 'L-M', 'prices' => $variantPrice, 'images' => [['file' => $this->imageUpload('v.jpg')]]],
                ['variant_name' => 'L', 'stock_quantity' => 4, 'prices' => $variantPrice],
            ],
        ]), ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.slug', 'desk-lamp')->assertJsonPath('data.is_active', true)->assertJsonPath('data.category_id', $y->id)
            ->assertJsonCount(2, 'data.categories')->assertJsonCount(2, 'data.variants')->assertJsonPath('data.stock_quantity', 7)
            ->assertJsonPath('data.primary_image.alt_text', 'Front')->assertJsonPath('data.variants.0.prices.price_eur_with_vat', 60.5);

        $product = ShopProduct::findOrFail($response->json('data.id'));
        $this->assertSame($y->id, $product->primaryCategory()->sole()->id);
        $this->assertSame(['vat_rate' => 21.0, 'price_eur_with_vat' => 121.0], ShopProductPrice::whereNull('variant_id')->sole()->only(['vat_rate', 'price_eur_with_vat']));
        $this->assertSame(1, ShopProductImage::whereNotNull('variant_id')->count());
        foreach (ShopProductImage::pluck('image_path') as $path) {
            Storage::disk('public')->assertExists('products/' . $path);
        }
        $this->assertShopLog('create', 'Created product: Desk Lamp');
    }

    /**
     * @description Create rules: without a category the product is inactive (asking for active
     *   is refused), price required, unique slug / sku; a database error answers 500 without SQL.
     * @input POST without category; POST is_active without category; POST {}; POST same name;
     *        failing shop_products INSERT.
     * @output 201 is_active false; 422 is_active; 422 name / prices; 422 slug; 500 "Product creation failed.".
     */
    public function test_store_rules(): void
    {
        $this->signIn($this->userWith(['shop-products-create']));

        $this->postJson('/api/shop/products', $this->payload())->assertCreated()->assertJsonPath('data.is_active', false)->assertJsonPath('data.categories', []);
        $this->postJson('/api/shop/products', $this->payload(['name' => 'Other', 'is_active' => true]))->assertStatus(422)
            ->assertJsonPath('errors.is_active.0', 'Product cannot be set as active without an assigned category.');
        $this->postJson('/api/shop/products', [])->assertStatus(422)->assertJsonValidationErrors(['name', 'prices']);
        // The same name gets the next address; a typed one that is taken is refused.
        $this->postJson('/api/shop/products', $this->payload())->assertCreated()->assertJsonPath('data.slug', 'desk-lamp-2');
        $this->postJson('/api/shop/products', $this->payload(['slug' => 'Desk Lamp']))->assertStatus(422)->assertJsonValidationErrors(['slug']);

        $this->failOn('shop_products', 'INSERT');
        $this->postJson('/api/shop/products', $this->payload(['name' => 'Boom']))->assertStatus(500)->assertExactJson(['message' => 'Product creation failed.']);
        $this->assertShopLog('error', 'Product creation failed');
    }

    /**
     * @description Detail and edit of a product WITHOUT variants: its own stock is kept (was
     *   reset to 0), price updated, categories kept when not sent, category_ids replace them.
     * @input Product (cat X, 10 pcs); GET; PUT {stock +15, price 150}; PUT {category_ids [Y]}; /999.
     * @output 200; stock 25, price 181.5; categories [X]; then [Y] with category_id Y; 404.
     */
    public function test_show_and_update_simple_product(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $x = $this->category(['name' => 'X']);
        $y = $this->category(['name' => 'Y']);
        $product = $this->product(['name' => 'Desk Lamp', 'category_id' => $x->id]);

        $this->getJson("/api/shop/products/{$product->id}")->assertOk()->assertJsonPath('data.category.id', $x->id);
        $this->getJson('/api/shop/products/999')->assertStatus(404);

        $this->putJson("/api/shop/products/{$product->id}", $this->payload(['category_id' => $x->id, 'is_active' => true, 'stock_change' => 15,
            'prices' => ['vat_rate' => 21, 'price_eur_without_vat' => 150, 'price_eur_with_vat' => 181.5]]))
            ->assertOk()->assertJsonPath('data.stock_quantity', 25)->assertJsonPath('data.prices.price_eur_with_vat', 181.5)->assertJsonPath('data.categories.0.id', $x->id);
        $this->assertSame(25, $product->fresh()->stock_quantity);
        $this->assertShopLog('update', 'Updated product: Desk Lamp');

        $this->putJson("/api/shop/products/{$product->id}", $this->payload(['category_ids' => [$y->id], 'is_active' => true]))
            ->assertOk()->assertJsonPath('data.category_id', $y->id)->assertJsonCount(1, 'data.categories')->assertJsonPath('data.is_active', true);
        $this->putJson('/api/shop/products/999', $this->payload(['name' => 'Unknown']))->assertStatus(404);
    }

    /**
     * @description Edit images and variants: own image replaced / deleted, own variant updated /
     *   deleted, new variant added, stock re-summed; ids of ANOTHER product are ignored (IDOR).
     * @input Product P (image p1, variants V1 2 pcs, V2 3 pcs); product Q (image q1, variant W 9 pcs).
     *        PUT P {images [{id p1, file new}, {id q1, file x}], delete_images [q1], variants [{id V1, +4 pcs},
     *        {id W, 'Hijack'}, {new N, 1 pc}], delete_variants [V2, W]}.
     * @output p1 file replaced (old file gone); q1 untouched; an entry without file is skipped;
     *   V1 6 with a new image, V2 gone with its image file, N added; W unchanged; P stock 7, Q stock 9.
     */
    public function test_update_images_and_variants_of_own_product_only(): void
    {
        $this->signIn($this->userWith(['shop-products-update']));
        $p = $this->product(['name' => 'P']);
        $p1 = $this->image($p, 'p1.jpg');
        $v1 = $this->variant($p, ['variant_name' => 'V1', 'stock_quantity' => 2]);
        $v2 = $this->variant($p, ['variant_name' => 'V2', 'stock_quantity' => 3]);
        $this->image($p, 'v2.jpg', ['variant_id' => $v2->id]);
        $q = $this->product(['name' => 'Q']);
        $q1 = $this->image($q, 'q1.jpg');
        $w = $this->variant($q, ['variant_name' => 'W', 'stock_quantity' => 9]);
        $price = ['vat_rate' => 21, 'price_eur_without_vat' => 10, 'price_eur_with_vat' => 12.1];

        $this->post("/api/shop/products/{$p->id}", $this->payload([
            '_method' => 'PUT', 'name' => 'P', 'category_id' => $p->category_id, 'is_active' => '1',
            'images' => [['id' => $p1->id, 'file' => $this->imageUpload('new.jpg')], ['id' => $q1->id, 'file' => $this->imageUpload('x.jpg')], ['id' => $p1->id], ['alt_text' => 'no file']],
            'delete_images' => [$q1->id],
            'variants' => [
                ['id' => $v1->id, 'variant_name' => 'V1', 'stock_change' => 4, 'prices' => $price, 'images' => [['file' => $this->imageUpload('v1.jpg')]]],
                ['id' => $w->id, 'variant_name' => 'Hijack', 'stock_change' => -9, 'prices' => $price],
                ['variant_name' => 'N', 'stock_quantity' => 1, 'prices' => $price],
            ],
            'delete_variants' => [$v2->id, $w->id],
        ]), ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.stock_quantity', 7)->assertJsonCount(2, 'data.variants');

        Storage::disk('public')->assertMissing('products/p1.jpg');
        Storage::disk('public')->assertExists('products/' . $p1->fresh()->image_path);
        $this->assertSame('q1.jpg', $q1->fresh()->image_path);
        Storage::disk('public')->assertExists('products/q1.jpg');
        $this->assertSame(6, $v1->fresh()->stock_quantity);
        $this->assertSoftDeleted($v2);
        $this->assertSame(['W', 9], [$w->fresh()->variant_name, $w->fresh()->stock_quantity]);
        $this->assertNotNull($w->fresh());
        $this->assertSame(9, $q->fresh()->stock_quantity);
        $this->assertSame(1, ShopProductVariant::where('variant_name', 'N')->count());
        $this->assertSame(1, ShopProductImage::where('variant_id', $v1->id)->count());
        // A deleted variant can be restored, so its image stays.
        Storage::disk('public')->assertExists('products/v2.jpg');
        $this->assertSame(1, ShopProductImage::where('variant_id', $v2->id)->count());
    }

    /**
     * @description SECURITY: a stored product / variant image is written anew as WebP, never under
     *   the client's file name (the public disk is served from the application's origin, a
     *   `.html` / `.js` file there would run as a page / script); a
     *   variant "image" that is not an image is refused - on create and on edit.
     * @input POST product, images [photo.html (PNG), x.js (WebP that is valid JavaScript)];
     *        POST product with variant image v.html (HTML); PUT the first product with a variant
     *        image v.js (JavaScript).
     * @output 422 and nothing stored; the PNG alone 201 as *.webp; 422 variants.0.images.0.file twice,
     *   nothing more stored.
     */
    public function test_stored_images_get_the_extension_of_their_content(): void
    {
        $this->signIn($this->userWith(['shop-products-create', 'shop-products-update']));
        $samples = $this->polyglotSamples();
        $variantPrice = ['vat_rate' => 21, 'price_eur_without_vat' => 50, 'price_eur_with_vat' => 60.5];

        // Only looks like a WebP: nothing of the product is saved.
        $this->post('/api/shop/products', $this->payload(['images' => [
            ['file' => $this->contentUpload('photo.html', $samples['png'])],
            ['file' => $this->contentUpload('x.js', $samples['webp_js'])],
        ]]), ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['images.1.file'])->assertJsonPath('error_code', 'MEDIA_FILE_TYPE');
        $this->assertSame([0, []], [ShopProduct::count(), Storage::disk('public')->allFiles('products')]);

        $id = $this->post('/api/shop/products', $this->payload(['images' => [['file' => $this->contentUpload('photo.html', $samples['png'])]]]), ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $path = ShopProductImage::value('image_path');
        $this->assertStringEndsWith('.webp', $path);
        $this->assertStringStartsWith('RIFF', Storage::disk('public')->get('products/' . $path));

        $this->post('/api/shop/products', $this->payload(['name' => 'Other', 'variants' => [[
            'variant_name' => 'M', 'prices' => $variantPrice,
            'images' => [['file' => $this->contentUpload('v.html', '<script>alert(1)</script>')]],
        ]]]), ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['variants.0.images.0.file']);

        $this->post("/api/shop/products/{$id}", $this->payload(['_method' => 'PUT', 'variants' => [[
            'variant_name' => 'M', 'prices' => $variantPrice,
            'images' => [['file' => $this->contentUpload('v.js', 'alert(document.domain)')]],
        ]]]), ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['variants.0.images.0.file']);

        $this->assertSame(1, ShopProductImage::count());
        $this->assertCount(1, Storage::disk('public')->allFiles('products'));
    }

    /**
     * @description Edit rules: an edit WITHOUT `category_id` keeps the stored category and the active
     *   state (finding #30); an explicitly emptied category saves the product inactive and it cannot be
     *   switched active without one; a variant SKU must be unique (its own SKU may stay).
     * @input Product P (active, cat X) with variant V (sku V-1), other variant W (sku W-1).
     *        PUT without category (also with is_active true); PUT category_id null; PUT is_active true with
     *        category_id null; PUT variant sku W-1; PUT own sku V-1.
     * @output 200 category X kept (inactive: is_active not sent); 200 active (before: 422 + inactive);
     *   200 is_active false (categories kept); 422 is_active;
     *   422 'Variant SKU "W-1" already exists.'; 200.
     */
    public function test_update_rules(): void
    {
        $this->signIn($this->userWith(['shop-products-update']));
        $product = $this->product(['name' => 'P']);
        $variant = $this->variant($product, ['sku_variant' => 'V-1']);
        $this->variant($this->product(['name' => 'Q']), ['sku_variant' => 'W-1']);
        $price = ['vat_rate' => 21, 'price_eur_without_vat' => 1, 'price_eur_with_vat' => 1.21];

        // is_active not sent = false (full-form semantics of the admin form), the category is kept.
        $this->putJson("/api/shop/products/{$product->id}", $this->payload(['name' => 'P']))->assertOk()
            ->assertJsonPath('data.is_active', false)->assertJsonPath('data.category_id', $product->category_id)->assertJsonCount(1, 'data.categories');
        $this->putJson("/api/shop/products/{$product->id}", $this->payload(['name' => 'P', 'is_active' => true]))->assertOk()->assertJsonPath('data.is_active', true);
        $this->putJson("/api/shop/products/{$product->id}", $this->payload(['name' => 'P', 'category_id' => null]))->assertOk()->assertJsonPath('data.is_active', false)->assertJsonCount(1, 'data.categories');
        $this->putJson("/api/shop/products/{$product->id}", $this->payload(['name' => 'P', 'is_active' => true, 'category_id' => null]))->assertStatus(422)
            ->assertJsonPath('errors.is_active.0', 'Product cannot be set as active without an assigned category.');
        $this->putJson("/api/shop/products/{$product->id}", $this->payload(['name' => 'P', 'category_id' => $product->category_id,
            'variants' => [['id' => $variant->id, 'variant_name' => 'V', 'sku_variant' => 'W-1', 'prices' => $price]]]))
            ->assertStatus(422)->assertJsonPath('errors', fn ($e) => $e['variants.0.sku_variant'][0] === 'Variant SKU "W-1" already exists.');
        $this->putJson("/api/shop/products/{$product->id}", $this->payload(['name' => 'P', 'category_id' => $product->category_id,
            'variants' => [['id' => $variant->id, 'variant_name' => 'V', 'sku_variant' => 'V-1', 'prices' => $price]]]))->assertOk();
    }

    /**
     * @description The stock moves only by the entered difference (shop audit 2026-12-24, W-01, W-02): a
     *   form opened before a sale does not return the sold pieces, a whole number sent by an older form
     *   is ignored, a product with variants has no stock of its own and the stock never goes below zero -
     *   then nothing of the edit is saved.
     * @input S (10 pcs) sold to 7: PUT without stock; PUT {stock_quantity 10}; PUT {+5}; PUT {−13, name X}.
     *        P with V1 2 pcs and V2 3 pcs: PUT variants V1 without a change, V2 +2, P stock_change 50; PUT V1 −3.
     * @output 7; 7; 12; 422 SHOP_OUT_OF_STOCK available 12, name and stock unchanged; V1 2, V2 5, P 7; 422, V1 2.
     */
    public function test_stock_moves_by_the_difference(): void
    {
        $this->signIn($this->userWith(['shop-products-update']));
        $s = $this->product(['name' => 'S']);
        $put = fn (ShopProduct $product, array $data) => $this->putJson("/api/shop/products/{$product->id}", $this->payload(['name' => $product->name, 'category_id' => $product->category_id] + $data));
        ShopProduct::whereKey($s->id)->decrement('stock_quantity', 3);

        $put($s, [])->assertOk()->assertJsonPath('data.stock_quantity', 7);
        $put($s, ['stock_quantity' => 10])->assertOk()->assertJsonPath('data.stock_quantity', 7);
        $put($s, ['stock_change' => 5])->assertOk()->assertJsonPath('data.stock_quantity', 12);
        $this->putJson("/api/shop/products/{$s->id}", $this->payload(['name' => 'X', 'category_id' => $s->category_id, 'stock_change' => -13]))
            ->assertStatus(422)->assertJsonPath('error_code', 'SHOP_OUT_OF_STOCK')->assertJsonPath('available', 12);
        $this->assertSame(['S', 12], [$s->fresh()->name, $s->fresh()->stock_quantity]);

        $p = $this->product(['name' => 'P']);
        $v1 = $this->variant($p, ['variant_name' => 'V1', 'stock_quantity' => 2]);
        $v2 = $this->variant($p, ['variant_name' => 'V2', 'stock_quantity' => 3]);
        $line = fn ($variant, array $data = []) => ['id' => $variant->id, 'variant_name' => $variant->variant_name, 'prices' => ['vat_rate' => 21, 'price_eur_without_vat' => 1, 'price_eur_with_vat' => 1.21]] + $data;
        $put($p, ['stock_change' => 50, 'variants' => [$line($v1), $line($v2, ['stock_change' => 2])]])->assertOk()->assertJsonPath('data.stock_quantity', 7);
        $this->assertSame([2, 5], [$v1->fresh()->stock_quantity, $v2->fresh()->stock_quantity]);
        $put($p, ['variants' => [$line($v1, ['stock_change' => -3])]])->assertStatus(422)->assertJsonPath('item', 'P (V1)');
        $this->assertSame(2, $v1->fresh()->stock_quantity);
    }

    /**
     * @description Alt text, order and the primary image are saved without uploading the file again (shop
     *   audit 2026-12-24, Z-02); only the sent fields change; an image of another product is never
     *   touched (IDOR); an image of the second new variant is stored with that variant (Z-05).
     * @input P with i1 (primary) and i2; Q with q1: PUT images [{i1, alt 'Front', order 1, primary 0}, {i2, order 0,
     *        primary 1}, {q1, alt 'Hijack'}], variants [{new A}, {new B with a file}].
     * @output i1 Front / 1 / not primary; i2 its alt / 0 / primary = primary_image; q1 unchanged; one image of B, none of A.
     */
    public function test_image_data_are_saved_without_a_file(): void
    {
        $this->signIn($this->userWith(['shop-products-update']));
        $p = $this->product(['name' => 'P']);
        $i1 = $this->image($p, 'i1.jpg', ['is_primary' => true]);
        $i2 = $this->image($p, 'i2.jpg', ['sort_order' => 1]);
        $q1 = $this->image($this->product(['name' => 'Q']), 'q1.jpg');
        $variant = ['prices' => ['vat_rate' => 21, 'price_eur_without_vat' => 1, 'price_eur_with_vat' => 1.21]];

        $this->post("/api/shop/products/{$p->id}", $this->payload([
            '_method' => 'PUT', 'name' => 'P', 'category_id' => $p->category_id, 'split_confirmed' => '1',
            'images' => [
                ['id' => $i1->id, 'alt_text' => 'Front', 'sort_order' => 1, 'is_primary' => '0'],
                ['id' => $i2->id, 'sort_order' => 0, 'is_primary' => '1'],
                ['id' => $q1->id, 'alt_text' => 'Hijack'],
            ],
            'variants' => [['variant_name' => 'A'] + $variant, ['variant_name' => 'B', 'images' => [['file' => $this->imageUpload('b.jpg')]]] + $variant],
        ]), ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.primary_image.id', $i2->id);

        $data = fn (ShopProductImage $image) => array_values($image->fresh()->only(['alt_text', 'sort_order', 'is_primary', 'image_path']));
        $this->assertSame(['Front', 1, false, 'i1.jpg'], $data($i1));
        $this->assertSame(['Alt', 0, true, 'i2.jpg'], $data($i2));
        $this->assertSame('Alt', $q1->fresh()->alt_text);
        $this->assertSame([ShopProductVariant::where('variant_name', 'B')->value('id')], ShopProductImage::whereNotNull('variant_id')->pluck('variant_id')->all());
    }

    /**
     * @description Deleting an own image and a variant's own image list in an edit.
     * @input Product with image i1 and variant V with image vi; PUT {delete_images [i1], variants [{id V,
     *        delete_images [vi]}]}.
     * @output Both rows soft-deleted, both files removed.
     */
    public function test_update_deletes_images(): void
    {
        $this->signIn($this->userWith(['shop-products-update']));
        $product = $this->product(['name' => 'P']);
        $i1 = $this->image($product, 'i1.jpg');
        $variant = $this->variant($product, ['variant_name' => 'V']);
        $vi = $this->image($product, 'vi.jpg', ['variant_id' => $variant->id]);

        $this->putJson("/api/shop/products/{$product->id}", $this->payload([
            'name' => 'P', 'category_id' => $product->category_id, 'delete_images' => [$i1->id],
            'variants' => [['id' => $variant->id, 'variant_name' => 'V', 'delete_images' => [$vi->id], 'prices' => ['vat_rate' => 21, 'price_eur_without_vat' => 1, 'price_eur_with_vat' => 1.21]]],
        ]))->assertOk();

        $this->assertSoftDeleted($i1);
        $this->assertSoftDeleted($vi);
        Storage::disk('public')->assertMissing('products/i1.jpg');
        Storage::disk('public')->assertMissing('products/vi.jpg');
    }

    /**
     * @description A database error during an edit answers 500 without SQL details.
     * @input shop_products UPDATE fails.
     * @output 500 "Update failed."; shop log 'error'.
     */
    public function test_update_database_error(): void
    {
        $this->signIn($this->userWith(['shop-products-update']));
        $product = $this->product(['name' => 'P']);
        $this->failOn('shop_products', 'UPDATE');

        $this->putJson("/api/shop/products/{$product->id}", $this->payload(['name' => 'P2', 'category_id' => $product->category_id]))
            ->assertStatus(500)->assertExactJson(['message' => 'Update failed.']);
        $this->assertShopLog('error', "Update failed for ID {$product->id}");
    }

    /**
     * @description Quick category change: new set with a primary, removing all categories
     *   deactivates the product; validation; 404; database error.
     * @input Product (cat X); PATCH {category_id Y, category_ids [X]}; PATCH {category_ids []};
     *        PATCH {category_ids [999]}; /999; failing pivot INSERT.
     * @output categories X + Y, category_id Y; no categories, inactive; 422; 404; 500.
     */
    public function test_update_category(): void
    {
        $this->signIn($this->userWith(['shop-products-update']));
        $x = $this->category(['name' => 'X']);
        $y = $this->category(['name' => 'Y']);
        $product = $this->product(['category_id' => $x->id]);

        $this->patchJson("/api/shop/products/{$product->id}/category", ['category_id' => $y->id, 'category_ids' => [$x->id]])->assertOk()
            ->assertJsonPath('data.category_id', $y->id)->assertJsonCount(2, 'data.categories');
        $this->assertShopLog('update', 'Quick update of product categories');
        // The main category stays when it is not told, and moves only when the product leaves it.
        $this->patchJson("/api/shop/products/{$product->id}/category", ['category_ids' => [$x->id, $y->id]])->assertOk()->assertJsonPath('data.category_id', $y->id);
        $this->assertSame(1, (int) $product->categories()->find($y->id)->pivot->is_primary);
        $this->patchJson("/api/shop/products/{$product->id}/category", ['category_ids' => [$x->id]])->assertOk()->assertJsonPath('data.category_id', $x->id);
        $this->patchJson("/api/shop/products/{$product->id}/category", ['category_ids' => []])->assertOk()
            ->assertJsonPath('data.categories', [])->assertJsonPath('data.category_id', null)->assertJsonPath('data.is_active', false);
        $this->patchJson("/api/shop/products/{$product->id}/category", ['category_ids' => [999]])->assertStatus(422);
        $this->patchJson('/api/shop/products/999/category', ['category_ids' => [$x->id]])->assertStatus(404);

        $this->failOn('shop_product_categories', 'INSERT');
        $this->patchJson("/api/shop/products/{$product->id}/category", ['category_ids' => [$x->id]])->assertStatus(500)->assertJson(['message' => 'Category update failed.']);
    }

    /**
     * @description Delete soft / permanent (files, variants and prices removed), a product that
     *   was ordered cannot be removed permanently (order items keep it), restore, empty trash,
     *   404s, database errors.
     * @input A (image, variant with image); B ordered; C; actions in sequence; failing writes.
     * @output A soft then gone with its files / rows; B 422 SHOP_PRODUCT_SOLD (still there with its price, kept by emptying the
     *   trash); C restored; trash emptied (Count: …); 404s; 500.
     */
    public function test_delete_restore_and_trash(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $a = $this->product(['name' => 'A']);
        $this->image($a, 'a.jpg');
        $variant = $this->variant($a, [], ['price_eur_with_vat' => 10]);
        $this->image($a, 'av.jpg', ['variant_id' => $variant->id]);
        $b = $this->product(['name' => 'B']);
        $this->order(null, [], [[$b, 1]]);
        $c = $this->product(['name' => 'C']);

        $this->deleteJson("/api/shop/products/{$a->id}")->assertNoContent();
        $this->assertSoftDeleted($a);
        $this->permanently("/api/shop/products/{$a->id}?force_delete=true")->assertNoContent();
        $this->assertNull(ShopProduct::withTrashed()->find($a->id));
        $this->assertSame(0, ShopProductVariant::withTrashed()->where('product_id', $a->id)->count() + ShopProductPrice::where('product_id', $a->id)->count());
        Storage::disk('public')->assertMissing('products/a.jpg');
        Storage::disk('public')->assertMissing('products/av.jpg');
        $this->assertShopLog('hard_delete', "Deleted product ID: {$a->id}");

        $this->permanently("/api/shop/products/{$b->id}?force_delete=true")->assertStatus(422)->assertJsonPath('error_code', 'SHOP_PRODUCT_SOLD');
        $this->assertNotNull(ShopProduct::withTrashed()->find($b->id));
        $this->assertSame(1, $b->prices()->count());
        $this->deleteJson('/api/shop/products/999')->assertStatus(404);

        $c->delete();
        $this->postJson("/api/shop/products/{$c->id}/restore")->assertOk()->assertJsonPath('data.deleted_at', null);
        $this->assertShopLog('restore', "Restored product ID: {$c->id}");
        $this->postJson('/api/shop/products/999/restore')->assertStatus(404);

        $d = $this->product(['name' => 'D']);
        $this->image($d, 'd.jpg');
        $dv = $this->variant($d);
        $this->image($d, 'dv.jpg', ['variant_id' => $dv->id]);
        $d->delete();
        $this->permanently('/api/shop/products/force-delete-all')->assertNoContent();
        Storage::disk('public')->assertMissing('products/d.jpg');
        Storage::disk('public')->assertMissing('products/dv.jpg');
        $this->assertShopLog('force_delete_all', 'Count: 1');

        $b->delete();
        $this->permanently('/api/shop/products/force-delete-all')->assertOk()->assertJsonPath('data', ['deleted_count' => 0, 'skipped_count' => 1]);
        $this->failOn('shop_products', 'UPDATE');
        $this->postJson("/api/shop/products/{$b->id}/restore")->assertStatus(500)->assertJson(['message' => 'Product restore failed.']);
    }

    /**
     * @description The address of a product is readable, does not change by itself and the price without VAT belongs to the price with it.
     * @input "Káva 250 g" twice with a wrong price without VAT; edits without an address, with an empty one, with a typed one; an older address
     *   with an underscore saved again.
     * @output kava-250-g, kava-250-g-2; 50 / 1.12; unchanged; from the new name; cleaned; the older one kept.
     */
    public function test_address_and_price_without_vat(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $coffee = $this->payload(['name' => 'Káva 250 g', 'prices' => ['vat_rate' => 12, 'price_eur_with_vat' => 50, 'price_eur_without_vat' => 50]]);
        $id = $this->postJson('/api/shop/products', $coffee)->assertCreated()->assertJsonPath('data.slug', 'kava-250-g')->json('data.id');
        $this->assertSame(44.64, (float) ShopProduct::find($id)->prices->price_eur_without_vat);
        $this->postJson('/api/shop/products', $coffee)->assertCreated()->assertJsonPath('data.slug', 'kava-250-g-2');

        $save = fn (array $data) => $this->putJson("/api/shop/products/{$id}", array_merge($this->payload(['name' => 'Čaj']), $data))->assertOk()->json('data.slug');
        $this->assertSame('kava-250-g', $save([]));
        $this->assertSame('caj', $save(['slug' => '']));
        $this->assertSame('zeleny-caj', $save(['slug' => 'Zelený čaj']));
        ShopProduct::whereKey($id)->update(['slug' => 'stary_caj']);
        $this->assertSame('stary_caj', $save(['slug' => 'stary_caj']));
    }

    /**
     * @description A deleted variant comes back with its price, image and pieces.
     * @input Product with S (2 pcs, price 60.5, image) and M (3 pcs); S deleted by an edit; restored; once more; a variant of another product.
     * @output Stock 3 and S among the deleted ones; then 5 with the price and the image; 404 ×2; 403 without the permission.
     */
    public function test_restore_a_variant(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $p = $this->product();
        $s = $this->variant($p, ['variant_name' => 'S', 'stock_quantity' => 2], ['price_eur_with_vat' => 60.5]);
        $this->variant($p, ['variant_name' => 'M', 'stock_quantity' => 3]);
        $this->image($p, 's.jpg', ['variant_id' => $s->id]);
        $foreign = $this->variant($this->product());
        $foreign->delete();

        $this->putJson("/api/shop/products/{$p->id}", $this->payload(['delete_variants' => [$s->id]]))->assertOk()->assertJsonPath('data.stock_quantity', 3);
        $this->getJson("/api/shop/products/{$p->id}")->assertOk()->assertJsonPath('data.deleted_variants.0.variant_name', 'S')->assertJsonCount(1, 'data.variants');
        $this->postJson("/api/shop/products/{$p->id}/variants/{$s->id}/restore")->assertOk()
            ->assertJsonPath('data.prices.price_eur_with_vat', 60.5)->assertJsonPath('data.images.0.image_path', 's.jpg');
        $this->assertSame(5, $p->fresh()->stock_quantity);
        Storage::disk('public')->assertExists('products/s.jpg');
        $this->postJson("/api/shop/products/{$p->id}/variants/{$s->id}/restore")->assertNotFound();
        $this->postJson("/api/shop/products/{$p->id}/variants/{$foreign->id}/restore")->assertNotFound();
        $this->signIn($this->userWith(['shop-products-view']));
        $this->postJson("/api/shop/products/{$p->id}/variants/{$s->id}/restore")->assertForbidden();
    }

    /**
     * @description A failed save changes nothing, not even the files.
     * @input An edit that replaces the image a.jpg, deletes b.jpg and fails in the database.
     * @output 500; both files there, no new one.
     */
    public function test_failed_save_keeps_the_files(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $p = $this->product();
        [$a, $b] = [$this->image($p, 'a.jpg'), $this->image($p, 'b.jpg')];
        $this->failOn('shop_logs', 'INSERT');
        $this->failOn('shop_product_images', 'UPDATE');
        $this->post("/api/shop/products/{$p->id}", $this->payload(['_method' => 'PUT', 'images' => [['id' => $a->id, 'file' => $this->imageUpload('new.jpg')]], 'delete_images' => [$b->id]]), ['Accept' => 'application/json'])
            ->assertStatus(500);
        $this->assertEqualsCanonicalizing(['products/a.jpg', 'products/b.jpg'], Storage::disk('public')->allFiles('products'));
    }

    /**
     * @description The product report gives the names of the category and the supplier (the
     *   Resource only nests them) and the active / featured flags as 1 / 0 - nothing else.
     * @input Product in category 'Boty' from supplier 'Dodavatel', inactive; GET
     *   shop/products?export=report as the shop admin.
     * @output One row {created_at, category_name 'Boty', supplier_name 'Dodavatel', is_active 0, is_featured 0}.
     */
    public function test_report_names_category_and_supplier(): void
    {
        $this->signIn($this->userWith(['shop-products-view']));
        $this->product(['category_id' => $this->category(['name' => 'Boty'])->id, 'supplier_id' => $this->supplier(['name' => 'Dodavatel'])->id, 'is_active' => false]);

        $row = $this->getJson('/api/shop/products?no_pagination=true&export=report')->assertOk()->json('data.0');
        $this->assertSame(['created_at', 'category_name', 'supplier_name', 'is_active', 'is_featured'], array_keys($row));
        $this->assertSame(['Boty', 'Dodavatel', 0, 0], [$row['category_name'], $row['supplier_name'], $row['is_active'], $row['is_featured']]);
    }
}
