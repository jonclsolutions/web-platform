<?php

/**
 * @file InvoiceAccountingTest.php
 * @path tests/Apps/Shop/Feature/InvoiceAccountingTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Documents for the accounting: VAT in CZK by the rate of the bank, ISDOC valid by its schema, the export of a period and the handover.
 * @dependencies ShopFixtures, fixtures/isdoc-invoice-6.0.2.xsd (Ministry of the Interior, may be copied freely with its notice)
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Services\Accounting\Accounting;
use App\Apps\Shop\Services\Accounting\AccountingConnector;
use App\Apps\Shop\Services\OrderProgress;
use App\Apps\Shop\Support\InvoiceIsdoc;
use App\Apps\Shop\Support\InvoicePdf;
use App\Apps\Shop\Support\InvoiceSettings;
use App\Models\Legal\SiteSetting;
use DOMDocument;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;
use ZipArchive;

class InvoiceAccountingTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /** @var array<string, mixed> Settings as the form sends them. */
    private const SETTINGS = [
        'auto' => true, 'timing' => null, 'send' => true, 'prefixes' => ['invoice' => 'FV', 'payment' => 'DP', 'credit' => 'OD'], 'digits' => 4, 'due_days' => 14,
        'register' => 'Zapsáno v obchodním rejstříku, Městský soud v Praze, oddíl C, vložka 1', 'issued_by' => null, 'note' => null, 'show_logo' => true,
    ];

    /** @var array<string, string> Lists of the bank by the day of publishing: EUR rate. */
    private array $lists = ['12.06.2026' => '25,000'];

    /**
     * @description A VAT payer who sells in EUR and CZK, on Monday 15 June 2026 at 10:00 of Prague; the last list is of Friday.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 08:00:00');
        Mail::fake();
        Storage::fake('public');
        Http::preventStrayRequests();
        Http::fake(['www.cnb.cz/*' => fn (Request $request) => $this->bank($request)]);
        (SiteSetting::first() ?? new SiteSetting())->fill(['company_name' => 'Ponožky & spol. s.r.o.', 'address' => "Lipová 1\n110 00 Praha", 'ico' => '12345678', 'dic' => 'CZ12345678', 'contact_email' => 'info@example.cz'])->save();
        $this->invoicing();
        $this->signIn($this->userWith(['view-eshop', 'shop-invoices-view', 'shop-invoices-update', 'shop-orders-view', 'shop-orders-update']));
    }

    /** @description The bank: the last list published by the day asked about. */
    private function bank(Request $request): mixed
    {
        $asked = \DateTime::createFromFormat('!d.m.Y', $request['date']);
        $day = collect(array_keys($this->lists))->filter(fn (string $list) => \DateTime::createFromFormat('!d.m.Y', $list) <= $asked)->last();

        return $day ? Http::response("{$day} #111\nzemě|měna|množství|kód|kurz\nAustrálie|dolar|1|AUD|14,551\nEMU|euro|1|EUR|{$this->lists[$day]}\nMaďarsko|forint|100|HUF|6,675\n") : Http::response('Service unavailable', 503);
    }

    /** @description Stores the settings. @param array<string, mixed> $changes Changes. @param array<string, mixed> $shop More columns of the e-shop. */
    private function invoicing(array $changes = [], array $shop = []): void
    {
        (ShopSiteSetting::first() ?? new ShopSiteSetting(['is_shop_active' => true, 'switched_off' => [], 'currencies' => ['EUR', 'CZK']]))->fill(['invoicing' => $changes + self::SETTINGS, 'invoicing_from' => now()->subDay()] + $shop)->save();
    }

    /** @description An order of 2 × 121 with shipping 60.50 (21 % VAT): 302.50. @param array<string, mixed> $attributes Changes. */
    private function sale(array $attributes = [], string $payment = 'bank_transfer_cz'): ShopOrder
    {
        $method = ShopPaymentMethod::firstOrCreate(['code' => $payment], ['name' => 'Převod', 'is_active' => true, 'bank_account_number' => '123456789', 'bank_account_code' => '0800', 'bank_iban' => 'CZ65 0800 0000 1920 0014 5399', 'bank_swift_bic' => 'GIBACZPX', 'variable_symbol_type' => 'order_number']);
        $shipping = ShopShippingMethod::create(['name' => 'Kurýr', 'code' => 'c' . random_int(1, 1 << 30), 'base_price' => 60.5, 'is_active' => true, 'shipping_type' => 'home_delivery']);

        return $this->order(null, $attributes + [
            'customer_first_name' => 'Jana', 'customer_last_name' => 'Nová', 'customer_email' => 'jana@example.com', 'lang' => 'cz', 'currency' => 'EUR',
            'shipping_address' => 'Dlouhá 5/12a', 'shipping_city' => 'Brno', 'shipping_postal_code' => '60200', 'shipping_country' => 'CZ',
            'payment_method_id' => $method->id, 'shipping_method_id' => $shipping->id, 'total_amount' => 242, 'discount_amount' => 0, 'shipping_amount' => 60.5, 'tax_amount' => 52.5, 'final_amount' => 302.5,
        ], [[$this->product(['name' => 'Ponožky <velké>', 'slug' => 'p' . random_int(1, 1 << 30)]), 2]]);
    }

    /** @description Documents of an order. @return array<int, ShopInvoice> */
    private function documents(ShopOrder $order): array
    {
        return ShopInvoice::where('order_id', $order->id)->orderBy('id')->get()->all();
    }

    /** @description Data the PDF shows as HTML. */
    private function html(ShopInvoice $invoice): string
    {
        $views = [];
        View::composer('shop::pdf.invoice', function ($view) use (&$views) { $views[] = $view->getData(); });
        InvoicePdf::render($invoice);

        return html_entity_decode(view('shop::pdf.invoice', array_diff_key(end($views), ['__env' => 1, 'app' => 1]))->render());
    }

    /** @description The document in ISDOC, checked by the schema. @return array<string, string> Path of the element (the last one wins) => text. */
    private function isdoc(ShopInvoice $invoice): array
    {
        $xml = new DOMDocument();
        $this->assertTrue($xml->loadXML((string) InvoiceIsdoc::render($invoice)));
        libxml_use_internal_errors(true);
        $isValid = $xml->schemaValidate(base_path('tests/Apps/Shop/fixtures/isdoc-invoice-6.0.2.xsd'));
        $this->assertTrue($isValid, implode('; ', array_map(fn ($error) => trim($error->message), libxml_get_errors())));
        libxml_clear_errors();
        $texts = [];
        foreach ((new \DOMXPath($xml))->query('//*[not(*)]') as $element) {
            $texts[$element->parentNode->localName . '.' . $element->localName] = $element->textContent;
        }

        return $texts;
    }

    /**
     * @description The rate of the day is ready before the first document, is asked for once and is replaced when the bank publishes the list of the day.
     * @input The scheduler in the morning (twice), an hour later with a new list, then again.
     * @output The rate of Friday, one request; the rate of today; no more requests. The forint is stored for one unit.
     */
    public function test_the_rate_of_the_day(): void
    {
        $this->assertTrue(InvoiceSettings::current()->isBlocked());
        $this->artisan('shop:invoices')->assertSuccessful();
        $this->artisan('shop:invoices')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['date'] === '15.06.2026');
        $rate = fn (string $currency) => DB::table('shop_exchange_rates')->where(['day' => '2026-06-15', 'currency' => $currency])->first();
        $this->assertSame(['2026-06-12', 25.0], [substr($rate('EUR')->published, 0, 10), (float) $rate('EUR')->rate]);
        $this->assertSame(0.06675, (float) $rate('HUF')->rate);
        $this->assertNull($rate('AUD'));
        $this->assertFalse(InvoiceSettings::current()->isBlocked());

        $this->lists['15.06.2026'] = '24,470';
        $this->travelTo('2026-06-15 13:00:00');
        $this->artisan('shop:invoices')->assertSuccessful();
        $this->assertSame(24.47, (float) $rate('EUR')->rate);
        $this->travelTo('2026-06-15 16:00:00');
        $this->artisan('shop:invoices')->assertSuccessful();
        Http::assertSentCount(2);
    }

    /**
     * @description The law wants the VAT in CZK: the payment by the rate of its day, a correction by the rate of what it corrects, so nothing is left in CZK.
     * @input An order in EUR paid at 25.000, sent at 24.470, then returned money.
     * @output Payment 7 562.50 CZK (base 6 250, VAT 1 312.50); the invoice adds nothing; the correction exactly the opposite. The rate and its day on the PDF.
     */
    public function test_vat_in_czk(): void
    {
        $this->artisan('shop:invoices');
        $order = $this->sale();
        OrderProgress::advance($order->id, OrderProgress::PAY);
        $this->travelTo('2026-06-16 13:00:00');
        $this->lists['16.06.2026'] = '24,470';
        $this->artisan('shop:invoices');
        OrderProgress::advance($order->id, OrderProgress::SHIP);
        [$payment, $invoice] = $this->documents($order);
        $this->assertEquals(['rate' => 25.0, 'published' => '2026-06-12', 'source' => 'cnb', 'vat' => [['base' => 6250.0, 'vat' => 1312.5, 'gross' => 7562.5]]], $payment->data['czk']);
        $this->assertSame([], $invoice->data['czk']['vat']);
        $html = preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $this->html($payment));
        foreach (['21 % v Kč', '1 312,50 Kč', 'Přepočteno kurzem ČNB vyhlášeným 12. 6. 2026: 1 EUR = 25,000 CZK'] as $part) {
            $this->assertStringContainsString($part, $html);
        }

        OrderProgress::advance($order->id, OrderProgress::REFUND);
        $credit = $this->documents($order)[2];
        $this->assertSame('-302.50', $credit->total);
        $this->assertEquals([['base' => -6250.0, 'vat' => -1312.5, 'gross' => -7562.5]], $credit->data['czk']['vat']);
        $this->assertStringContainsString('Přepočteno kurzem opravovaného dokladu', $this->html($credit));

        $isdoc = $this->isdoc($payment);
        $this->assertSame(['5', 'EUR', '25', '7562.50', '302.50'], [$isdoc['Invoice.DocumentType'], $isdoc['Invoice.ForeignCurrencyCode'], $isdoc['Invoice.CurrRate'], $isdoc['LegalMonetaryTotal.PayableAmount'], $isdoc['LegalMonetaryTotal.PayableAmountCurr']]);
        $isdoc = $this->isdoc($invoice);
        $this->assertSame(['1', '6250.00', '0.00', '7562.50', 'DP20260001'], [$isdoc['Invoice.DocumentType'], $isdoc['TaxSubTotal.AlreadyClaimedTaxableAmount'], $isdoc['TaxSubTotal.DifferenceTaxableAmount'], $isdoc['LegalMonetaryTotal.TaxInclusiveAmount'], $isdoc['TaxedDeposit.ID']]);
        $isdoc = $this->isdoc($credit);
        $this->assertSame(['2', '-7562.50', '-302.50', 'FV20260001'], [$isdoc['Invoice.DocumentType'], $isdoc['LegalMonetaryTotal.PayableAmount'], $isdoc['LegalMonetaryTotal.PayableAmountCurr'], $isdoc['OriginalDocumentReference.ID']]);
    }

    /**
     * @description The bank does not answer: the order goes on, the document waits, the menu says so; issuing by hand explains it. VAT of another country needs no CZK.
     * @input No list; an order in EUR paid; issuing by hand; a sale with German VAT; then the bank answers.
     * @output No document, no error of the order, blocked; 422 SHOP_INVOICE_NO_RATE; an invoice without CZK and without ISDOC; the document with the rate of its day.
     */
    public function test_a_document_waits_for_the_rate(): void
    {
        $this->lists = [];
        $order = $this->sale();
        OrderProgress::advance($order->id, OrderProgress::PAY);
        Http::assertNothingSent();
        $this->assertSame([[], true], [$this->documents($order), InvoiceSettings::current()->isBlocked()]);
        $this->postJson("/api/shop/orders/{$order->id}/invoices")->assertStatus(422)->assertJson(['error_code' => 'SHOP_INVOICE_NO_RATE']);
        $abroad = $this->sale(['vat_country' => 'DE']);
        OrderProgress::advance($abroad->id, OrderProgress::PAY);
        $this->assertNull($this->documents($abroad)[0]->data['czk']);
        $this->assertNull(InvoiceIsdoc::render($this->documents($abroad)[0]));

        $this->lists = ['12.06.2026' => '25,000', '16.06.2026' => '24,000'];
        $this->travelTo('2026-06-16 16:00:00');
        $this->artisan('shop:invoices')->assertSuccessful();
        $this->assertSame([25.0, '2026-06-15'], [(float) $this->documents($order)[0]->data['czk']['rate'], $this->documents($order)[0]->supplied_on->toDateString()]);
    }

    /**
     * @description Answers of the bank that are not a list, or an old one, are refused; settings stored with a fixed rate (before patch 0644) use the bank.
     * @input A list three weeks old; an HTML page; stored settings with a fixed rate and the handover by e-mail.
     * @output Nothing stored; the settings without them, savable as they came.
     */
    public function test_wrong_answers_and_older_settings(): void
    {
        $this->lists = ['20.05.2026' => '25,000'];
        $this->artisan('shop:invoices')->assertSuccessful();
        $this->lists = ['<html>' => '1'];
        $this->travel(1)->hours();
        $this->artisan('shop:invoices')->assertSuccessful();
        $this->assertSame(0, DB::table('shop_exchange_rates')->count());

        $this->lists = ['12.06.2026' => '25,000'];
        $this->travel(1)->hours();
        $this->invoicing(['rate_source' => 'fixed', 'fixed_rates' => ['EUR' => 24.5], 'accounting' => 'email', 'accounting_email' => 'ucetni@example.cz']);
        $settings = $this->getJson('/api/shop/invoices/settings')->assertOk()->json('data.settings');
        $this->assertSame([null, false, false], [$settings['accounting'], isset($settings['rate_source']), isset($settings['accounting_email'])]);
        $this->putJson('/api/shop/invoices/settings', $settings)->assertOk()->assertJsonPath('data.rates', [['currency' => 'EUR', 'rate' => 25, 'published' => '2026-06-12', 'source' => 'cnb']]);
        $this->assertArrayNotHasKey('fixed_rates', ShopSiteSetting::first()->invoicing);
    }

    /**
     * @description ISDOC of a document in CZK: no amounts in another currency, both parties, the coupon and the bank account.
     * @input A company buys for CZK; the invoice at the sending, not paid.
     * @output Valid by the schema; rate 1, no …Curr; address split into street and number; due date and account.
     */
    public function test_isdoc_in_czk(): void
    {
        $this->invoicing(['timing' => 'delivery']);
        $coupon = $this->coupon(['code' => 'LETO']);
        $order = $this->sale(['currency' => 'CZK', 'customer_company' => 'Firma a.s.', 'customer_ico' => '87654321', 'customer_dic' => 'CZ87654321', 'coupon_id' => $coupon->id, 'discount_type' => 'percent', 'discount_value' => 10, 'discount_amount' => 24.2, 'final_amount' => 278.3, 'tax_amount' => 48.3]);
        OrderProgress::advance($order->id, OrderProgress::SHIP);
        $invoice = $this->documents($order)[0];
        $isdoc = $this->isdoc($invoice);
        $this->assertStringNotContainsString('Curr>', str_replace('RefCurrRate', '', InvoiceIsdoc::render($invoice)));
        $this->assertSame(['1', '87654321', 'Dlouhá', '5/12a', 'Brno', 'Česko'], [$isdoc['Invoice.CurrRate'], $isdoc['PartyIdentification.ID'], $isdoc['PostalAddress.StreetName'], $isdoc['PostalAddress.BuildingNumber'], $isdoc['PostalAddress.CityName'], $isdoc['Country.Name']]);
        $this->assertSame(['278.30', '42', '123456789', '0800', '2026-06-29'], [$isdoc['LegalMonetaryTotal.PayableAmount'], $isdoc['Payment.PaymentMeansCode'], $isdoc['Details.ID'], $isdoc['Details.BankCode'], $isdoc['Details.PaymentDueDate']]);
        foreach (['Ponožky &lt;velké&gt;', 'Sleva – kupón LETO', '<StreetName>Lipová</StreetName>', '<PostalZone>11000</PostalZone>', 'Ponožky &amp; spol.'] as $part) {
            $this->assertStringContainsString($part, InvoiceIsdoc::render($invoice));
        }
    }

    /**
     * @description The export of a period: a table that can be summed, a package with ISDOC, and with PDFs; limits, permissions, names that look like a formula.
     * @input A sale in EUR and one in CZK by "=cmd"; another period; a wrong period; no permission.
     * @output Columns by the VAT rate, CZK; files in the package; 422; 403.
     */
    public function test_the_export(): void
    {
        $this->artisan('shop:invoices');
        OrderProgress::advance($this->sale(['customer_last_name' => 'Nová', 'customer_first_name' => '=cmd'])->id, OrderProgress::PAY);
        OrderProgress::advance($this->sale(['currency' => 'CZK'], ShopPaymentMethod::CASH_ON_DELIVERY)->id, OrderProgress::SHIP);
        $url = '/api/shop/invoices/export?from=2026-06-01&to=2026-06-30&content=';
        $csv = $this->get($url . 'csv')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
        $rows = array_map(fn (string $line) => str_getcsv($line, ';', '"', ''), array_slice(explode("\n", trim(substr($csv, 3))), 0));
        $first = array_combine($rows[0], $rows[1]);
        $this->assertCount(3, $rows);
        $this->assertSame(['DP20260001', "'=cmd Nová", '250,00', '52,50', '302,50', '25,000000', '1312,50', '7562,50'], array_map(fn (string $column) => $first[$column], ['Číslo', 'Odběratel', 'Základ 21 %', 'DPH 21 %', 'Celkem', 'Kurz', 'DPH v Kč', 'Celkem v Kč']));
        $second = array_combine($rows[0], $rows[2]);
        $this->assertSame(['CZK', '', '52,50', '302,50'], [$second['Měna'], $second['Kurz'], $second['DPH v Kč'], $second['Celkem v Kč']]);

        foreach (['isdoc' => 3, 'all' => 5] as $content => $files) {
            $answer = $this->get($url . $content)->assertOk()->assertHeader('Content-Type', 'application/zip');
            $path = $answer->baseResponse->getFile()->getPathname();
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($path));
            $this->assertSame($files, $zip->numFiles);
            $this->assertStringContainsString('isdoc.cz', (string) $zip->getFromName('isdoc/DP20260001.isdoc'));
            $zip->close();
            @unlink($path);
        }
        $this->getJson('/api/shop/invoices/export?from=2026-05-01&to=2026-05-31&content=csv')->assertStatus(422)->assertJson(['error_code' => 'SHOP_INVOICE_EXPORT_EMPTY']);
        $this->getJson('/api/shop/invoices/export?from=2026-06-30&to=2026-06-01&content=csv')->assertStatus(422);
        $this->signIn($this->userWith(['view-eshop', 'shop-orders-view']));
        $this->getJson($url . 'csv')->assertForbidden();
    }

    /**
     * @description The base of the handover to an accounting program: none is connected, so nothing leaves; a connected one gets the new documents in order, once.
     * @input A document before the switch-on, two after it; no program; an unknown one in the settings; a program that fails, then works.
     * @output Nothing handed over; 422; the documents wait; both in order; the older one never.
     */
    public function test_the_base_for_an_accounting_program(): void
    {
        $this->artisan('shop:invoices');
        OrderProgress::advance($this->sale()->id, OrderProgress::PAY);
        $this->travel(1)->minutes();
        $this->assertSame([], Accounting::keys());
        $this->putJson('/api/shop/invoices/settings', ['accounting' => 'program'] + self::SETTINGS)->assertStatus(422);

        $program = new class implements AccountingConnector {
            /** @var array<int, string> Numbers that came. */
            public static array $came = [];
            public static bool $isDown = true;

            public static function key(): string
            {
                return 'program';
            }

            public function isReady(InvoiceSettings $settings): bool
            {
                return true;
            }

            public function send(ShopInvoice $invoice, InvoiceSettings $settings): void
            {
                self::$isDown ? throw new \RuntimeException('down') : self::$came[] = $invoice->number;
            }
        };
        $this->invoicing(['accounting' => 'program'], ['accounting_from' => now()]);
        OrderProgress::advance($this->sale()->id, OrderProgress::PAY);
        OrderProgress::advance($this->sale()->id, OrderProgress::PAY);
        $this->artisan('shop:invoices')->assertSuccessful();
        $this->assertSame(0, (new Accounting([$program::class]))->run());
        $this->assertSame(0, ShopInvoice::whereNotNull('accounted_at')->count());
        $program::$isDown = false;
        $this->assertSame(2, (new Accounting([$program::class]))->run());
        $this->assertSame(0, (new Accounting([$program::class]))->run());
        $this->assertSame(['DP20260002', 'DP20260003'], $program::$came);
    }
}
