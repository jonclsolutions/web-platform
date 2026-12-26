<?php

/**
 * @file CashRoundingTest.php
 * @path api/tests/Apps/Shop/Feature/CashRoundingTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the rounding of cash in CZK (Section 3 of the Czech Act No. 634/1992 Coll.): quote, checkout, e-mail, edit in the administration.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures, CommonFixtures.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopOrderConfirmation;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description ShopPaymentMethod::rounds() and the amounts of the orders.
 */
class CashRoundingTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /**
     * @description Cash in the store is rounded to the nearest crown, a transfer and euros are not; the VAT stays as it was; the order, its e-mail and an
     *   edited order have the difference as an amount of its own.
     * @input Goods for 249.50 CZK / 10.30 EUR in the store: cash CZK, transfer CZK, cash EUR; an order in cash; its payment changed to the transfer; cash
     *   with the rounding switched off.
     * @output 250 and +0.50; 249.50; 10.30; order 250 with the same VAT, "0,50 Kč" in the e-mail; 249.50 after the change; 249.50.
     */
    public function test_cash_in_crowns(): void
    {
        Mail::fake();
        $this->fakeCaptcha();
        ShopSiteSetting::create(['is_shop_active' => true, 'currencies' => ['CZK', 'EUR']]);
        $line = [['product_id' => $this->product([], ['price_eur_with_vat' => 10.3, 'currency_prices' => ['CZK' => 249.5]])->id, 'quantity' => 1]];
        $store = $this->shippingMethod(['code' => 'store', 'shipping_type' => 'store', 'base_price' => 0]);
        $cash = $this->paymentMethod(['code' => 'cash', 'rounds_cash' => true]);
        $transfer = $this->paymentMethod(['code' => 'bank_transfer_cz']);
        $totals = fn (ShopPaymentMethod $method, string $currency) => $this->postJson('/api/shop/checkout/quote', ['items' => $line, 'currency' => $currency, 'shipping_method_id' => $store->id, 'payment_method_id' => $method->id])
            ->assertOk()->assertJsonPath('data.payment_method_id', $method->id)->json('data.totals');

        $rounded = $totals($cash, 'CZK');
        $exact = $totals($transfer, 'CZK');
        $this->assertEquals([250, 0.5, 249.5, 0], [$rounded['final_amount'], $rounded['rounding_amount'], $exact['final_amount'], $exact['rounding_amount']]);
        $this->assertEquals($exact['tax_amount'], $rounded['tax_amount']);
        $this->assertEquals([10.3, 0], [$totals($cash, 'EUR')['final_amount'], $totals($cash, 'EUR')['rounding_amount']]);

        $id = $this->postJson('/api/shop/checkout/create-order', ['email' => 'jan@example.com', 'first_name' => 'Jan', 'last_name' => 'Novak', 'phone' => '777111222', 'country' => 'CZ', 'address' => 'Main 1', 'city' => 'Praha',
            'postal_code' => '11000', 'items' => $line, 'terms_accepted' => true, 'currency' => 'CZK', 'total_amount' => 250, 'shipping_method_id' => $store->id, 'payment_method_id' => $cash->id] + $this->captcha())
            ->assertCreated()->assertJsonPath('data.final_amount', 250)->assertJsonPath('data.rounding_amount', 0.5)->json('data.id');
        $order = ShopOrder::findOrFail($id);
        $this->assertEquals([249.5, 250], [round(collect($order->vatByRate())->sum(fn (array $row) => $row['base'] + $row['vat']), 2), (float) $order->final_amount]);
        Mail::assertQueued(ShopOrderConfirmation::class, fn (ShopOrderConfirmation $mail) => str_contains(str_replace("\u{00A0}", ' ', $mail->render()), '0,50 Kč') && str_contains($mail->render(), 'Zaokrouhlení hotovosti'));

        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update']));
        $this->putJson("/api/shop/orders/{$id}", ['payment_method_id' => $transfer->id])->assertOk()->assertJsonPath('data.final_amount', 249.5)->assertJsonPath('data.rounding_amount', 0);
        $cash->update(['rounds_cash' => false]);
        $this->assertEquals(249.5, $totals($cash, 'CZK')['final_amount']);
    }

    /**
     * @description The migration rounds the cash in the store, cash on delivery stays as it is; the label is added to the e-mails.
     * @input Both methods from before; down() and up().
     * @output true, false; the Czech label filled in.
     */
    public function test_migration(): void
    {
        [$cash, $courier] = [$this->paymentMethod(['code' => 'cash']), $this->paymentMethod(['code' => 'cash_on_delivery'])];
        ShopSiteSetting::create(['is_shop_active' => true, 'order_email_labels_i18n' => ['cz' => ['label_total' => 'Celkem']]]);
        $migration = require base_path('app/Apps/Shop/Database/Migrations/2026_12_28_000005_shop_cash_rounding_and_unit_price.php');
        $migration->down();
        $migration->up();
        $this->assertSame([true, false], [$cash->fresh()->rounds_cash, $courier->fresh()->rounds_cash]);
        $labels = ShopSiteSetting::first()->order_email_labels_i18n['cz'];
        $this->assertSame(['Celkem', 'Zaokrouhlení hotovosti'], [$labels['label_total'], $labels['label_rounding']]);
    }
}
