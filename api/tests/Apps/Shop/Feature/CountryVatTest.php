<?php

/**
 * @file CountryVatTest.php
 * @path tests/Apps/Shop/Feature/CountryVatTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Sale to the EU with the VAT of the country of the customer (One Stop Shop): settings and rates, cart,
 *   order, edited order, the overview of the sales abroad and the countries of the shipping methods.
 * @dependencies
 * - tests/Apps/Shop/Support/ShopFixtures.php, tests/Support/CommonFixtures.php
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\CountryVat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description The price the customer pays is the same in every country, only the VAT inside it differs.
 */
class CountryVatTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /**
     * @description Switches the VAT by country on.
     * @param array<string, array<string, mixed>> $rates Own rates by country.
     * @return void
     */
    private function oss(array $rates = []): void
    {
        ShopSiteSetting::query()->delete();
        ShopSiteSetting::create(['is_shop_active' => true, 'oss_enabled' => true, 'vat_rates' => $rates]);
    }

    /**
     * @description The administrator switches the VAT by country on and fills in the rates; without own rates the standard
     *   ones apply. Only the other member states and sane rates are accepted.
     * @input nothing set; PUT oss_enabled with SK 23 / 19 / 5; rates of CZ, of CH; 80 %.
     * @output off, 26 countries, FI 25.5; saved, the others standard, log "VAT by country"; 422 ×3.
     */
    public function test_settings(): void
    {
        $this->signIn($this->userWith(['view-eshop', 'shop-sales-settings-view', 'shop-sales-settings-update']));
        $data = $this->getJson('/api/shop/settings/sales')->assertOk()->assertJsonPath('data.oss_enabled', false)->json('data');
        $this->assertCount(26, $data['vat_rates']);
        $this->assertEquals(['standard' => 25.5, 'reduced' => null, 'zero' => null], $data['vat_rates']['FI']);

        $save = fn (array $rates) => $this->putJson('/api/shop/settings/sales', ['currencies' => ['EUR'], 'default_currency' => 'EUR', 'oss_enabled' => true, 'vat_rates' => $rates]);
        $saved = $save(['SK' => ['standard' => 23, 'reduced' => 19, 'zero' => 5], 'DE' => ['standard' => '', 'reduced' => null]])->assertOk()->assertJsonPath('data.oss_enabled', true)->json('data.vat_rates');
        $this->assertEquals([['standard' => 23, 'reduced' => 19, 'zero' => 5], ['standard' => 19, 'reduced' => null, 'zero' => null]], [$saved['SK'], $saved['DE']]);
        $this->assertShopLog('update', 'VAT by country');
        $save(['CZ' => ['standard' => 21]])->assertStatus(422);
        $save(['CH' => ['standard' => 8]])->assertStatus(422);
        $save(['SK' => ['standard' => 80]])->assertStatus(422);
    }

    /**
     * @description The cart by the country: the same total, other VAT; an unfilled reduced rate is the standard one; a pickup
     *   in the shop and a switched off setting keep the Czech rates.
     * @input goods at 21 % (121 EUR), 12 % (112 EUR), 0 % (50 EUR); SK 23 / 19 / none, FI; store pickup; CZ; off.
     * @output SK rates 23, 19, 23 (goods without VAT 98.37), the same final amount; FI 25.5; Czech rates ×3.
     */
    public function test_cart(): void
    {
        $items = array_map(fn (array $price) => ['product_id' => $this->product([], $price)->id, 'quantity' => 1], [
            [], ['vat_rate' => 12, 'price_eur_with_vat' => 112, 'price_eur_without_vat' => 100], ['vat_rate' => 0, 'price_eur_with_vat' => 50, 'price_eur_without_vat' => 50],
        ]);
        $ppl = $this->shippingMethod(['countries' => ['CZ', 'SK', 'FI'], 'base_price' => 5]);
        $store = $this->shippingMethod(['code' => 'store', 'shipping_type' => 'store', 'base_price' => 0, 'countries' => ['CZ', 'SK']]);
        $quote = fn (string $country, ShopShippingMethod $method) => $this->postJson('/api/shop/checkout/quote', ['items' => $items, 'country' => $country, 'shipping_method_id' => $method->id])->assertOk()->json('data');
        $rates = fn (array $data) => array_column($data['lines'], 'vat_rate');

        $this->assertEquals([21, 12, 0], $rates($quote('SK', $ppl)));
        $this->oss(['SK' => ['standard' => 23, 'reduced' => 19]]);
        $home = $quote('CZ', $ppl);
        $slovak = $quote('SK', $ppl);
        $this->assertEquals([[21, 12, 0], [23, 19, 23]], [$rates($home), $rates($slovak)]);
        $this->assertSame($home['totals']['final_amount'], $slovak['totals']['final_amount']);
        $this->assertEquals(98.37, $slovak['lines'][0]['price_without_vat']);
        $this->assertEquals([23, 19], array_column($slovak['vat'], 'rate'));
        $this->assertGreaterThan($home['totals']['tax_amount'], $slovak['totals']['tax_amount']);
        $this->assertEquals([25.5, 25.5, 25.5], $rates($quote('FI', $ppl)));
        $this->assertEquals([21, 12, 0], $rates($quote('SK', $store)));
    }

    /**
     * @description The order keeps the country of its VAT and its rates; its edit changes them only when the delivery
     *   moves to another country, never when the settings or the catalogue change.
     * @input checkout to FI with the rate 25.5 sent back; setting off + note; new country CZ in the form (quote) and saved; CH from the storefront.
     * @output vat_country FI, line 25.5; unchanged; quote 21 % and the same final amount; stored CZ, 21; 422.
     */
    public function test_order(): void
    {
        Mail::fake();
        $this->fakeCaptcha();
        $this->oss();
        $product = $this->product();
        $ppl = $this->shippingMethod(['countries' => ['CZ', 'FI'], 'base_price' => 5]);
        $payment = $this->paymentMethod(['code' => 'bank_transfer_sepa']);
        $send = function (string $country) use ($product, $ppl, $payment) {
            $this->travel(61)->seconds();

            return $this->postJson('/api/shop/checkout/create-order', [
                'email' => 'jan@example.com', 'first_name' => 'Jan', 'last_name' => 'Novak', 'phone' => '777111222', 'address' => 'Main 1', 'city' => 'Helsinki', 'postal_code' => '00100',
                'country' => $country, 'items' => [['product_id' => $product->id, 'quantity' => 1, 'vat_rate' => 25.5]], 'terms_accepted' => true, 'total_amount' => 126,
                'shipping_method_id' => $ppl->id, 'payment_method_id' => $payment->id,
            ] + $this->captcha());
        };
        $send('CH')->assertStatus(422)->assertJsonValidationErrors(['country']);
        $order = ShopOrder::findOrFail($send('FI')->assertCreated()->assertJsonPath('data.vat_country', 'FI')->json('data.id'));
        $this->assertEquals([25.5, 25.6], [$order->items[0]->vat_rate, $order->tax_amount]);

        $this->signIn($this->userWith(['view-eshop', 'shop-orders-view', 'shop-orders-create', 'shop-orders-update']));
        ShopSiteSetting::query()->update(['oss_enabled' => false]);
        $edit = fn (array $body) => $this->putJson("/api/shop/orders/{$order->id}", $body)->assertOk();
        $edit(['notes' => 'x']);
        $this->assertEquals(['FI', 25.6], [$order->fresh()->vat_country, $order->fresh()->tax_amount]);

        $line = [['id' => $order->items[0]->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 121]];
        $quote = $this->postJson('/api/shop/orders/quote', ['order_id' => $order->id, 'items' => $line, 'shipping_country' => 'CZ', 'shipping_method_id' => $ppl->id, 'payment_method_id' => $payment->id])->assertOk()->json('data');
        $this->assertEquals([21, 126], [$quote['vat'][0]['rate'], $quote['totals']['final_amount']]);
        $edit(['shipping_country' => 'CZ']);
        $order = $order->fresh('items');
        $this->assertEquals(['CZ', 21, 126, 21.87], [$order->vat_country, $order->items[0]->vat_rate, $order->final_amount, $order->tax_amount]);
    }

    /**
     * @description An order entered by the administrator has the VAT of the country as well.
     * @input OSS on; quote and store for DE.
     * @output 19 %, vat_country DE.
     */
    public function test_order_of_the_administrator(): void
    {
        $this->oss();
        $this->signIn($this->userWith(['view-eshop', 'shop-orders-view', 'shop-orders-create', 'shop-orders-update']));
        $body = [
            'items' => [['product_id' => $this->product()->id, 'quantity' => 1, 'unit_price' => 119, 'vat_rate' => 21]],
            'shipping_method_id' => $this->shippingMethod()->id, 'payment_method_id' => $this->paymentMethod()->id, 'shipping_country' => 'DE',
        ];
        $this->assertEquals(19, $this->postJson('/api/shop/orders/quote', $body)->assertOk()->json('data.vat.0.rate'));
        $this->postJson('/api/shop/orders', $body + [
            'email' => 'eva@example.com', 'first_name' => 'Eva', 'last_name' => 'Nova', 'phone' => '777111222', 'status' => 'pending', 'payment_status' => 'pending',
            'shipping_address' => 'Str. 1', 'shipping_city' => 'Berlin', 'shipping_postal_code' => '10115',
        ])->assertCreated()->assertJsonPath('data.vat_country', 'DE')->assertJsonPath('data.items.0.vat_rate', fn ($rate) => (float) $rate === 19.0);
    }

    /**
     * @description Sales to the other member states without VAT by currency and year; cancelled orders, the Czech ones, the
     *   countries outside the EU and pickups in the shop do not count.
     * @input SK 121 (21 VAT) this year, SK 1210 CZK, DE 242 last year; canceled, CZ, CH, pickup.
     * @output this year EUR 100, CZK 1000; last year EUR 200; limit 10 000.
     */
    public function test_sales_abroad(): void
    {
        $customer = $this->customer();
        $sale = fn (array $over) => $this->order($customer, $over + ['status' => 'delivered', 'payment_status' => 'paid', 'shipping_country' => 'SK', 'final_amount' => 121, 'tax_amount' => 21]);
        $sale([]);
        $sale(['currency' => 'CZK', 'final_amount' => 1210, 'tax_amount' => 210]);
        ShopOrder::whereKey($sale(['shipping_country' => 'DE', 'final_amount' => 242, 'tax_amount' => 42])->id)->update(['created_at' => Carbon::now()->subYear()]);
        $sale(['status' => 'canceled']);
        $sale(['shipping_country' => 'CZ']);
        $sale(['shipping_country' => 'CH']);
        $sale(['shipping_method_id' => $this->shippingMethod(['code' => 'store', 'shipping_type' => 'store'])->id]);

        $this->signIn($this->userWith(['view-eshop', 'shop-sales-settings-view']));
        $abroad = $this->getJson('/api/shop/settings/sales')->assertOk()->json('data.sales_abroad');
        $year = Carbon::now('Europe/Prague')->year;
        $this->assertEquals(['limit' => 10000, 'years' => [['year' => $year, 'amounts' => ['CZK' => 1000, 'EUR' => 100]], ['year' => $year - 1, 'amounts' => ['EUR' => 200]]]], $abroad);
    }

    /**
     * @description The migration takes the countries outside the EU from the shipping methods; a method that delivered only
     *   there is switched off, not offered everywhere.
     * @input [CZ, CH], [NO], none (everywhere); down() + up()
     * @output [CZ]; inactive with [NO]; unchanged and active; a new method for CH is refused
     */
    public function test_countries_outside_the_eu(): void
    {
        $migration = require base_path('app/Apps/Shop/Database/Migrations/2026_12_24_000005_shop_country_vat.php');
        $migration->down();
        $mixed = $this->shippingMethod(['countries' => ['CZ', 'CH']]);
        $outside = $this->shippingMethod(['code' => 'no', 'countries' => ['NO']]);
        $everywhere = $this->shippingMethod(['code' => 'all', 'countries' => null]);
        $migration->up();
        $this->assertSame([['CZ'], true], [$mixed->fresh()->countries, (bool) $mixed->fresh()->is_active]);
        $this->assertSame([['NO'], false], [$outside->fresh()->countries, (bool) $outside->fresh()->is_active]);
        $this->assertSame([null, true], [$everywhere->fresh()->countries, (bool) $everywhere->fresh()->is_active]);
        $this->assertCount(26, CountryVat::STANDARD);

        $this->signIn($this->userWith(['shop-shipping-methods-create']));
        $this->postJson('/api/shop/shipping_methods', ['code' => 'gb', 'name' => 'GB', 'shipping_type' => 'address', 'base_price' => 5, 'countries' => ['GB']])->assertStatus(422)->assertJsonValidationErrors(['countries.0']);
    }
}
