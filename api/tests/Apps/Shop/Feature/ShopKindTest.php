<?php

/**
 * @file ShopKindTest.php
 * @path api/tests/Apps/Shop/Feature/ShopKindTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Kind of the e-shop: parts that can be switched off (menu, endpoints, manual, what still uses them), goods made by the shop itself and a seller
 *   who is no VAT payer (catalogue, cart, order, e-mail, order entered in the administration).
 * @dependencies Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopOrderConfirmation;
use App\Apps\Shop\Models\ShopManufacturer;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopPurchaseOrder;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopFeatures;
use App\Models\Legal\SiteSetting;
use App\Support\KnowledgeBase\KnowledgeBase;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/settings/kind and what follows from it.
 */
class ShopKindTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /** @var string Endpoint of the page. */
    private const URL = '/api/shop/settings/kind';

    /** @var string[] */
    private const ALL = [
        'view-eshop', 'shop-sales-settings-view', 'shop-sales-settings-update', 'shop-products-view', 'shop-products-create', 'shop-products-update', 'shop-orders-view', 'shop-orders-create',
        'shop-orders-update', 'shop-suppliers-view', 'shop-purchases-view', 'shop-stock-view', 'shop-coupons-view',
    ];

    /**
     * @description The company profile a customer sees as the manufacturer.
     * @return SiteSetting
     */
    private function company(): SiteSetting
    {
        $profile = SiteSetting::first() ?? new SiteSetting();
        $profile->fill(['company_name' => 'Jana Nová', 'address' => 'Lipová 1, 602 00 Brno', 'contact_email' => 'jana@example.cz'])->save();

        return $profile;
    }

    /**
     * @description The page: what is on, the ready kinds, permissions, input.
     * @input Nothing stored; a maker; an unknown part; a user who may only view; without a permission.
     * @output Everything on but the parts that start off; saved, logged and answered; 422; 403 ×2.
     */
    public function test_page(): void
    {
        $this->company();
        $this->signIn($this->userWith(self::ALL));
        $json = $this->getJson(self::URL)->assertOk()->assertJsonPath('data.vat_payer', true)->json('data');
        $this->assertSame(array_keys(ShopFeatures::PAGES), array_column($json['features'], 'key'));
        $this->assertSame(ShopFeatures::OFF_AT_FIRST, array_values(array_column(array_filter($json['features'], fn ($part) => !$part['on']), 'key')));
        foreach ($json['presets'] as $parts) {
            $this->assertSame([], array_diff($parts, array_keys(ShopFeatures::PAGES)));
        }

        $off = array_values(array_diff(array_keys(ShopFeatures::PAGES), ShopFeatures::PRESETS['maker']));
        $saved = $this->putJson(self::URL, ['off' => $off, 'vat_payer' => false])->assertOk()->assertJsonPath('data.vat_payer', false)->json('data.features');
        $this->assertSame(ShopFeatures::PRESETS['maker'], array_values(array_column(array_filter($saved, fn ($part) => $part['on']), 'key')));
        $this->assertShopLog('update', 'no VAT payer');

        foreach ([['off' => ['orders'], 'vat_payer' => true], ['vat_payer' => true], ['off' => [], 'vat_payer' => 'x'], ['off' => 'stock', 'vat_payer' => true]] as $bad) {
            $this->putJson(self::URL, $bad)->assertStatus(422);
        }
        $this->putJson(self::URL, ['off' => [], 'vat_payer' => true])->assertOk();
        $this->assertSame([], ShopFeatures::offPages());

        $this->signIn($this->userWith(['view-eshop', 'shop-sales-settings-view']));
        $this->getJson(self::URL)->assertOk();
        $this->putJson(self::URL, ['off' => [], 'vat_payer' => true])->assertForbidden();
        $this->signIn($this->userWith(['view-eshop']));
        $this->getJson(self::URL)->assertForbidden();
    }

    /**
     * @description A part that is off: the session tells the menu, the endpoints answer 404 and the manual leaves its pages out; the rest works.
     * @input Suppliers and stock off, then on again.
     * @output Their pages in the session; 404 ×5, products and coupons 200; no manual pages; everything back.
     */
    public function test_switched_off_part(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $manual = fn () => array_values(array_filter(array_keys(KnowledgeBase::decode(app_path('Apps/Shop/Resources/knowledge-base/cz.json'))['pages']), fn ($id) => $this->getJson("/api/knowledge-base/pages/{$id}")->isOk()));
        $this->assertContains('shop-suppliers', $manual());
        $this->putJson(self::URL, ['off' => ['suppliers', 'stock'], 'vat_payer' => true])->assertOk();

        $this->assertSame(['shop' => ['suppliers', 'purchase-orders', 'stock', 'stock-movements', 'stocktakes', 'warehouses']], \App\Support\Apps\AppRegistry::switchedOffPages());
        foreach (['suppliers', 'purchase-orders', 'stock', 'stock/movements', 'stocktakes'] as $path) {
            $this->getJson("/api/shop/{$path}")->assertNotFound();
        }
        $this->getJson('/api/shop/products')->assertOk();
        $this->getJson('/api/shop/coupons')->assertOk();
        $this->assertSame([], array_intersect(['shop-suppliers', 'shop-purchase-orders', 'shop-stock', 'shop-stock-movements', 'shop-stocktakes'], $manual()));
        $this->assertContains('coupons', $manual());

        $this->putJson(self::URL, ['off' => [], 'vat_payer' => true])->assertOk();
        $this->getJson('/api/shop/suppliers')->assertOk();
        $this->assertContains('shop-suppliers', $manual());
    }

    /**
     * @description A part something depends on stays on; coupons only stop working.
     * @input A product with variants; an open purchase order; a product of another manufacturer; a coupon at the checkout.
     * @output 422 with what uses it ×3; the coupon is no more offered nor accepted.
     */
    public function test_used_part_stays_on(): void
    {
        $this->company();
        $this->signIn($this->userWith(self::ALL));
        $this->variant($product = $this->product());
        $product->update(['manufacturer_id' => ShopManufacturer::create(['name' => 'Alfa', 'address' => 'Dlouhá 1, Praha', 'contact' => 'info@alfa.cz'])->id]);
        ShopPurchaseOrder::forceCreate(['number' => 'N-1', 'supplier_id' => $this->supplier()->id, 'supplier_name' => 'Velkoobchod', 'status' => ShopPurchaseOrder::OPEN[0]]);
        foreach (['variants', 'suppliers', 'manufacturers'] as $part) {
            $this->putJson(self::URL, ['off' => [$part], 'vat_payer' => true])->assertStatus(422)->assertJsonPath('error_code', 'SHOP_FEATURE_USED')->assertJsonPath("used.{$part}", 1);
        }
        $this->assertNull(ShopSiteSetting::first()?->switched_off);

        $coupon = $this->coupon();
        $this->putJson(self::URL, ['off' => ['coupons'], 'vat_payer' => true])->assertOk();
        $this->getJson('/api/shop/public/settings')->assertJsonPath('data.coupons', false);
        $quote = $this->postJson('/api/shop/checkout/quote', ['items' => [['product_id' => $this->product()->id, 'quantity' => 1]], 'coupon_code' => $coupon->code])->assertOk()->json('data');
        $this->assertEquals(0, $quote['totals']['discount_amount']);
        $this->getJson('/api/shop/orders/form-options')->assertOk()->assertJsonPath('data.coupons', []);
    }

    /**
     * @description Goods made by the shop: the company profile is their manufacturer and stays the same as the profile.
     * @input Manufacturers off without a complete profile; with it, one product without a manufacturer and one the regulation does not apply to; a new product; the address
     *   changed; an edit of the record itself.
     * @output 422 SHOP_COMPANY_INCOMPLETE and nothing saved; the shop is the manufacturer of the first and of the new one; the new address with the goods; 422.
     */
    public function test_goods_made_by_the_shop(): void
    {
        $this->signIn($this->userWith(self::ALL));
        SiteSetting::query()->delete();
        [$own, $exempt] = [$this->product(['manufacturer_id' => null]), $this->product(['manufacturer_id' => null, 'gpsr_exempt' => true])];
        $off = ['off' => ['manufacturers'], 'vat_payer' => true];
        $this->putJson(self::URL, $off)->assertStatus(422)->assertJsonPath('error_code', 'SHOP_COMPANY_INCOMPLETE');
        $this->assertTrue(ShopFeatures::on(ShopFeatures::MANUFACTURERS));

        $company = $this->company();
        $this->putJson(self::URL, $off)->assertOk();
        $this->assertSame('Jana Nová', $own->fresh()->manufacturer->name);
        $this->assertNull($exempt->fresh()->manufacturer_id);

        $id = $this->postJson('/api/shop/products', ['name' => 'Hrnek', 'sku' => 'H-1', 'category_id' => $this->category()->id, 'stock_quantity' => 3, 'is_active' => true,
            'prices' => ['vat_rate' => 21, 'price_eur_without_vat' => 10, 'price_eur_with_vat' => 12.1]])->assertCreated()->json('data.id');
        $this->assertTrue(ShopProduct::find($id)->manufacturer->is_own);
        $this->assertSame(1, ShopManufacturer::where('is_own', true)->count());

        $company->update(['address' => 'Nová 5, 602 00 Brno']);
        $this->getJson("/api/shop/public/products/{$id}")->assertOk()->assertJsonPath('data.manufacturer.address', 'Nová 5, 602 00 Brno');
        $maker = ShopManufacturer::where('is_own', true)->value('id');
        $this->putJson("/api/shop/manufacturers/{$maker}", [])->assertNotFound();
        $this->putJson(self::URL, ['off' => [], 'vat_payer' => true])->assertOk();
        $this->putJson("/api/shop/manufacturers/{$maker}", ['name' => 'Jiná firma', 'address' => 'Nová 1, 110 00 Praha', 'contact' => 'x@example.cz', 'outside_eu' => '0'])
            ->assertStatus(422)->assertJsonPath('error_code', 'SHOP_MANUFACTURER_OWN');
    }

    /**
     * @description A seller who is no VAT payer: no VAT in the catalogue, the cart, the order and its e-mail; the price is the same. An order remembers how it was
     *   sold - also after the seller became a payer.
     * @input Goods for 121 EUR; an order in the e-shop; one from the administration; the seller becomes a payer; the first order is edited.
     * @output vat_rate 0 and no price without VAT; empty `vat`; tax 0, `without_vat`; the e-mail without "DPH"; OSS refused; the edited order still without VAT, a new one with it.
     */
    public function test_seller_without_vat(): void
    {
        $this->fakeCaptcha();
        $this->signIn($this->userWith(self::ALL));
        ShopSiteSetting::create(['is_shop_active' => true, 'oss_enabled' => true]);
        $product = $this->product(['name' => 'Hrnek', 'stock_quantity' => 20]);
        [$payment, $shipping] = [$this->paymentMethod(), $this->shippingMethod()];
        $this->putJson(self::URL, ['off' => [], 'vat_payer' => false])->assertOk();
        $this->assertFalse(ShopSiteSetting::first()->oss_enabled);
        $this->putJson('/api/shop/settings/sales', ['currencies' => ['EUR'], 'default_currency' => 'EUR', 'oss_enabled' => true])->assertStatus(422)->assertJsonValidationErrors(['oss_enabled']);

        $this->getJson('/api/shop/public/settings')->assertJsonPath('data.vat_payer', false);
        $prices = $this->getJson("/api/shop/public/products/{$product->id}")->assertOk()->json('data.prices');
        $this->assertEquals([121, 0, null], [$prices['price_with_vat'], $prices['vat_rate'], $prices['price_without_vat']]);

        $items = [['product_id' => $product->id, 'quantity' => 1]];
        $body = ['items' => $items, 'payment_method_id' => $payment->id, 'shipping_method_id' => $shipping->id, 'country' => 'CZ'];
        $quote = $this->postJson('/api/shop/checkout/quote', $body)->assertOk()->assertJsonPath('data.vat', [])->json('data');
        $this->assertEquals([126, 0], [$quote['totals']['final_amount'], $quote['lines'][0]['vat_rate'] ?? $quote['items'][0]['vat_rate'] ?? 0]);
        $this->postJson('/api/shop/checkout/create-order', $body + ['email' => 'jan@example.com', 'first_name' => 'Jan', 'last_name' => 'Novak', 'phone' => '777111222', 'address' => 'Main 1',
            'city' => 'Praha', 'postal_code' => '11000', 'terms_accepted' => true, 'total_amount' => 126] + $this->captcha())->assertCreated();
        $order = ShopOrder::sole();
        $this->assertTrue($order->without_vat);
        $this->assertEquals([126, 0, 0], [$order->final_amount, $order->tax_amount, $order->items->first()->vat_rate]);
        $this->assertSame([], $order->vatByRate());
        $html = (new ShopOrderConfirmation($order))->render();
        $this->assertStringContainsString('Celkem k úhradě', $html);
        $this->assertStringNotContainsString('DPH', $html);

        // The seller registered for VAT: the earlier order stays, a new one has VAT.
        $this->putJson(self::URL, ['off' => [], 'vat_payer' => true])->assertOk();
        $this->putJson("/api/shop/orders/{$order->id}", ['items' => [['id' => $order->items->first()->id, 'product_id' => $product->id, 'quantity' => 2, 'unit_price' => 121]]])->assertOk()
            ->assertJsonPath('data.without_vat', true)->assertJsonPath('data.vat', []);
        $this->assertEquals([247, 0], [$order->fresh()->final_amount, $order->fresh()->tax_amount]);
        $new = $this->postJson('/api/shop/orders', ['email' => 'eva@example.com', 'first_name' => 'Eva', 'last_name' => 'Nová', 'phone' => '777111222', 'status' => 'pending', 'payment_status' => 'pending',
            'shipping_address' => 'Main 1', 'shipping_city' => 'Praha', 'shipping_postal_code' => '11000', 'shipping_country' => 'CZ', 'payment_method_id' => $payment->id, 'shipping_method_id' => $shipping->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 121]]])->assertCreated()->json('data');
        $this->assertFalse($new['without_vat']);
        $this->assertGreaterThan(0, $new['tax_amount']);
    }
}
