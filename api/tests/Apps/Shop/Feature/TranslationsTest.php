<?php

/**
 * @file TranslationsTest.php
 * @path tests/Apps/Shop/Feature/TranslationsTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Tests of the texts of the goods, categories and methods in the other languages of the e-shop.
 * @dependencies ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopOrderConfirmation;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\ShopApp;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description `translations` of the records and `lang` of the public API.
 */
class TranslationsTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /**
     * @description Languages of the e-shop: English shown, German being prepared.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $file = storage_path('app/public/translations/languages.json');
        File::ensureDirectoryExists(dirname($file));
        File::put($file, json_encode([
            'languages' => [['code' => 'cz', 'name' => 'Čeština'], ['code' => 'en', 'name' => 'English'], ['code' => 'de', 'name' => 'Deutsch']],
            'modules'   => ['shop' => [['code' => 'cz', 'active' => true], ['code' => 'en', 'active' => true], ['code' => 'de', 'active' => false]]],
        ]));
    }

    /**
     * @description The administrator stores the texts; the customer gets them in his language, what is not translated in Czech.
     * @input A product and a variant with English and German texts (HTML, an unknown language), a category; the lists and the detail with lang en, de (not
     *   shown), xx and without it.
     * @output clean texts, the unknown language dropped; English names, the Czech description; Czech for the others; no `translations` in public;
     *   the search and the sorting work with the English names; a too long text and an unknown field refused.
     */
    public function test_goods_in_the_language_of_the_customer(): void
    {
        $this->signIn($this->userWith(['shop-products-view', 'shop-products-create', 'shop-products-update', 'shop-categories-view', 'shop-categories-update']));
        $category = $this->category(['name' => 'Hrnky']);
        $this->putJson("/api/shop/categories/{$category->id}", ['name' => 'Hrnky', 'parent_id' => null, 'translations' => ['name' => ['en' => 'Mugs']]])->assertOk()->assertJsonPath('data.translations.name.en', 'Mugs');
        $red = $this->postJson('/api/shop/attributes', ['name' => 'Barva', 'translations' => ['name' => ['en' => 'Colour']], 'values' => [['name' => 'Červená']]])->assertCreated()->json('data.values.0.id');
        $body = ['name' => 'Hrnek', 'description' => 'Velký', 'sku' => 'H-1', 'category_id' => $category->id, 'category_ids' => [$category->id], 'is_active' => true, 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 121],
            'translations' => ['name' => ['en' => ' <b>Zoo</b>  mug ', 'de' => 'Tasse', 'xx' => 'X']],
            'variants' => [['variant_name' => 'Červený', 'attribute_value_ids' => [$red], 'sku_variant' => 'H-1-R', 'stock_quantity' => 3, 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 121], 'translations' => ['variant_name' => ['en' => 'Red']]]]];
        $id = $this->postJson('/api/shop/products', $body)->assertCreated()->json('data.id');
        $this->assertSame(['name' => ['en' => 'Zoo mug', 'de' => 'Tasse']], ShopProduct::find($id)->translations);
        $lamp = $this->product(['name' => 'Aaa', 'category_id' => $category->id, 'translations' => ['name' => ['en' => 'Lamp']]]);

        $detail = $this->getJson("/api/shop/public/products/{$id}?lang=en")->assertOk()->assertJsonPath('data.name', 'Zoo mug')->assertJsonPath('data.description', 'Velký')
            ->assertJsonPath('data.category.name', 'Mugs')->assertJsonPath('data.categories.0.name', 'Mugs')->assertJsonPath('data.variants.0.variant_name', 'Red')->assertJsonPath('data.variants.0.options.0', ['value_id' => $red, 'attribute_id' => 1, 'attribute' => 'Colour', 'value' => 'Červená']);
        $this->assertStringNotContainsString('translations', $detail->getContent());
        foreach (['', '?lang=de', '?lang=xx'] as $query) {
            $this->getJson("/api/shop/public/products/{$id}{$query}")->assertJsonPath('data.name', 'Hrnek')->assertJsonPath('data.variants.0.variant_name', 'Červený');
        }
        $this->getJson('/api/shop/public/categories?lang=en')->assertJsonPath('data.0.name', 'Mugs');
        $ids = fn (string $query) => array_column($this->getJson("/api/shop/public/products?{$query}")->assertOk()->json('data'), 'id');
        $this->assertSame([$id], $ids('lang=en&search=zoo'));
        $this->assertSame([], $ids('search=zoo'));
        $this->assertSame([$lamp->id, $id], $ids('lang=en&sort_by=name&sort_direction=asc'));
        $this->assertSame([$id], array_column($this->getJson('/api/shop/products?search=tasse')->json('data'), 'id'));

        $this->putJson("/api/shop/products/{$id}", ['translations' => ['name' => ['en' => str_repeat('x', 201)]]] + $body)->assertStatus(422);
        $this->putJson("/api/shop/products/{$id}", ['translations' => ['sku' => ['en' => 'x']]] + $body)->assertStatus(422);
        // A form without the texts keeps them, emptied ones go.
        unset($body['translations'], $body['variants']);
        $this->putJson("/api/shop/products/{$id}", $body)->assertOk()->assertJsonPath('data.translations.name.en', 'Zoo mug');
        $this->putJson("/api/shop/products/{$id}", $body + ['translations' => ['name' => ['en' => '', 'de' => '']]])->assertOk();
        $this->assertNull(ShopProduct::find($id)->translations);
    }

    /**
     * @description An English order: the cart, the methods, the e-mail and the page of the order are English, the shop keeps the Czech names.
     * @input Quote with lang en; order with lang en of a mug and of a pen that is not translated; methods with English names.
     * @output names in the quote; product_name Czech, buyer_product_name English (null for the pen); English names in the e-mail and on the page.
     */
    public function test_order_in_another_language(): void
    {
        Mail::fake();
        $this->fakeCaptcha();
        $mug = $this->product(['name' => 'Hrnek', 'stock_quantity' => 5, 'translations' => ['name' => ['en' => 'Mug']]]);
        $variant = $this->variant($mug, ['variant_name' => 'Červený', 'stock_quantity' => 5, 'translations' => ['variant_name' => ['en' => 'Red']]]);
        $pen = $this->product(['name' => 'Pero', 'stock_quantity' => 5]);
        $payment = $this->paymentMethod(['name' => 'Převod', 'translations' => ['name' => ['en' => 'Bank transfer EN']]]);
        $shipping = $this->shippingMethod(['name' => 'Kurýr', 'translations' => ['name' => ['en' => 'Courier']]]);
        $items = [['product_id' => $mug->id, 'product_variant_id' => $variant->id, 'quantity' => 1], ['product_id' => $pen->id, 'quantity' => 1]];
        $this->postJson('/api/shop/checkout/quote', ['items' => $items, 'lang' => 'en'])->assertOk()->assertJsonPath('data.lines.0.product_name', 'Mug')->assertJsonPath('data.lines.0.variant_name', 'Red')->assertJsonPath('data.lines.1.product_name', 'Pero');
        $this->getJson('/api/shop/public/shipping-methods?lang=en')->assertJsonPath('data.0.name', 'Courier');
        $this->getJson('/api/shop/public/payment-methods?lang=en')->assertJsonPath('data.0.name', 'Bank transfer EN');

        $body = ['email' => 'eva@example.com', 'first_name' => 'Eva', 'last_name' => 'Nová', 'phone' => '777111222', 'address' => 'Main 1', 'city' => 'Praha', 'postal_code' => '11000', 'country' => 'CZ',
            'payment_method_id' => $payment->id, 'shipping_method_id' => $shipping->id, 'items' => $items, 'terms_accepted' => true, 'lang' => 'en'];
        $number = $this->postJson('/api/shop/checkout/create-order', $body + $this->captcha() + ['total_amount' => $this->shownTotal($body)])->assertCreated()->json('data.order_number');
        $order = ShopOrder::where('order_number', $number)->firstOrFail();

        $this->assertSame([['Hrnek', 'Mug', 'Red'], ['Pero', null, null]], $order->items()->orderBy('id')->get()->map(fn ($i) => [$i->product_name, $i->buyer_product_name, $i->buyer_variant_name])->all());
        $html = (new ShopOrderConfirmation(ShopOrder::find($order->id)))->render();
        foreach (['Mug – Red', 'Pero', 'Courier', 'Bank transfer EN'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('Hrnek', $html);
        $this->postJson("/api/shop/public/orders/{$order->order_number}", ['key' => $order->accessKey()])->assertOk()->assertJsonPath('data.items.0.name', 'Mug')->assertJsonPath('data.items.0.variant', 'Red')->assertJsonPath('data.shipping_method', 'Courier');
    }

    /**
     * @description What is missing: the preset of the list and the notification with the languages; a deleted language takes its texts away.
     * @input Goods on sale: fully translated, without the English description, not translated, not on sale; the language en deleted.
     * @output two goods; count 2, languages en 2, preparing de 3; only the German text stays
     */
    public function test_missing_and_deleted_texts(): void
    {
        $this->product(['name' => 'Hotovo', 'translations' => ['name' => ['en' => 'Done', 'de' => 'Fertig']]]);
        $part = $this->product(['name' => 'Část', 'description' => 'Popis', 'translations' => ['name' => ['en' => 'Part']]]);
        $none = $this->product(['name' => 'Nic']);
        $this->product(['name' => 'Vypnuto'])->update(['is_active' => false]);
        $this->signIn($this->userWith(['view-eshop', 'shop-products-view', 'shop-products-update']));
        $this->assertEqualsCanonicalizing([$part->id, $none->id], array_column($this->getJson('/api/shop/products?preset=untranslated')->assertOk()->json('data'), 'id'));
        $kind = collect($this->getJson('/api/core/notifications')->json('data.kinds'))->firstWhere('kind', 'shop_products_untranslated');
        $this->assertSame([2, ['en' => 2], ['de' => 2]], [$kind['count'], $kind['languages'], $kind['preparing']]);

        (new ShopApp())->languageDeleted('en');
        $this->assertSame([['name' => ['de' => 'Fertig']], null], [ShopProduct::where('name', 'Hotovo')->first()->translations, $part->fresh()->translations]);
    }
}
