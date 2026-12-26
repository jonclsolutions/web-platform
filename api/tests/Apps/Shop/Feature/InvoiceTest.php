<?php

/**
 * @file InvoiceTest.php
 * @path api/tests/Apps/Shop/Feature/InvoiceTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Invoices of the e-shop: when they are issued, what is on them (discounts, coupons, VAT), documents about received payments, corrections, e-mails,
 *   the page of the order, the settings and who may do what.
 * @dependencies Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Http\Controllers\ShopInvoiceController;
use App\Apps\Shop\Mail\ShopInvoiceMail;
use App\Apps\Shop\Mail\ShopOrderProgress;
use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Services\OrderProgress;
use App\Apps\Shop\Services\ShopRetentionSource;
use App\Apps\Shop\Support\InvoicePdf;
use App\Apps\Shop\Support\InvoiceSettings;
use App\Models\Legal\SiteSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\ChecksListFilters;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/invoices, /api/shop/orders/{id}/invoices and /api/shop/public/orders/{number}/invoices.
 */
class InvoiceTest extends TestCase
{
    use ShopFixtures;
    use ChecksListFilters;
    use CommonFixtures;

    /** @var string[] */
    private const ALL = ['view-eshop', 'shop-invoices-view', 'shop-invoices-update', 'shop-orders-view', 'shop-orders-update', 'shop-orders-create', 'shop-orders-delete', 'shop-delete-permanently', 'shop-sales-settings-view', 'shop-sales-settings-update'];

    /** @var array<string, mixed> Settings as the form sends them. */
    private const SETTINGS = [
        'auto' => true, 'timing' => null, 'send' => true, 'prefixes' => ['invoice' => 'FV', 'payment' => 'DP', 'credit' => 'OD'], 'digits' => 4, 'due_days' => 14,
        'register' => 'Zapsáno v obchodním rejstříku, Městský soud v Praze, oddíl C, vložka 1', 'issued_by' => null, 'note' => null, 'show_logo' => true,
    ];

    /**
     * @description A company that issues its invoices by itself since yesterday, on 15 June 2026 at noon.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        Mail::fake();
        Http::preventStrayRequests();
        Storage::fake('public');
        (SiteSetting::first() ?? new SiteSetting())->fill(['company_name' => 'Ponožky s.r.o.', 'address' => "Lipová 1\n110 00 Praha", 'ico' => '12345678', 'dic' => 'CZ12345678', 'contact_email' => 'info@example.cz'])->save();
        $this->invoicing();
        $this->signIn($this->userWith(self::ALL));
    }

    /** @description Stores the settings. @param array<string, mixed> $changes Changes. @param array<string, mixed> $shop More columns of the e-shop. */
    private function invoicing(array $changes = [], array $shop = []): void
    {
        (ShopSiteSetting::first() ?? new ShopSiteSetting(['is_shop_active' => true, 'switched_off' => [], 'currencies' => ['CZK']]))->fill(['invoicing' => $changes + self::SETTINGS, 'invoicing_from' => now()->subDay()] + $shop)->save();
    }

    /**
     * @description An order of 2 × 121 with a 10 % coupon and shipping 60.50 (all with 21 % VAT): 278.30.
     * @param array<string, mixed> $attributes Changes.
     * @param string $payment Code of the payment.
     * @param bool $pickup Picked up in the store.
     * @return ShopOrder
     */
    private function sale(array $attributes = [], string $payment = 'bank_transfer_cz', bool $pickup = false): ShopOrder
    {
        $method = ShopPaymentMethod::firstOrCreate(['code' => $payment], ['name' => $payment, 'is_active' => true]);
        $shipping = ShopShippingMethod::create(['name' => 'Kurýr', 'code' => 'c' . random_int(1, 1 << 30), 'base_price' => 60.5, 'is_active' => true, 'shipping_type' => $pickup ? ShopShippingMethod::STORE_PICKUP : 'home_delivery']);
        $coupon = $this->coupon(['code' => 'LETO' . random_int(1, 1 << 30)]);

        return $this->order(null, $attributes + [
            'customer_first_name' => 'Jana', 'customer_last_name' => 'Nová', 'customer_email' => 'jana@example.com', 'lang' => 'cz', 'currency' => 'CZK',
            'payment_method_id' => $method->id, 'shipping_method_id' => $shipping->id, 'coupon_id' => $coupon->id, 'discount_type' => 'percent', 'discount_value' => 10,
            'total_amount' => 242, 'discount_amount' => 24.2, 'shipping_amount' => 60.5, 'tax_amount' => 48.3, 'final_amount' => 278.3,
        ], [[$this->product(['name' => 'Ponožky', 'slug' => 'p' . random_int(1, 1 << 30)]), 2]]);
    }

    /** @description Documents of an order: "kind number total". @return array<int, string> */
    private function documents(ShopOrder $order): array
    {
        return ShopInvoice::where('order_id', $order->id)->orderBy('id')->get()->map(fn (ShopInvoice $i) => "{$i->kind} {$i->number} {$i->total}")->all();
    }

    /** @description Text of the PDF page (the view behind it). */
    private function text(ShopInvoice $invoice): string
    {
        $this->assertStringStartsWith('%PDF-', InvoicePdf::render($invoice));
        $views = [];
        \Illuminate\Support\Facades\View::composer('shop::pdf.invoice', function ($view) use (&$views) { $views[] = $view->getData(); });
        InvoicePdf::render($invoice);
        $html = view('shop::pdf.invoice', array_diff_key(end($views), ['__env' => 1, 'app' => 1]))->render();

        return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['</td>', '</th>', '</div>'], ' ', preg_replace('~<style.*?</style>~s', '', $html)))));
    }

    /**
     * @description A VAT payer paid before the goods left: a document about the payment, then the invoice that takes it off.
     * @input Bank transfer: paid, sent, delivered; the command runs again and again.
     * @output DP with the whole price and its VAT; FV with 0 to pay, zero VAT and the full lines; no more documents.
     */
    public function test_a_vat_payer_documents_the_payment_and_the_supply(): void
    {
        $order = $this->sale();
        $this->assertSame([], $this->documents($order));
        OrderProgress::advance($order->id, OrderProgress::PAY);
        $this->travelTo('2026-06-17 10:00:00');
        OrderProgress::advance($order->id, OrderProgress::SHIP);
        OrderProgress::advance($order->id, OrderProgress::DELIVER);
        $this->artisan('shop:invoices')->assertSuccessful();
        $this->artisan('shop:invoices')->assertSuccessful();
        $this->assertSame(['payment DP20260001 278.30', 'invoice FV20260001 0.00'], $this->documents($order));

        [$payment, $invoice] = ShopInvoice::orderBy('id')->get()->all();
        $this->assertEquals([['rate' => 21, 'gross' => 278.3, 'base' => 230, 'vat' => 48.3]], $payment->data['vat']);
        $this->assertSame(['2026-06-15', '2026-06-17'], [$payment->supplied_on->toDateString(), $invoice->supplied_on->toDateString()]);
        $this->assertSame([[], 0, null], [$invoice->data['vat'], $invoice->data['to_pay'], $invoice->due_on]);
        $this->assertSame([[0, 278.3], [278.3, null]], array_map(fn (array $row) => [$row['total'], $row['price']], $this->getJson('/api/shop/invoices')->assertOk()->json('data')));
        $this->assertStringContainsString('Daňový doklad k přijaté platbě', $this->text($payment));
        $text = $this->text($invoice);
        foreach (['Faktura – daňový doklad', 'FV20260001', 'Ponožky s.r.o.', 'IČO: 12345678', 'DIČ: CZ12345678', 'oddíl C, vložka 1', 'Jana Nová', 'Odečteno dokladem DP20260001', "−278,30\u{00A0}Kč"] as $part) {
            $this->assertStringContainsString(str_replace("\u{00A0}", ' ', $part), str_replace("\u{00A0}", ' ', $text), $part);
        }
    }

    /**
     * @description Cash on delivery has one invoice with everything the law asks for, the coupon and its share on it.
     * @input Cash on delivery of a company, sent.
     * @output One FV for 278.30, due in 14 days: unit price without VAT, the discount with the code, base, rate, VAT.
     */
    public function test_an_order_paid_on_delivery_gets_one_full_invoice(): void
    {
        $order = $this->sale(['customer_company' => 'Firma a.s.', 'customer_ico' => '87654321', 'customer_dic' => 'CZ87654321'], ShopPaymentMethod::CASH_ON_DELIVERY);
        OrderProgress::advance($order->id, OrderProgress::SHIP);
        $this->assertSame(['invoice FV20260001 278.30'], $this->documents($order));
        $invoice = ShopInvoice::first();
        $this->assertSame(['2026-06-15', '2026-06-29'], [$invoice->issued_on->toDateString(), $invoice->due_on->toDateString()]);
        $this->assertSame([['goods', 242, 200], ['discount', -24.2, -20], ['shipping', 60.5, 50]], array_map(fn (array $row) => [$row['type'], $row['total'], $row['net']], $invoice->data['rows']));
        $text = str_replace("\u{00A0}", ' ', $this->text($invoice));
        foreach (['Firma a.s.', 'IČO: 87654321', 'DIČ: CZ87654321', "Sleva – kupón {$order->coupon->code} (10 %)", '100,00 Kč', '21 %', '230,00 Kč', '48,30 Kč', '278,30 Kč', 'K úhradě při převzetí', 'Datum uskutečnění plnění 15. 6. 2026', 'Datum splatnosti 29. 6. 2026'] as $part) {
            $this->assertStringContainsString($part, $text, $part);
        }

        // Paid later by the carrier: nothing new to document.
        OrderProgress::advance($order->id, OrderProgress::PAY);
        $this->assertCount(1, $this->documents($order));
    }

    /**
     * @description A seller who is no VAT payer issues one invoice without any VAT.
     * @input An order without VAT, paid, sent.
     * @output One FV after the payment; "Nejsem plátce DPH", no DIČ, no rate; later documents stay without VAT.
     */
    public function test_no_vat_payer_issues_one_invoice_without_vat(): void
    {
        $this->invoicing([], ['is_vat_payer' => false]);
        $order = $this->sale(['without_vat' => true, 'tax_amount' => 0]);
        OrderProgress::advance($order->id, OrderProgress::PAY);
        OrderProgress::advance($order->id, OrderProgress::SHIP);
        $this->assertSame(['invoice FV20260001 278.30'], $this->documents($order));
        $text = $this->text(ShopInvoice::first());
        $this->assertStringContainsString('Nejsem plátce DPH.', $text);
        $this->assertStringNotContainsString('DIČ', $text);
        $this->assertDoesNotMatchRegularExpression('/(?<!\d)21(?!\d)/', str_replace(['110 00', '121'], '', $text));
        $this->assertStringNotContainsString('daňový', $text);
    }

    /**
     * @description The time of the invoice follows the setting; in the store the supply is the handover.
     * @input Settings payment and delivery with a paid order; delivery with a pickup prepared and handed over.
     * @output FV at once; nothing until it is sent; nothing when prepared, FV when handed over.
     */
    public function test_the_settings_say_when_the_invoice_is_issued(): void
    {
        $this->invoicing(['timing' => 'payment']);
        OrderProgress::advance(($first = $this->sale())->id, OrderProgress::PAY);
        $this->assertSame(['invoice FV20260001 278.30'], $this->documents($first));

        $this->invoicing(['timing' => 'delivery']);
        OrderProgress::advance(($second = $this->sale())->id, OrderProgress::PAY);
        $this->assertSame([], $this->documents($second));
        OrderProgress::advance($second->id, OrderProgress::SHIP);
        $this->assertSame(['invoice FV20260002 278.30'], $this->documents($second));

        $pickup = $this->sale([], ShopPaymentMethod::CASH, true);
        OrderProgress::advance($pickup->id, OrderProgress::SHIP);
        $this->assertSame([], $this->documents($pickup));
        OrderProgress::advance($pickup->id, OrderProgress::DELIVER, ['paid' => true]);
        $this->assertSame(['invoice FV20260003 278.30'], $this->documents($pickup));
        $this->assertTrue(ShopInvoice::latest('id')->first()->data['paid']);
    }

    /**
     * @description Returned money, a cancellation and a changed price are put right by a correction that names the documents it is about.
     * @input A delivered order: 78.30 returned, then the rest; an order paid and canceled, its money returned; an unpaid sent order that came back.
     * @output OD for each step with the difference of the base and the VAT; together always what the shop keeps.
     */
    public function test_corrections_follow_the_money(): void
    {
        $this->invoicing(['timing' => 'payment']);
        $order = $this->sale(['status' => 'delivered']);
        OrderProgress::advance($order->id, OrderProgress::PAY);
        $this->assertSame(['invoice FV20260001 278.30'], $this->documents($order));
        OrderProgress::advance($order->id, OrderProgress::REFUND, ['amount' => 78.3]);
        OrderProgress::advance($order->id, OrderProgress::REFUND);
        $this->assertSame(['invoice FV20260001 278.30', 'credit OD20260001 -78.30', 'credit OD20260002 -200.00'], $this->documents($order));
        $credit = ShopInvoice::where('number', 'OD20260001')->first();
        $this->assertEquals([['rate' => 21, 'gross' => -78.3, 'base' => -64.71, 'vat' => -13.59]], $credit->data['vat']);
        $this->assertEqualsWithDelta(0, ShopInvoice::get()->sum(fn (ShopInvoice $i) => array_sum(array_column($i->data['vat'], 'vat'))), 0.001);
        $text = $this->text($credit);
        foreach (['Opravný daňový doklad', 'Opravované doklady FV20260001', 'Důvod opravy Vrácení peněz'] as $part) {
            $this->assertStringContainsString($part, $text);
        }

        // The cancellation alone returns nothing yet, the money does.
        $canceled = $this->sale();
        OrderProgress::advance($canceled->id, OrderProgress::PAY);
        OrderProgress::advance($canceled->id, OrderProgress::CANCEL);
        $this->assertCount(1, $this->documents($canceled));
        OrderProgress::advance($canceled->id, OrderProgress::REFUND);
        $this->assertSame('credit OD20260003 -278.30', $this->documents($canceled)[1]);

        $unclaimed = $this->sale([], ShopPaymentMethod::CASH_ON_DELIVERY);
        OrderProgress::advance($unclaimed->id, OrderProgress::SHIP);
        $unclaimed->fresh()->update(['status' => 'returned']);
        $this->assertSame('credit OD20260004 -278.30', $this->documents($unclaimed)[1]);
        $this->assertSame('returned', ShopInvoice::latest('id')->first()->data['reason']);
        $this->artisan('shop:invoices');
        $this->assertCount(2, $this->documents($unclaimed));
    }

    /**
     * @description A new price of an order with an invoice makes a correction for the difference, up or down.
     * @input An invoiced order edited in the administration: one piece less, then three more.
     * @output Corrections equal to the difference; the sum is the price of the order.
     */
    public function test_a_changed_price_makes_a_correction(): void
    {
        $order = $this->sale([], ShopPaymentMethod::CASH_ON_DELIVERY);
        OrderProgress::advance($order->id, OrderProgress::SHIP);
        $order->fresh()->update(['total_amount' => 121, 'discount_amount' => 12.1, 'final_amount' => 169.4]);
        $order->items()->first()->update(['quantity' => 1, 'total_price' => 121]);
        $this->artisan('shop:invoices');
        $sum = fn () => round(ShopInvoice::where('order_id', $order->id)->get()->sum(fn (ShopInvoice $i) => (float) $i->total), 2);
        $this->assertSame(169.4, $sum());
        $order->fresh()->update(['total_amount' => 484, 'discount_amount' => 48.4, 'final_amount' => 496.1]);
        $order->items()->first()->update(['quantity' => 4, 'total_price' => 484]);
        $this->artisan('shop:invoices');
        $this->assertSame(496.1, $sum());
        $this->assertGreaterThan(0, (float) ShopInvoice::latest('id')->first()->total);
        $this->assertSame('price', ShopInvoice::latest('id')->first()->data['reason']);
    }

    /**
     * @description Two VAT rates: the discount, the shipping and the fee are split between them, and the lines add up to the VAT of the order.
     * @input Goods with 21 % and 12 %, a fixed discount, shipping and a fee, rounded cash.
     * @output Lines by rate = the recapitulation = the VAT of the order; total with the rounding.
     */
    public function test_lines_of_more_rates_add_up(): void
    {
        $order = $this->sale(['discount_type' => 'fixed', 'discount_value' => 33.33, 'total_amount' => 342, 'discount_amount' => 33.33, 'shipping_amount' => 79, 'payment_fee' => 39.9, 'rounding_amount' => 0.43, 'final_amount' => 428], ShopPaymentMethod::CASH_ON_DELIVERY);
        ShopOrderItem::create(['order_id' => $order->id, 'product_id' => $this->product()->id, 'product_name' => 'Kniha', 'quantity' => 1, 'unit_price' => 100, 'regular_price' => 150, 'total_price' => 100, 'vat_rate' => 12]);
        OrderProgress::advance($order->id, OrderProgress::SHIP);
        $invoice = ShopInvoice::first();
        $this->assertSame('428.00', $invoice->total);
        $byRate = collect($invoice->data['rows'])->whereNotNull('rate')->groupBy(fn (array $row) => (string) $row['rate'])->map(fn ($rows) => round($rows->sum('total'), 2));
        foreach ($invoice->data['vat'] as $row) {
            $this->assertEqualsWithDelta($row['gross'], $byRate[(string) $row['rate']], 0.001);
        }
        $this->assertEquals(array_map(fn (array $row) => $row['vat'], $order->fresh()->load('items')->vatByRate()), array_column($invoice->data['vat'], 'vat'));
        $text = str_replace("\u{00A0}", ' ', $this->text($invoice));
        foreach (['Akční cena, před slevou 150,00 Kč za ks, sleva 50,00 Kč', 'Poplatek za platbu', 'Zaokrouhlení', '0,43 Kč', '428,00 Kč'] as $part) {
            $this->assertStringContainsString($part, $text, $part);
        }
    }

    /**
     * @description A document goes with the next e-mail about the order, or in its own one a few minutes later; only once.
     * @input Paid with an e-mail; sent without an e-mail; the scheduler; e-mails switched off.
     * @output The first e-mail has the document; the invoice follows alone; nothing is sent twice or when it is off.
     */
    public function test_documents_are_sent_once(): void
    {
        $order = $this->sale();
        $this->postJson("/api/shop/orders/{$order->id}/advance", ['step' => 'pay', 'notify' => true])->assertOk()->assertJsonPath('data.invoices.0.number', 'DP20260001');
        Mail::assertQueued(ShopOrderProgress::class, fn (ShopOrderProgress $mail) => count($mail->attachments()) === 1);
        $this->postJson("/api/shop/orders/{$order->id}/advance", ['step' => 'ship', 'notify' => false])->assertOk();
        $this->artisan('shop:invoices');
        Mail::assertNotQueued(ShopInvoiceMail::class);
        $this->travel(6)->minutes();
        $this->artisan('shop:invoices');
        $this->artisan('shop:invoices');
        Mail::assertQueued(ShopInvoiceMail::class, 1);
        Mail::assertQueued(ShopInvoiceMail::class, function (ShopInvoiceMail $mail) {
            $html = $mail->render();

            return $mail->hasTo('jana@example.com') && count($mail->attachments()) === 1 && str_contains($html, 'FV20260001') && str_contains($mail->envelope()->subject, 'Doklady k objednávce');
        });

        $this->invoicing(['send' => false]);
        $quiet = $this->sale([], ShopPaymentMethod::CASH_ON_DELIVERY);
        $this->postJson("/api/shop/orders/{$quiet->id}/advance", ['step' => 'ship', 'notify' => true])->assertOk();
        Mail::assertQueued(ShopOrderProgress::class, fn (ShopOrderProgress $mail) => $mail->kind === 'shipped' && $mail->attachments() === []);
        $this->postJson('/api/shop/invoices/' . ShopInvoice::latest('id')->value('id') . '/send')->assertOk();
        Mail::assertQueued(ShopInvoiceMail::class, 2);
    }

    /**
     * @description Nothing is issued by itself when the shop has not switched it on, for older orders, or while the company is not filled in; by hand it is.
     * @input Off; an order from before; a company without DIČ; by hand each time, twice.
     * @output No documents; SHOP_INVOICE_INCOMPLETE; 201 and then SHOP_INVOICE_NOTHING.
     */
    public function test_issuing_by_hand(): void
    {
        $this->invoicing(['auto' => false]);
        $order = $this->sale();
        OrderProgress::advance($order->id, OrderProgress::PAY);
        $this->assertSame([], $this->documents($order));
        $this->getJson("/api/shop/orders/{$order->id}")->assertJsonPath('data.invoice_missing', 'invoice');
        SiteSetting::first()->update(['dic' => null]);
        $this->postJson("/api/shop/orders/{$order->id}/invoices")->assertStatus(422)->assertJson(['error_code' => 'SHOP_INVOICE_INCOMPLETE', 'missing' => ['dic']]);
        SiteSetting::first()->update(['dic' => 'CZ12345678']);
        $this->postJson("/api/shop/orders/{$order->id}/invoices")->assertCreated()->assertJsonPath('data.0.number', 'FV20260001');
        $this->postJson("/api/shop/orders/{$order->id}/invoices")->assertStatus(422)->assertJsonPath('error_code', 'SHOP_INVOICE_NOTHING');
        $this->getJson("/api/shop/orders/{$order->id}")->assertJsonPath('data.invoice_missing', null);

        $this->invoicing();
        $old = $this->sale();
        $old->forceFill(['created_at' => now()->subMonth()])->save();
        OrderProgress::advance($old->id, OrderProgress::PAY);
        $this->assertSame([], $this->documents($old));
        $this->postJson("/api/shop/orders/{$this->sale(['status' => 'canceled'])->id}/invoices")->assertStatus(422);
    }

    /**
     * @description Wrong data of the customer: the documents are canceled and new ones issued with the present data.
     * @input An invoice for Jana; the company is added to the order; issued again.
     * @output OD to zero with its reason, a new FV for the company with the day of the supply; the first one unchanged.
     */
    public function test_documents_can_be_issued_again_with_new_data(): void
    {
        $order = $this->sale([], ShopPaymentMethod::CASH_ON_DELIVERY);
        OrderProgress::advance($order->id, OrderProgress::SHIP);
        $this->travelTo('2026-06-20 10:00:00');
        $order->fresh()->update(['customer_company' => 'Firma a.s.', 'customer_ico' => '87654321']);
        $this->postJson("/api/shop/orders/{$order->id}/invoices", ['again' => true])->assertCreated()->assertJsonCount(2, 'data');
        $this->assertSame(['invoice FV20260001 278.30', 'credit OD20260001 -278.30', 'invoice FV20260002 278.30'], $this->documents($order));
        [$first, $credit, $second] = ShopInvoice::orderBy('id')->get()->all();
        $this->assertSame(['Jana Nová', 'data', 'Firma a.s.', '2026-06-15'], [$first->customer, $credit->data['reason'], $second->customer, $second->supplied_on->toDateString()]);
    }

    /**
     * @description An issued document cannot be changed or deleted, and its order cannot be deleted for good.
     * @input Changes and deletion of the model; the order in the trash deleted for good.
     * @output LogicException twice; 422 SHOP_ORDER_KEPT.
     */
    public function test_an_issued_document_stays(): void
    {
        $order = $this->sale();
        $this->postJson("/api/shop/orders/{$order->id}/invoices")->assertCreated();
        $invoice = ShopInvoice::first();
        foreach ([fn () => $invoice->update(['total' => 1]), fn () => $invoice->refresh()->delete()] as $change) {
            try {
                $change();
                $this->fail('The document was changed.');
            } catch (\LogicException) {
                $this->assertSame('278.30', ShopInvoice::first()->total);
            }
        }
        $order->delete();
        $this->permanently("/api/shop/orders/{$order->id}?force_delete=1")->assertStatus(422)->assertJsonPath('error_code', 'SHOP_ORDER_KEPT');
        $this->assertNotNull(ShopOrder::withTrashed()->find($order->id));
    }

    /**
     * @description The buyer downloads his documents from the page of the order, nobody else does.
     * @input The page with the key; the PDF with the key, with a wrong key and of another order.
     * @output The list; 200 application/pdf not stored on the way; 404 twice.
     */
    public function test_the_buyer_downloads_the_documents(): void
    {
        $order = $this->sale([], ShopPaymentMethod::CASH_ON_DELIVERY);
        OrderProgress::advance($order->id, OrderProgress::SHIP);
        $other = $this->sale([], ShopPaymentMethod::CASH_ON_DELIVERY);
        OrderProgress::advance($other->id, OrderProgress::SHIP);
        $id = ShopInvoice::where('order_id', $order->id)->value('id');
        $key = ['key' => $order->accessKey()];
        $this->postJson("/api/shop/public/orders/{$order->order_number}", $key)->assertOk()
            ->assertJsonPath('data.invoices', [['id' => $id, 'number' => 'FV20260001', 'title' => 'Faktura – daňový doklad', 'issued_on' => '2026-06-15']]);
        $answer = $this->postJson("/api/shop/public/orders/{$order->order_number}/invoices/{$id}", $key)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('no-store', $answer->headers->get('Cache-Control'));
        $this->postJson("/api/shop/public/orders/{$order->order_number}/invoices/{$id}", ['key' => 'x'])->assertNotFound();
        $this->postJson("/api/shop/public/orders/{$order->order_number}/invoices/" . ShopInvoice::where('order_id', $other->id)->value('id'), $key)->assertNotFound();
    }

    /**
     * @description List, PDF, sample and the settings; every action needs its permission, and a switched-off part has no page.
     * @input The list with a search and every condition of the filter; another prefix and a series that goes on from 120; the same prefixes; view only; the part off.
     * @output One row; the next invoice has the new number; 422; 403; 404.
     */
    public function test_the_page_and_the_settings(): void
    {
        $order = $this->sale([], ShopPaymentMethod::CASH_ON_DELIVERY);
        OrderProgress::advance($order->id, OrderProgress::SHIP);
        $this->getJson('/api/shop/invoices?search=nov')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.customer', 'Jana Nová')->assertJsonPath('data.0.vat', 48.3);
        $this->getJson($this->withConditions('/api/shop/invoices', [['kind', 'eq', 'credit']]))->assertOk()->assertJsonCount(0, 'data');
        $this->assertEveryListCondition('/api/shop/invoices', ShopInvoiceController::class, ['kind', 'number', 'order_number', 'customer', 'issued_on', 'total', 'currency']);
        $this->get('/api/shop/invoices/' . ShopInvoice::value('id') . '/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/api/shop/invoices/sample')->assertOk();
        $this->assertSame(1, ShopInvoice::count());

        $this->getJson('/api/shop/invoices/settings')->assertOk()->assertJson(['data' => ['vat_payer' => true, 'missing' => [], 'next' => ['invoice' => 2, 'payment' => 1], 'year' => '2026']]);
        $prefixes = ['invoice' => 'F-', 'payment' => 'DP', 'credit' => 'OD'];
        $this->putJson('/api/shop/invoices/settings', ['prefixes' => $prefixes, 'digits' => 5, 'next' => ['invoice' => 120, 'payment' => 1]] + self::SETTINGS)->assertOk()->assertJsonPath('data.next.invoice', 120);
        $second = $this->sale([], ShopPaymentMethod::CASH_ON_DELIVERY);
        OrderProgress::advance($second->id, OrderProgress::SHIP);
        $this->assertSame(['invoice F-202600120 278.30'], $this->documents($second));
        // A series never goes back.
        $this->putJson('/api/shop/invoices/settings', ['next' => ['invoice' => 5]] + self::SETTINGS)->assertOk()->assertJsonPath('data.next.invoice', 121);
        $this->putJson('/api/shop/invoices/settings', ['prefixes' => ['invoice' => 'FV', 'payment' => 'fv', 'credit' => 'OD']] + self::SETTINGS)->assertStatus(422);
        $this->putJson('/api/shop/invoices/settings', ['register' => null] + self::SETTINGS)->assertStatus(422)->assertJson(['error_code' => 'SHOP_INVOICE_INCOMPLETE', 'missing' => ['register']]);
        // Company data deleted later: nothing is issued and the menu says so.
        $this->assertFalse(InvoiceSettings::current()->isBlocked());
        SiteSetting::first()->update(['ico' => null]);
        $this->assertTrue(InvoiceSettings::current()->isBlocked());
        $this->assertFalse(InvoiceSettings::current()->isAutomatic());
        SiteSetting::first()->update(['ico' => '12345678']);
        $this->assertNotNull(ShopSiteSetting::first()->invoicing['register']);

        $this->signIn($this->userWith(['view-eshop', 'shop-invoices-view']));
        $this->getJson('/api/shop/invoices')->assertOk();
        $this->putJson('/api/shop/invoices/settings', self::SETTINGS)->assertForbidden();
        $this->postJson("/api/shop/orders/{$order->id}/invoices")->assertForbidden();
        $this->signIn($this->userWith(['view-eshop', 'shop-orders-view']));
        $this->getJson('/api/shop/invoices')->assertForbidden();
        ShopSiteSetting::first()->update(['switched_off' => ['invoices']]);
        $this->signIn($this->userWith(self::ALL));
        $this->getJson('/api/shop/invoices')->assertNotFound();
        $third = $this->sale([], ShopPaymentMethod::CASH_ON_DELIVERY);
        OrderProgress::advance($third->id, OrderProgress::SHIP);
        $this->assertSame([], $this->documents($third));
    }

    /**
     * @description Personal data on the documents are erased with the order once it does not have to be kept - counted from the year of the last document.
     * @input An order of 2026 with a correction from 2027; the retention with the limit in 2027 and in 2028.
     * @output Kept; then without the name, with the number and the amounts.
     */
    public function test_documents_are_erased_with_the_order(): void
    {
        $order = $this->sale([], ShopPaymentMethod::CASH_ON_DELIVERY);
        OrderProgress::advance($order->id, OrderProgress::SHIP);
        $this->travelTo('2027-02-01 10:00:00');
        $order->fresh()->update(['status' => 'returned']);
        $this->assertCount(2, $this->documents($order));
        $retention = app(ShopRetentionSource::class);
        $this->assertSame(0, $retention->purge(ShopRetentionSource::UNPAID_ORDERS, now()->addYear()));
        $this->assertSame(0, $retention->purge(ShopRetentionSource::ORDERS, now()->setDate(2027, 6, 1)));
        $this->assertSame('Jana Nová', ShopInvoice::first()->customer);
        $this->assertSame(1, $retention->purge(ShopRetentionSource::ORDERS, now()->setDate(2028, 6, 1)));
        $invoice = ShopInvoice::first();
        $this->assertSame([null, 'Anonymized customer', '278.30'], [$invoice->customer, $invoice->data['buyer']['name'], $invoice->total]);
        $this->assertStringNotContainsString('Main 1', json_encode($invoice->data));
    }

    /**
     * @description Sending switched on later does not reach back.
     * @input A document issued while the sending is off; the sending switched on two days later; a new document.
     * @output Only the new one goes to the customer.
     */
    public function test_old_documents_are_not_sent_when_the_sending_is_switched_on(): void
    {
        $this->invoicing(['send' => false]);
        $this->postJson("/api/shop/orders/{$this->sale()->id}/invoices")->assertCreated();
        $this->travel(2)->days();
        $settings = $this->getJson('/api/shop/invoices/settings')->assertOk()->json('data.settings');
        $this->assertArrayNotHasKey('send_from', $settings);
        $this->putJson('/api/shop/invoices/settings', ['send' => true, 'auto' => false] + $settings)->assertOk();
        // Saved once more, the moment stays.
        $this->travel(1)->minutes();
        $this->postJson("/api/shop/orders/{$this->sale()->id}/invoices")->assertCreated();
        $this->putJson('/api/shop/invoices/settings', ['send' => true, 'auto' => false] + $settings)->assertOk();
        $this->travel(6)->minutes();
        $this->artisan('shop:invoices')->assertSuccessful();
        Mail::assertQueued(ShopInvoiceMail::class, 1);
        $this->assertSame([true, false], ShopInvoice::orderBy('id')->get()->groupBy('order_id')->map(fn ($all) => $all->every(fn (ShopInvoice $one) => $one->sent_at === null))->values()->all());
    }
}
