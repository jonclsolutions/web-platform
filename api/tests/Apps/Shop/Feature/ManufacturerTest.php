<?php

/**
 * @file ManufacturerTest.php
 * @path api/tests/Apps/Shop/Feature/ManufacturerTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Safety data of the goods (Regulation (EU) 2023/988): manufacturers, the responsible person in the EU, the data of a
 *   product in the admin and on the e-shop, the notification about goods without them.
 * @dependencies Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopManufacturer;
use App\Apps\Shop\Models\ShopProduct;
use Illuminate\Support\Facades\Storage;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/manufacturers and the safety data of the products.
 */
class ManufacturerTest extends TestCase
{
    use ShopFixtures;

    /** @var string[] */
    private const ALL = ['shop-products-view', 'shop-products-create', 'shop-products-update', 'shop-products-delete', 'shop-delete-permanently'];

    /** @var array<string, mixed> A manufacturer outside the EU with its responsible person. */
    private const OUTSIDE = [
        'name' => 'Lamp Works Ltd', 'address' => '1 Long Road, London', 'contact' => 'https://lamps.example/contact', 'outside_eu' => '1',
        'eu_person_name' => 'Dovoz s.r.o.', 'eu_person_address' => 'Krátká 2, 110 00 Praha', 'eu_person_contact' => 'dovoz@example.cz', 'notes' => 'internal',
    ];

    /**
     * @description Record: required data, the responsible person only outside the EU, permissions, filter, history of the actions.
     * @input A manufacturer outside the EU without / with the person; moved to the EU; bad contacts; a user who may only view.
     * @output 422 of the missing fields; saved; the person removed; 422; 403.
     */
    public function test_record(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $this->postJson('/api/shop/manufacturers', [])->assertStatus(422)->assertJsonValidationErrors(['name', 'address', 'contact', 'outside_eu']);
        $this->postJson('/api/shop/manufacturers', array_diff_key(self::OUTSIDE, array_flip(['eu_person_name', 'eu_person_address', 'eu_person_contact'])))
            ->assertStatus(422)->assertJsonValidationErrors(['eu_person_name', 'eu_person_address', 'eu_person_contact']);
        foreach (['javascript:alert(1)', 'www.lamps.example', 'nobody', ['a']] as $contact) {
            $this->postJson('/api/shop/manufacturers', ['contact' => $contact] + self::OUTSIDE)->assertStatus(422)->assertJsonValidationErrors(['contact']);
        }
        $id = $this->postJson('/api/shop/manufacturers', self::OUTSIDE)->assertCreated()->assertJsonPath('data.outside_eu', true)->assertJsonPath('data.eu_person_name', 'Dovoz s.r.o.')->json('data.id');
        $this->assertShopLog('create', 'Created manufacturer: Lamp Works Ltd');
        ShopManufacturer::create(['name' => 'Alfa', 'address' => 'Dlouhá 1, Praha', 'contact' => 'info@alfa.cz']);

        $names = fn (string $q = '') => array_column($this->getJson("/api/shop/manufacturers?{$q}")->assertOk()->json('data'), 'name');
        $this->assertSame(['Alfa', 'Lamp Works Ltd'], $names());
        $this->assertSame(['Lamp Works Ltd'], $names('search=dovoz'));
        $this->assertCount(2, $names('no_pagination=1'));

        $this->putJson("/api/shop/manufacturers/{$id}", ['outside_eu' => '0'] + self::OUTSIDE)->assertOk()->assertJsonPath('data.eu_person_name', null);
        $this->assertNull(ShopManufacturer::find($id)->eu_person_contact);

        $this->signIn($this->userWith(['shop-products-view']));
        $this->getJson("/api/shop/manufacturers/{$id}")->assertOk();
        $this->postJson('/api/shop/manufacturers', self::OUTSIDE)->assertForbidden();
        $this->putJson("/api/shop/manufacturers/{$id}", self::OUTSIDE)->assertForbidden();
        $this->deleteJson("/api/shop/manufacturers/{$id}")->assertForbidden();
    }

    /**
     * @description A manufacturer of some goods stays, also when the goods are in the trash; the others go through the trash.
     * @input Used by a product; the product in the trash; free; restored; the trash emptied.
     * @output 422 SHOP_MANUFACTURER_USED ×2; 204 and restored; gone for good.
     */
    public function test_delete(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $maker = ShopManufacturer::create(['outside_eu' => true] + self::OUTSIDE);
        $product = $this->product(['manufacturer_id' => $maker->id]);
        $url = "/api/shop/manufacturers/{$maker->id}";
        $this->deleteJson($url)->assertStatus(422)->assertJsonPath('error_code', 'SHOP_MANUFACTURER_USED');
        $product->delete();
        $this->permanently("{$url}?force_delete=1")->assertStatus(422);
        $product->forceDelete();
        $this->deleteJson($url)->assertNoContent();
        $this->assertSoftDeleted($maker);
        $this->postJson("{$url}/restore")->assertOk()->assertJsonPath('data.deleted_at', null);
        $this->deleteJson($url)->assertNoContent();
        $this->permanently('/api/shop/manufacturers/force-delete-all')->assertNoContent();
        $this->assertSame(0, ShopManufacturer::withTrashed()->count());
    }

    /**
     * @description The data of a product: saved, cleared, shown to the admin and - without the internal ones - on the e-shop.
     * @input PUT with a manufacturer, type and warnings (with HTML); the public detail; an empty manufacturer; one from the trash.
     * @output Saved as plain text; the public detail without IDs, notes and the exemption; null; 422.
     */
    public function test_product_data(): void
    {
        Storage::fake('public');
        $this->signIn($this->userWith(self::ALL));
        $maker = ShopManufacturer::create(['outside_eu' => true] + self::OUTSIDE);
        $product = $this->product();
        $save = fn (array $data) => $this->putJson("/api/shop/products/{$product->id}", $data + [
            'name' => 'Lamp', 'prices' => ['vat_rate' => 21, 'price_eur_without_vat' => 100, 'price_eur_with_vat' => 121], 'is_active' => true,
        ]);
        $save(['manufacturer_id' => $maker->id, 'model_type' => 'L-100', 'safety_info' => '<b>Not for children</b>'])->assertOk()
            ->assertJsonPath('data.manufacturer.name', 'Lamp Works Ltd')->assertJsonPath('data.safety_info', 'Not for children')->assertJsonPath('data.gpsr_exempt', false);

        $shown = $this->getJson("/api/shop/public/products/{$product->id}")->assertOk()->json('data');
        $this->assertSame(['L-100', 'Not for children'], [$shown['model_type'], $shown['safety_info']]);
        $this->assertEqualsCanonicalizing(['name', 'address', 'contact', 'eu_person_name', 'eu_person_address', 'eu_person_contact'], array_keys($shown['manufacturer']));
        $this->assertArrayNotHasKey('gpsr_exempt', $shown);
        $this->assertArrayNotHasKey('manufacturer_id', $shown);

        $save(['manufacturer_id' => ''])->assertOk()->assertJsonPath('data.manufacturer', null);
        $maker->delete();
        $save(['manufacturer_id' => $maker->id])->assertStatus(422)->assertJsonValidationErrors(['manufacturer_id']);
    }

    /**
     * @description The menu counts goods for sale without a manufacturer and its link shows the same goods.
     * @input Four products: without a manufacturer, with one, exempt, inactive.
     * @output 1 in the notification and in the list of the preset.
     */
    public function test_goods_without_the_data_are_reported(): void
    {
        $maker = ShopManufacturer::create(['name' => 'Alfa', 'address' => 'Dlouhá 1, Praha', 'contact' => 'info@alfa.cz']);
        $missing = $this->product();
        $this->product(['manufacturer_id' => $maker->id]);
        $this->product(['gpsr_exempt' => true]);
        $this->product()->update(['is_active' => false]);

        $this->assertSame([$missing->id], ShopProduct::withoutSafetyData()->pluck('id')->all());
        $this->signIn($this->userWith(['shop-products-view']));
        $this->assertSame([$missing->id], array_column($this->getJson('/api/shop/products?preset=without_safety_data')->assertOk()->json('data'), 'id'));
        $this->assertSame([$missing->id], array_column($this->getJson('/api/shop/products?preset=without_safety_data&supplier_id=')->json('data'), 'id'));
    }
}
