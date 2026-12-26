<?php

/**
 * @file PaymentQrTest.php
 * @path api/tests/Apps/Shop/Feature/PaymentQrTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the QR code of a bank transfer, of the checks of the account and of the methods customers cannot pay by.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopOrderConfirmation;
use App\Apps\Shop\Mail\ShopPaymentReminder;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\BankAccount;
use App\Apps\Shop\Support\PaymentQr;
use App\Models\Legal\SiteSetting;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description PaymentQr, BankAccount, ShopPaymentMethod::problem() and offered().
 */
class PaymentQrTest extends TestCase
{
    use ShopFixtures;

    /** @description Account of the examples of the banks and its IBAN. */
    private const IBAN = 'CZ6508000000192000145399';

    /** @description Key of the application and the shop. */
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        ShopSiteSetting::create(['is_shop_active' => true]);
    }

    /**
     * @description An order paid by a transfer.
     * @param array<string, mixed> $method Columns of the payment method.
     * @param array<string, mixed> $order Columns of the order.
     * @return ShopOrder
     */
    private function transfer(array $method = [], array $order = []): ShopOrder
    {
        $method += ['code' => 'bank_transfer_cz', 'variable_symbol_type' => 'order_number'];

        return $this->order(null, $order + ['customer_email' => 'eva@example.com', 'order_number' => '2026120015', 'final_amount' => 480.5, 'currency' => 'CZK',
            'payment_method_id' => $this->paymentMethod($method)->id], [[$this->product(), 1]]);
    }

    /**
     * @description Checks of a Czech account and its IBAN.
     * @input The example of the banks, an account without a prefix; wrong check digits, letters, a short code, zeros.
     * @output IBAN with valid check digits; null.
     */
    public function test_czech_accounts(): void
    {
        $this->assertSame(self::IBAN, BankAccount::czechIban('19-2000145399', '0800'));
        $this->assertTrue(BankAccount::isIban((string) BankAccount::czechIban('2000145399', '0100')));
        foreach ([['19-2000145398', '0800'], ['18-2000145399', '0800'], ['ABC', '0800'], ['19-2000145399', '800'], ['0000000000', '0800'], ['', '']] as [$number, $code]) {
            $this->assertNull(BankAccount::czechIban($number, $code), $number);
        }
    }

    /**
     * @description Text of the code: CZK to a Czech account by the Czech standard, EUR by the European one; nothing for the others.
     * @input CZK by the account and by the IBAN without a symbol; EUR to a Slovak IBAN with a BIC and a name with accents; PLN, CZK to a
     *   foreign account, an invalid account, a free order, cash, a shop without a name.
     * @output The texts of the standards; null.
     */
    public function test_texts(): void
    {
        $this->assertSame('SPD*1.0*ACC:' . self::IBAN . '*AM:480.50*CC:CZK*X-VS:2026120015*MSG:OBJEDNAVKA 2026120015', PaymentQr::text($this->transfer()));

        SiteSetting::create(['company_name' => "Žluťoučký * kůň\ns.r.o.", 'contact_email' => 'info@example.com']);
        $order = $this->transfer(['code' => 'bank_transfer_sepa', 'bank_iban' => 'SK3112000000198742637541', 'bank_swift_bic' => 'TATRSKBX', 'variable_symbol_type' => 'none'], ['currency' => 'EUR', 'order_number' => '2026120016']);
        $this->assertSame("BCD\n002\n1\nSCT\nTATRSKBX\nZlutoucky kun s.r.o.\nSK3112000000198742637541\nEUR480.50\n\n\n2026120016", PaymentQr::text($order));

        $order->currency = 'PLN';
        $this->assertNull(PaymentQr::text($order));
        $order->currency = 'CZK';
        $this->assertNull(PaymentQr::text($order));
        $order->currency = 'EUR';
        SiteSetting::query()->update(['company_name' => '***']);
        $this->assertNull(PaymentQr::text($order));

        $order = ShopOrder::where('order_number', '2026120015')->firstOrFail();
        $order->paymentMethod->bank_account_number = '124';
        $this->assertNull(PaymentQr::text($order));
        $order->paymentMethod->bank_iban = self::IBAN;
        $order->paymentMethod->variable_symbol_type = 'none';
        $this->assertSame('SPD*1.0*ACC:' . self::IBAN . '*AM:480.50*CC:CZK*MSG:OBJEDNAVKA 2026120015', PaymentQr::text($order));
        $order->final_amount = 0;
        $this->assertNull(PaymentQr::text($order));
        $order->final_amount = 5;
        $order->paymentMethod->code = 'cash';
        $this->assertNull(PaymentQr::png($order));
    }

    /**
     * @description The code is on the page of the order and in the e-mails while the money is waited for, and nowhere after.
     * @input An unpaid order; the same one paid.
     * @output A square PNG on the page, a picture in the confirmation and in the reminder; null.
     */
    public function test_page_and_emails(): void
    {
        $order = $this->transfer();
        $page = fn () => $this->postJson("/api/shop/public/orders/{$order->order_number}", ['key' => $order->accessKey()])->assertOk()->json('data.payment_qr');
        $this->assertStringStartsWith('data:image/png;base64,', $page());
        [$width, $height, $type] = getimagesizefromstring(base64_decode(substr($page(), 22)));
        $this->assertSame([$width, IMAGETYPE_PNG], [$height, $type]);
        $this->assertGreaterThan(200, $width);
        foreach ([ShopOrderConfirmation::class, ShopPaymentReminder::class] as $mail) {
            $html = (new $mail($order->fresh()))->render();
            $this->assertStringContainsString('alt="QR platba"', $html);
            $this->assertStringContainsString('Zaplatit můžete také naskenováním', $html);
        }

        $order->update(['payment_status' => 'paid']);
        $this->assertNull($page());
    }

    /**
     * @description A transfer without an account is neither switched on nor offered, a wrong Czech account is not saved.
     * @input PUT active without an account, with a wrong one, with spaces in the right one, switched off without one; an old active method
     *   without an account in the checkout.
     * @output 422 SHOP_PAYMENT_NOT_READY; 422 SHOP_BANK_ACCOUNT_INVALID; 200 ×2; the method is not in the list and the order is refused.
     */
    public function test_a_transfer_needs_an_account(): void
    {
        $this->signIn($this->userWith(['shop-payment-methods-update']));
        $method = $this->paymentMethod(['code' => 'bank_transfer_cz', 'bank_account_number' => null, 'bank_account_code' => null, 'is_active' => false]);
        $put = fn (array $data) => $this->putJson("/api/shop/payment_methods/{$method->id}", $data + ['name' => 'CZ', 'price' => 0, 'variable_symbol_type' => 'order_number']);

        $put(['is_active' => true])->assertStatus(422)->assertJsonPath('error_code', ShopPaymentMethod::NOT_READY);
        $put(['bank_account_number' => '19-2000145398', 'bank_account_code' => '0800'])->assertStatus(422)->assertJsonPath('error_code', ShopPaymentMethod::WRONG_ACCOUNT);
        $this->assertFalse($method->fresh()->is_active);
        $put(['bank_account_number' => '19 - 2000 145399', 'bank_account_code' => '0800', 'is_active' => true])->assertOk()->assertJsonPath('data.bank_account_number', '19-2000145399');
        $put(['bank_account_number' => '', 'bank_account_code' => '', 'is_active' => false])->assertOk();

        ShopPaymentMethod::whereKey($method->id)->update(['is_active' => true]);
        $this->getJson('/api/shop/public/payment-methods')->assertOk()->assertJsonCount(0, 'data');
        $product = $this->product();
        $this->postJson('/api/shop/checkout/quote', ['items' => [['product_id' => $product->id, 'quantity' => 1]], 'payment_method_id' => $method->id])
            ->assertOk()->assertJsonPath('data.payment_methods', [])->assertJsonPath('data.payment_method_id', null);
    }
}
