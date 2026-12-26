<?php

/**
 * @file CategoryTest.php
 * @path api/tests/Apps/Shop/Feature/CategoryTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the product categories (ShopCategoryController): list with
 *   product counts (admin and public storefront), create / edit with the per-level unique
 *   slug and the parent rules, delete protection for categories with children or products.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures.
 */

namespace Tests\Apps\Shop\Feature;

use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use App\Apps\Shop\Models\ShopCategory;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/categories and GET /api/shop/public/categories.
 */
class CategoryTest extends TestCase
{
    use ShopFixtures;

    /** @var string[] All category permissions. */
    private const ALL = ['shop-categories-view', 'shop-categories-create', 'shop-categories-update', 'shop-categories-delete'];

    /**
     * @description List: permission, sort order, search, filters, product count, parent name,
     *   pagination, export; the public storefront list has only active categories (finding #27).
     * @input Root 'Shoes' (sort 2, 1 product), child 'Boots' of Shoes (sort 1), 'Hats' inactive (sort 3);
     *        then active 'Caps' under Hats and 16 more active categories.
     * @output Order Boots, Shoes, Hats; filters; products_count 1; parent_name 'Shoes'; public: 18 active
     *   (Boots, Shoes first), without Hats and Caps, not paginated.
     */
    public function test_index(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/shop/categories')->assertStatus(403);

        $this->signIn($this->userWith(['shop-categories-view']));
        $shoes = $this->category(['name' => 'Shoes', 'sort_order' => 2]);
        $boots = $this->category(['name' => 'Boots', 'parent_id' => $shoes->id, 'sort_order' => 1]);
        $hats = $this->category(['name' => 'Hats', 'is_active' => false, 'sort_order' => 3]);
        $this->product(['category_id' => $shoes->id]);

        $ids = fn (string $q) => array_column($this->getJson("/api/shop/categories?{$q}")->json('data'), 'id');
        $this->assertSame([$boots->id, $shoes->id, $hats->id], $ids(''));
        $this->assertSame([$boots->id], $ids('search=boo'));
        $this->assertSame([$boots->id], $ids("parent_id={$shoes->id}"));
        $this->assertSame([$hats->id], $ids('is_active=0'));
        $this->getJson("/api/shop/categories?search=Shoes")->assertJsonPath('data.0.products_count', 1);
        $this->getJson("/api/shop/categories?search=Boots")->assertJsonPath('data.0.parent_name', 'Shoes');
        $this->getJson('/api/shop/categories?per_page=1')->assertJson(['meta' => ['total' => 3, 'last_page' => 3]]);
        $this->getJson('/api/shop/categories?no_pagination=1')->assertOk()->assertJsonCount(3, 'data');

        $this->app['auth']->forgetGuards();
        // Public list (finding #27): active only, also children of an active parent, never a child
        // of an inactive parent; always the whole list.
        $hidden = $this->category(['name' => 'Caps', 'parent_id' => $hats->id, 'is_active' => true]);
        foreach (range(1, 16) as $i) { $this->category(['name' => "Extra {$i}", 'sort_order' => 10 + $i]); }
        $public = array_column($this->getJson('/api/shop/public/categories')->assertOk()->json('data'), 'id');
        $this->assertSame([$boots->id, $shoes->id], array_slice($public, 0, 2));
        $this->assertCount(18, $public);
        $this->assertNotContains($hats->id, $public);
        $this->assertNotContains($hidden->id, $public);
    }

    /**
     * @description Create: the address from the name (a number when it is taken), a name once on its level, the last place on the level,
     *   is_active defaults to false; validation; database error.
     * @input POST {name 'Summer Sale'}; the same name under a parent, twice; a taken address typed; POST {}; failure.
     * @output 201 slug 'summer-sale', is_active false, behind Root; 201 'summer-sale-2'; 422 name; 422 slug; 422 name; 500.
     */
    public function test_store(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $parent = $this->category(['name' => 'Root']);

        $this->postJson('/api/shop/categories', ['name' => 'Summer Sale'])->assertCreated()
            ->assertJsonPath('data.slug', 'summer-sale')->assertJsonPath('data.is_active', false)->assertJsonPath('data.sort_order', 1);
        $this->assertShopLog('create', 'Created category: Summer Sale');
        $this->postJson('/api/shop/categories', ['name' => 'Summer Sale', 'parent_id' => $parent->id])->assertCreated()->assertJsonPath('data.parent_id', $parent->id)->assertJsonPath('data.slug', 'summer-sale-2');
        $this->postJson('/api/shop/categories', ['name' => 'Summer Sale', 'parent_id' => $parent->id])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->postJson('/api/shop/categories', ['name' => 'Other', 'slug' => 'Summer Sale'])->assertStatus(422)->assertJsonValidationErrors(['slug']);
        $this->postJson('/api/shop/categories', [])->assertStatus(422)->assertJsonValidationErrors(['name']);

        $this->failOn('shop_categories', 'INSERT');
        $this->postJson('/api/shop/categories', ['name' => 'Boom'])->assertStatus(500)->assertJson(['message' => 'Failed to create category.']);
    }

    /**
     * @description Detail with children; edit (the address stays when it is not sent, a name is once on its
     *   level); a category cannot be its own parent nor be moved
     *   under its own descendant (finding #28); 404s; error.
     * @input A with child C, B; GET A; PUT B {name 'A'}; PUT B {name 'B2'}; PUT B {parent_id B};
     *        PUT B {parent A}; PUT B {name 'C', parent A} (C exists under A); PUT A {parent C} and
     *        PUT A {parent B} (both below A); PUT C {parent B} (sideways); PUT /999; failing UPDATE.
     * @output children [C]; 422 name; 200 slug still 'b'; 422 parent_id; 200; 422 name; 422 parent_id ×2
     *   (cycle message); 200; 404; 500.
     */
    public function test_show_and_update(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $a = $this->category(['name' => 'A']);
        $child = $this->category(['name' => 'C', 'parent_id' => $a->id]);
        $b = $this->category(['name' => 'B']);

        $this->getJson("/api/shop/categories/{$a->id}")->assertOk()->assertJsonPath('data.children.0.id', $child->id);
        $this->getJson('/api/shop/categories/999')->assertStatus(404);
        $this->putJson("/api/shop/categories/{$b->id}", ['name' => 'A'])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->putJson("/api/shop/categories/{$b->id}", ['name' => 'B2', 'sort_order' => 4])->assertOk()->assertJsonPath('data.slug', 'b')->assertJsonPath('data.sort_order', 4);
        $this->assertShopLog('update', "Updated category ID: {$b->id}");
        $this->putJson("/api/shop/categories/{$b->id}", ['parent_id' => $b->id])->assertStatus(422)->assertJsonValidationErrors(['parent_id']);
        $this->putJson("/api/shop/categories/{$b->id}", ['parent_id' => $a->id])->assertOk()->assertJsonPath('data.parent_id', $a->id);
        $this->putJson("/api/shop/categories/{$b->id}", ['name' => 'C', 'parent_id' => $a->id])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->putJson("/api/shop/categories/{$b->id}", ['slug' => ''])->assertOk()->assertJsonPath('data.slug', 'b2');
        $this->putJson("/api/shop/categories/{$b->id}", ['slug' => 'Čaje a kávy'])->assertOk()->assertJsonPath('data.slug', 'caje-a-kavy');
        $this->putJson("/api/shop/categories/{$b->id}", ['slug' => 'a'])->assertStatus(422)->assertJsonValidationErrors(['slug']);
        $this->putJson("/api/shop/categories/{$a->id}", ['parent_id' => $child->id])->assertStatus(422)
            ->assertJsonPath('errors.parent_id.0', 'A category cannot be moved under its own subcategory.');
        $this->putJson("/api/shop/categories/{$a->id}", ['parent_id' => $b->id])->assertStatus(422)->assertJsonValidationErrors(['parent_id']);
        $this->assertNull($a->fresh()->parent_id);
        $this->putJson("/api/shop/categories/{$child->id}", ['parent_id' => $b->id])->assertOk()->assertJsonPath('data.parent_id', $b->id);
        $this->putJson('/api/shop/categories/999', ['sort_order' => 1])->assertStatus(404);

        $this->failOn('shop_categories', 'UPDATE');
        $this->putJson("/api/shop/categories/{$b->id}", ['sort_order' => 9])->assertStatus(500)->assertJson(['message' => 'Failed to update category.']);
    }

    /**
     * @description The image of a category: made smaller and saved as WebP, replaced, removed; the shop gets its address only.
     * @input Without the permission; a photo 1200 × 600, another one; a text named .png; image_path in the form; removed; a category with an image deleted.
     * @output 403; 480 × 240 px, one file on the disk; 422 ×2 and nothing changed; the path ignored; no file; no file.
     */
    public function test_image(): void
    {
        Storage::fake('public');
        $category = $this->category(['name' => 'A']);
        $url = "/api/shop/categories/{$category->id}/image";
        $files = fn () => Storage::disk('public')->allFiles();
        $this->signIn($this->userWith(['shop-categories-view']));
        $this->postJson($url, ['image' => UploadedFile::fake()->image('a.jpg')])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();

        $this->signIn($this->userWith(self::ALL));
        $this->postJson($url, ['image' => UploadedFile::fake()->image('a.jpg', 1200, 600)])->assertOk();
        $first = $category->fresh()->image_path;
        $this->assertSame([[$first], [480, 240]], [$files(), array_slice(getimagesizefromstring(Storage::disk('public')->get($first)), 0, 2)]);
        $shown = $this->postJson($url, ['image' => UploadedFile::fake()->image('b.png', 100, 100)])->assertOk()->json('data.image_url');
        $path = $category->fresh()->image_path;
        $this->assertSame([[$path], false], [$files(), $path === $first]);
        $this->getJson('/api/shop/public/categories')->assertJsonPath('data.0.image_url', $shown)->assertJsonMissingPath('data.0.image_path');

        $this->postJson($url)->assertStatus(422)->assertJsonValidationErrors(['image']);
        $this->postJson($url, ['image' => UploadedFile::fake()->createWithContent('x.png', 'no image')])->assertStatus(422)->assertJsonValidationErrors(['image']);
        $this->putJson("/api/shop/categories/{$category->id}", ['name' => 'A2', 'image_path' => 'products/other.webp'])->assertOk();
        $this->assertSame([$path, [$path]], [$category->fresh()->image_path, $files()]);

        $this->deleteJson($url)->assertOk()->assertJsonPath('data.image_url', null);
        $this->assertSame([], $files());
        $this->postJson($url, ['image' => UploadedFile::fake()->image('c.webp')])->assertOk();
        $this->deleteJson("/api/shop/categories/{$category->id}")->assertNoContent();
        $this->assertSame([], $files());
    }

    /**
     * @description The order of a level: a category goes behind another one or to the first place, also when it changes the level.
     * @input Levels A, B, C and A > K; C first; A behind B; C under A behind K; behind a category of another level; behind itself.
     * @output C A B; C B A; K C under A; 422 after_id ×2.
     */
    public function test_order(): void
    {
        $this->signIn($this->userWith(self::ALL));
        [$a, $b, $c] = array_map(fn (string $name) => $this->category(['name' => $name]), ['A', 'B', 'C']);
        $k = $this->category(['name' => 'K', 'parent_id' => $a->id]);
        $put = fn (ShopCategory $category, array $data) => $this->putJson("/api/shop/categories/{$category->id}", $data);
        $level = fn (?int $parent) => ShopCategory::where('parent_id', $parent)->orderBy('sort_order')->pluck('name')->implode(' ');

        $put($c, ['after_id' => null])->assertOk()->assertJsonPath('data.sort_order', 1);
        $this->assertSame('C A B', $level(null));
        $put($a, ['after_id' => $b->id])->assertOk();
        $this->assertSame('C B A', $level(null));
        $put($c, ['parent_id' => $a->id, 'after_id' => $k->id])->assertOk();
        $this->assertSame(['B A', 'K C'], [$level(null), $level($a->id)]);
        $put($b, ['after_id' => $k->id])->assertStatus(422)->assertJsonValidationErrors(['after_id']);
        $put($b, ['after_id' => $b->id])->assertStatus(422)->assertJsonValidationErrors(['after_id']);
    }

    /**
     * @description Before a category is switched off: how many goods leave the e-shop with it.
     * @input Clothes > Shirts, Sale; goods in Shirts, in Shirts and Sale, one switched off, in Sale; GET for Clothes, Sale and an unknown one;
     *   without the permission.
     * @output 1 and 1; 404; 403.
     */
    public function test_goods_only_here(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $clothes = $this->category(['name' => 'Clothes']);
        $shirts = $this->category(['name' => 'Shirts', 'parent_id' => $clothes->id]);
        $sale = $this->category(['name' => 'Sale']);
        $this->product(['category_id' => $shirts->id]);
        $this->product(['category_id' => $shirts->id])->categories()->attach($sale->id);
        $this->product(['category_id' => $shirts->id, 'is_active' => false]);
        $this->product(['category_id' => $sale->id]);

        $this->getJson("/api/shop/categories/{$clothes->id}/goods-only-here")->assertOk()->assertJsonPath('data.goods', 1);
        $this->getJson("/api/shop/categories/{$sale->id}/goods-only-here")->assertOk()->assertJsonPath('data.goods', 1);
        $this->getJson('/api/shop/categories/999/goods-only-here')->assertNotFound();
        $this->signIn($this->user());
        $this->getJson("/api/shop/categories/{$sale->id}/goods-only-here")->assertForbidden();
    }

    /**
     * @description Repeated addresses are numbered before they become unique.
     * @input The rule removed; 'tea' twice on different levels and 'tea-2'; the migration again.
     * @output tea, tea-3, tea-2.
     */
    public function test_migration_numbers_repeated_addresses(): void
    {
        $migration = require base_path('app/Apps/Shop/Database/Migrations/2026_12_25_000004_shop_category_addresses.php');
        $migration->down();
        $first = $this->category(['name' => 'Tea', 'slug' => 'tea']);
        $second = $this->category(['name' => 'Tea', 'slug' => 'tea', 'parent_id' => $first->id]);
        $third = $this->category(['name' => 'Tea 2', 'slug' => 'tea-2']);
        $migration->up();
        $this->assertSame(['tea', 'tea-3', 'tea-2'], [$first->fresh()->slug, $second->fresh()->slug, $third->fresh()->slug]);
    }

    /**
     * @description A category with subcategories or products cannot be deleted; an empty one can.
     * @input Parent P with child K; category Q with a product; empty E; /999; failing DELETE.
     * @output 422 "contains subcategories"; 422 "has assigned products"; 204; 404; 500.
     */
    public function test_destroy(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $parent = $this->category(['name' => 'P']);
        $this->category(['name' => 'K', 'parent_id' => $parent->id]);
        $withProduct = $this->category(['name' => 'Q']);
        $this->product(['category_id' => $withProduct->id]);
        $empty = $this->category(['name' => 'E']);
        $other = $this->category(['name' => 'F']);

        $this->deleteJson("/api/shop/categories/{$parent->id}")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'contains subcategories'));
        $this->deleteJson("/api/shop/categories/{$withProduct->id}")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'has assigned products'));
        $this->deleteJson("/api/shop/categories/{$empty->id}")->assertNoContent();
        $this->assertNull(ShopCategory::find($empty->id));
        $this->assertShopLog('delete', 'Deleted category: E');
        $this->deleteJson('/api/shop/categories/999')->assertStatus(404);

        $this->failOn('shop_categories', 'DELETE');
        $this->deleteJson("/api/shop/categories/{$other->id}")->assertStatus(500)->assertJson(['message' => 'Deletion failed.']);
    }
}
