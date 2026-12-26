<?php

/**
 * @file OrderConfirmationEmailTest.php
 * @path api/tests/Apps/Shop/Feature/OrderConfirmationEmailTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the e-shop order confirmation e-mail (Directive 2011/83/EU,
 *   Art. 8(7)): sent after the checkout in the language of the storefront (an unknown language =
 *   Czech), its content (order number, items, prices, shipping / payment, delivery address,
 *   right of withdrawal, terms link), the texts of the admin with the language fallback, a failed
 *   e-mail never failing the order, the admin template API (permission, clean-up) and the texts of
 *   a deleted e-shop language removed.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures; Mail fake; a temporary storage folder with the
 *   e-shop languages cz + en.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopNewOrder;
use App\Apps\Shop\Mail\ShopOrderConfirmation;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/checkout/create-order (e-mail), /api/shop/settings/order-email-template.
 */
class OrderConfirmationEmailTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /** @var string Temporary storage directory of the test. */
    private string $storage;

    /**
     * @var array<string, string> An English template of the admin (the e-mail has no built-in
     *   English since 2026-11 - Czech is the default language, other languages fall back to it).
     */
    private const ENGLISH = [
        'subject' => 'Order confirmation', 'title' => 'Thank you for your order', 'label_total' => 'Total incl. VAT',
        'withdrawal_info' => 'As a consumer you may withdraw from the contract within 14 days of receiving the goods.',
        'terms_link' => 'Terms and conditions',
    ];

    /** @var array<string, int>|null Ids of the product "Mug" and the methods of the orders (created once). */
    private ?array $ids = null;

    /**
     * @description Own storage with the e-shop languages cz + en; the frontend URL of the links.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeCaptcha();
        $this->storage = sys_get_temp_dir() . '/shop-mail-test-' . bin2hex(random_bytes(6));
        mkdir($this->storage . '/app/public/translations/shop', 0777, true);
        file_put_contents($this->storage . '/app/public/translations/languages.json', json_encode([
            ['code' => 'cz', 'module' => 'shop', 'name' => 'Čeština', 'active' => true, 'isBuiltIn' => true],
            ['code' => 'en', 'module' => 'shop', 'name' => 'English', 'active' => true],
            ['code' => 'de', 'module' => 'web', 'name' => 'Deutsch', 'active' => true],
        ]));
        $this->app->useStoragePath($this->storage);
        config(['app.frontend_url' => 'https://shop.example.com/']);
    }

    /**
     * @description Removes the temporary storage.
     * @return void
     */
    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    /**
     * @description Places an order of 2 × "Mug" (121 EUR) with the coupon SAVE10 through the
     *   public checkout.
     * @param array<string, mixed> $overrides Fields of the checkout body.
     * @return \Illuminate\Testing\TestResponse
     */
    private function checkout(array $overrides = [])
    {
        if ($this->ids === null) {
            $this->ids = ['mug' => $this->product(['name' => 'Mug'])->id, 'payment' => $this->paymentMethod()->id, 'shipping' => $this->shippingMethod()->id];
            $this->coupon();
        }

        $body = array_merge([
            'email' => 'Jan@Example.com', 'first_name' => 'Jan', 'last_name' => 'Novák', 'phone' => '777111222',
            'address' => 'Hlavní 1', 'city' => 'Praha', 'postal_code' => '11000', 'country' => 'CZ',
            'payment_method_id' => $this->ids['payment'], 'shipping_method_id' => $this->ids['shipping'],
            'coupon_code' => 'SAVE10', 'notes' => "Ring twice\nThanks", 'terms_accepted' => true,
            'items' => [['product_id' => $this->ids['mug'], 'quantity' => 2]],
        ] + $this->captcha(), $overrides);

        return $this->postJson('/api/shop/checkout/create-order', $body + ['total_amount' => $this->shownTotal($body)]);
    }

    /**
     * @description The checkout queues the confirmation to the buyer in the language of the
     *   storefront; the e-mail carries the whole order and the legal information.
     * @input English texts of the template (ENGLISH); checkout in 'en' with 2 × Mug, coupon 10 %,
     *   shipping PPL 5 EUR, a two-line note.
     * @output 201; order lang 'en'; one ShopOrderConfirmation to jan@example.com; subject
     *   "Order confirmation <number>"; html lang en; number, "Mug", 2, 121.00 €, 242.00 €,
     *   −24.20 € (SAVE10), PPL 5.00 €, Bank transfer, total 222.80 €, address, contact, the note,
     *   withdrawal text, terms link in the language of the order https://shop.example.com/en/tos.
     */
    public function test_checkout_sends_the_confirmation_in_the_storefront_language(): void
    {
        Mail::fake();
        ShopSiteSetting::create([
            'is_shop_active' => true,
            'order_email_subject_i18n' => ['en' => self::ENGLISH['subject']],
            'order_email_title_i18n' => ['en' => self::ENGLISH['title']],
            'order_email_labels_i18n' => ['en' => array_diff_key(self::ENGLISH, array_flip(ShopOrderEmailTemplate::FLAT))],
        ]);
        $number = $this->checkout(['lang' => 'EN'])->assertCreated()->json('data.order_number');
        $order = ShopOrder::where('order_number', $number)->firstOrFail();
        $this->assertSame('en', $order->lang);

        Mail::assertQueued(ShopOrderConfirmation::class, 1);
        Mail::assertQueued(ShopOrderConfirmation::class, function (ShopOrderConfirmation $mail) use ($order, $number) {
            $html = $mail->render();
            $mail->assertHasTo('jan@example.com');
            $mail->assertHasSubject("Order confirmation {$number}");
            foreach (['<html lang="en">', $number, 'Mug', '121.00', '242.00', '−24.20', 'SAVE10', 'PPL', '5.00', 'Bank transfer',
                '222.80', 'Hlavní 1', '11000 Praha', 'jan@example.com', '777111222', 'Jan Novák', 'Ring twice', 'within 14 days',
                'href="https://shop.example.com/en/tos"', 'Terms and conditions', 'Total incl. VAT'] as $expected) {
                $this->assertStringContainsString($expected, $html, $expected);
            }

            return $mail->order->is($order);
        });
    }

    /**
     * @description An order on a company shows the company and its IČO / DIČ in the e-mail (the
     *   Czech label of the template, U-03).
     * @input Czech checkout with is_company, ACME, ico 12345678, dic CZ12345678.
     * @output The e-mail contains "ACME", "IČO / DIČ" and "12345679 / CZ12345678".
     */
    public function test_company_ids_are_in_the_email(): void
    {
        Mail::fake();
        $texts = require app_path('Apps/Shop/Database/Seeders/data/shop_order_email.php');
        ShopSiteSetting::create(['is_shop_active' => true, 'order_email_labels_i18n' => $texts['order_email_labels_i18n']]);
        $this->checkout(['is_company' => true, 'company' => 'ACME', 'ico' => '12345679', 'dic' => 'CZ12345678'])->assertCreated();
        Mail::assertQueued(ShopOrderConfirmation::class, function (ShopOrderConfirmation $mail) {
            $html = $mail->render();
            foreach (['ACME', 'IČO / DIČ', '12345679 / CZ12345678'] as $expected) {
                $this->assertStringContainsString($expected, $html, $expected);
            }
            return true;
        });
    }

    /**
     * @description The e-mail shows the fee of the payment, the pickup point and the VAT by rate; without them
     *   the rows are missing (shop audit 2026-12-24, N-08, N-09, O-11).
     * @input Czech order: 2 × 121 EUR with 10 %, shipping 5 to a pickup point, cash on delivery with the fee 2; an order without them.
     * @output "Poplatek za platbu" 2,00 €, "Výdejní místo" Z-BOX 1, "z toho DPH 21 %" 39,01 €; no such rows.
     */
    public function test_fee_pickup_point_and_vat_rates(): void
    {
        Mail::fake();
        $this->ids = ['mug' => $this->product(['name' => 'Mug'])->id,
            'payment' => $this->paymentMethod(['code' => 'cash_on_delivery', 'price' => 2])->id,
            'shipping' => $this->shippingMethod(['allows_cod' => true, 'requires_pickup_point' => true])->id];
        $this->coupon();
        $this->checkout(['pickup_point' => 'Z-BOX 1', 'total_amount' => 224.8])->assertCreated();
        Mail::assertQueued(ShopOrderConfirmation::class, function (ShopOrderConfirmation $mail) {
            $html = str_replace("\u{00A0}", ' ', $mail->render());
            foreach (['Poplatek za platbu', '2,00 €', 'Výdejní místo', 'Z-BOX 1', 'z toho DPH 21 %', '39,01 €', '224,80 €'] as $expected) {
                $this->assertStringContainsString($expected, $html, $expected);
            }
            return true;
        });

        Mail::fake();
        $this->travel(61)->seconds();
        $this->ids['payment'] = $this->paymentMethod()->id;
        $this->ids['shipping'] = $this->shippingMethod(['code' => 'gls'])->id;
        $this->checkout(['email' => 'eva@example.com'])->assertCreated();
        Mail::assertQueued(ShopOrderConfirmation::class, function (ShopOrderConfirmation $mail) {
            $html = $mail->render();
            $this->assertStringNotContainsString('Poplatek za platbu', $html);
            $this->assertStringNotContainsString('Výdejní místo', $html);
            return true;
        });
    }

    /**
     * @description The migration of the company IDs adds the Czech label of their e-mail row to
     *   the stored labels when it is missing, and keeps an edited one.
     * @input Stored cz labels without the key; down() + up(); then an edited label; up() again
     *   after down().
     * @output label_company_ids "IČO / DIČ"; the edited "IČ / DIČ" kept.
     */
    public function test_migration_adds_the_company_ids_label(): void
    {
        $migration = require app_path('Apps/Shop/Database/Migrations/2026_11_21_000001_shop_company_ids.php');
        $settings = ShopSiteSetting::create(['is_shop_active' => true, 'order_email_labels_i18n' => ['cz' => ['label_total' => 'Celkem']]]);
        $migration->down();
        $migration->up();
        $this->assertSame(['label_total' => 'Celkem', 'label_company_ids' => 'IČO / DIČ'], $settings->fresh()->order_email_labels_i18n['cz']);

        $settings->update(['order_email_labels_i18n' => ['cz' => ['label_company_ids' => 'IČ / DIČ']]]);
        $migration->down();
        $migration->up();
        $this->assertSame('IČ / DIČ', $settings->fresh()->order_email_labels_i18n['cz']['label_company_ids']);
    }

    /**
     * @description A language the e-shop does not have (or none) is stored as Czech; Czech
     *   amounts use a decimal comma.
     * @input Checkout with lang 'xx'; without lang.
     * @output lang 'cz' both times; the e-mail in Czech format ("242,00 €", html lang cs).
     */
    public function test_unknown_language_falls_back_to_czech(): void
    {
        Mail::fake();
        $first = $this->checkout(['lang' => 'xx'])->assertCreated()->json('data.order_number');
        $second = $this->checkout(['email' => 'eva@example.com'])->assertCreated()->json('data.order_number');

        $this->assertSame(['cz', 'cz'], ShopOrder::whereIn('order_number', [$first, $second])->pluck('lang')->all());
        Mail::assertQueued(ShopOrderConfirmation::class, function (ShopOrderConfirmation $mail) {
            $html = $mail->render();
            return str_contains($html, '242,00') && str_contains($html, '<html lang="cs">');
        });
    }

    /**
     * @description The texts of the admin: the language of the order, otherwise Czech (also for an
     *   empty text of the language), otherwise the built-in Czech text - never English.
     * @input Template: cz subject / intro / label_total / withdrawal; en subject, an empty en intro
     *   and label_total. Order in en.
     * @output subject 'Order no.' (en); intro and label_total from cz; label_product the built-in
     *   Czech 'Zboží'; withdrawal from cz; title the built-in Czech one.
     */
    public function test_texts_use_the_language_fallback(): void
    {
        ShopSiteSetting::create([
            'is_shop_active' => true,
            'order_email_subject_i18n' => ['cz' => 'Potvrzení objednávky', 'en' => 'Order no.'],
            'order_email_intro_i18n' => ['cz' => 'děkujeme za objednávku.', 'en' => '  '],
            'order_email_labels_i18n' => ['cz' => ['label_total' => 'Celkem s DPH', 'withdrawal_info' => 'Do 14 dnů můžete odstoupit.'], 'en' => ['label_total' => '']],
        ]);

        $texts = ShopOrderEmailTemplate::forLang('en');
        $this->assertSame('Order no.', $texts['subject']);
        $this->assertSame('děkujeme za objednávku.', $texts['intro']);
        $this->assertSame('Celkem s DPH', $texts['labels']['label_total']);
        $this->assertSame('Zboží', $texts['labels']['label_product']);
        $this->assertSame('Do 14 dnů můžete odstoupit.', $texts['labels']['withdrawal_info']);
        $this->assertSame(ShopOrderEmailTemplate::DEFAULTS['title'], $texts['title']);
    }

    /**
     * @description A failed e-mail never fails the order - it is logged.
     * @input Mailer throws on to().
     * @output 201; the order exists; ShopLog error "Failed to send the order confirmation e-mail".
     */
    public function test_failed_email_does_not_fail_the_order(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP down'));

        $number = $this->checkout()->assertCreated()->json('data.order_number');

        $this->assertTrue(ShopOrder::where('order_number', $number)->exists());
        $this->assertTrue(ShopLog::where('event_type', 'error')->where('description', 'like', 'Failed to send the order confirmation e-mail%')->exists());
    }

    /**
     * @description The template API needs shop-orders-update; it keeps only the e-shop languages
     *   and the known labels, plain text (line breaks only in intro / outro / withdrawal_info) and
     *   drops empty texts; it refuses a template without every Czech text (the default language);
     *   the answer is the stored template with the texts missing per active language.
     * @input No permission: GET; with it: GET empty; PUT with only some Czech texts; PUT with the
     *   complete Czech texts and cz / en / de (web-only) / xx texts, a tag, an unknown label, a
     *   two-line withdrawal text / reminder intro / pay-by label, an empty en intro.
     * @output 403; {} objects, missing: cz and en every key; 422 errors.missing (outro …), nothing
     *   stored; saved subject {cz, en}; title without the tag; intro {cz}; labels cz complete with
     *   label_total, label_pay_by on one line, reminder_intro and withdrawal_info with their line
     *   break (order of DEFAULTS); missing: no cz, en everything but the subject; log entry.
     */
    public function test_admin_template_api(): void
    {
        $this->signIn($this->userWith(['shop-orders-view']));
        $this->getJson('/api/shop/settings/order-email-template')->assertForbidden();

        $this->signIn($this->userWith(['shop-orders-update']));
        $all = array_keys(ShopOrderEmailTemplate::DEFAULTS);
        $this->getJson('/api/shop/settings/order-email-template')->assertOk()
            ->assertExactJson(['data' => array_fill_keys(ShopOrderEmailTemplate::FIELDS, []) + ['missing' => ['cz' => $all, 'en' => $all]]]);

        $this->putJson('/api/shop/settings/order-email-template', [
            'order_email_subject_i18n' => ['cz' => 'Potvrzení'],
            'order_email_labels_i18n'  => ['cz' => ['label_total' => 'Celkem']],
        ])->assertStatus(422)->assertJsonPath('errors.missing.0', 'title')->assertJsonPath('message', ShopOrderEmailTemplate::MISSING_MESSAGE);
        $this->assertNull(ShopSiteSetting::first()?->order_email_subject_i18n);

        $czLabels = array_diff_key(ShopOrderEmailTemplate::DEFAULTS, array_flip(ShopOrderEmailTemplate::FLAT));
        $data = $this->putJson('/api/shop/settings/order-email-template', [
            'order_email_subject_i18n' => ['cz' => 'Potvrzení', 'en' => 'Confirmation', 'de' => 'Bestätigung', 'xx' => 'X'],
            'order_email_title_i18n'   => ['cz' => '<b>Děkujeme</b>'],
            'order_email_intro_i18n'   => ['cz' => "Řádek 1\nŘádek 2", 'en' => '  '],
            'order_email_outro_i18n'   => ['cz' => 'Kontaktujte nás.'],
            'order_email_labels_i18n'  => ['cz' => array_merge($czLabels, ['label_total' => 'Celkem', 'unknown' => 'x', 'withdrawal_info' => "A\nB", 'reminder_intro' => "R\nS", 'label_pay_by' => "P\nQ"]), 'de' => ['label_total' => 'Summe']],
        ])->assertOk()->json('data');

        $this->assertSame(['cz' => 'Potvrzení', 'en' => 'Confirmation'], $data['order_email_subject_i18n']);
        $this->assertSame(['cz' => 'Děkujeme'], $data['order_email_title_i18n']);
        $this->assertSame(['cz' => "Řádek 1\nŘádek 2"], $data['order_email_intro_i18n']);
        $this->assertSame(['cz' => array_merge($czLabels, ['label_total' => 'Celkem', 'label_pay_by' => 'P Q', 'reminder_intro' => "R\nS", 'withdrawal_info' => "A\nB"])], $data['order_email_labels_i18n']);
        $this->assertSame(['en' => array_values(array_diff($all, ['subject']))], $data['missing']);
        $this->assertShopLog('update', 'order confirmation e-mail template');
    }

    /**
     * @description Deleting an e-shop language deletes its texts of the e-mail template.
     * @input Template with cz + en texts; DELETE languages/shop/en.
     * @output Only cz texts left (subject, labels).
     */
    public function test_deleted_language_loses_its_texts(): void
    {
        ShopSiteSetting::create([
            'is_shop_active' => true,
            'order_email_subject_i18n' => ['cz' => 'Potvrzení', 'en' => 'Confirmation'],
            'order_email_labels_i18n' => ['cz' => ['label_total' => 'Celkem'], 'en' => ['label_total' => 'Total']],
        ]);
        $this->signIn($this->userWith(['shop-edit-eshop-update']));

        $this->deleteJson('/api/languages/shop/en')->assertNoContent();

        $settings = ShopSiteSetting::first();
        $this->assertSame(['cz' => 'Potvrzení'], $settings->order_email_subject_i18n);
        $this->assertSame(['cz' => ['label_total' => 'Celkem']], $settings->order_email_labels_i18n);
    }

    /**
     * @description The migration fills the Czech texts of the e-mail into the existing settings
     *   row (its other settings kept); without a row it creates none (BaseDataSeeder does, with
     *   the same texts).
     * @input An inactive row with a message: down() + up(); then no row: down() + up().
     * @output Row still inactive, message kept, Czech subject / labels; then no row.
     */
    public function test_migration_fills_in_the_czech_texts(): void
    {
        $migration = require app_path('Apps/Shop/Database/Migrations/2026_11_14_000000_shop_order_confirmation_email.php');
        ShopSiteSetting::create(['is_shop_active' => false, 'maintenance_message' => 'Inventory']);
        $migration->down();
        $migration->up();

        $settings = ShopSiteSetting::sole();
        $this->assertSame([false, 'Inventory'], [$settings->is_shop_active, $settings->maintenance_message]);
        $this->assertSame('Potvrzení objednávky', $settings->order_email_subject_i18n['cz']);
        $texts = ShopOrderEmailTemplate::forLang('de');
        $this->assertSame('Celkem k úhradě vč. DPH', $texts['labels']['label_total']);
        $this->assertSame('Obchodní podmínky', $texts['labels']['terms_link']);
        $this->assertSame('Total to pay incl. VAT', ShopOrderEmailTemplate::forLang('en')['labels']['label_total']);

        ShopSiteSetting::query()->delete();
        $migration->down();
        $migration->up();
        $this->assertSame(0, ShopSiteSetting::count());
    }

    /**
     * @description The migration of 2026-11 completes the Czech texts of the stored e-shop order
     *   e-mail; without a settings row it creates none.
     * @input A row with empty Czech labels; up(); then no row and up() again.
     * @output Nothing missing in Czech; no row created.
     */
    public function test_migration_completes_the_czech_email_texts(): void
    {
        $path = app_path('Apps/Shop/Database/Migrations/2026_11_29_000000_shop_order_email_czech_complete.php');
        ShopSiteSetting::query()->delete();
        ShopSiteSetting::create(['is_shop_active' => true, 'order_email_labels_i18n' => ['cz' => []]]);

        (require $path)->up();

        $this->assertSame([], ShopOrderEmailTemplate::missingDefaults(ShopSiteSetting::sole()));

        ShopSiteSetting::query()->delete();
        (require $path)->up();
        $this->assertSame(0, ShopSiteSetting::count());
    }

    /**
     * @description A text over its limit is refused with its name, nothing is cut or saved.
     * @input Czech intro of a shipped order with 1501 characters, a label with 201.
     * @output 422 SHOP_EMAIL_TEXT_LONG naming both; no template saved.
     */
    public function test_too_long_text_is_refused(): void
    {
        $this->signIn($this->userWith(['shop-orders-update']));
        $texts = ShopOrderEmailTemplate::DEFAULTS;
        $labels = ['reminder_intro' => str_repeat('a', 1501), 'label_total' => str_repeat('ř', 201)] + array_diff_key($texts, array_flip(ShopOrderEmailTemplate::FLAT));
        $body = ['order_email_labels_i18n' => ['cz' => $labels]];
        foreach (ShopOrderEmailTemplate::FLAT as $field) {
            $body["order_email_{$field}_i18n"] = ['cz' => $texts[$field]];
        }
        $this->putJson('/api/shop/settings/order-email-template', $body)->assertStatus(422)->assertJsonPath('error_code', 'SHOP_EMAIL_TEXT_LONG')
            ->assertJsonPath('errors.too_long', ['reminder_intro (cz): 1501 / 1500', 'label_total (cz): 201 / 200']);
        $this->assertNull(ShopSiteSetting::first()?->order_email_labels_i18n);
    }

    /**
     * @description The shop is told about a new order only when it wants to be, without the data of the buyer.
     * @input A checkout without the address; the address saved in the settings of the sale; another checkout; a wrong and an empty address.
     * @output No e-mail; one ShopNewOrder to the address with the number, the amount and the link, without the name, e-mail and address; 422; null.
     */
    public function test_shop_is_told_about_a_new_order(): void
    {
        Mail::fake();
        $this->checkout()->assertCreated();
        Mail::assertNotQueued(ShopNewOrder::class);

        $this->signIn($this->userWith(['view-eshop', 'shop-sales-settings-view', 'shop-sales-settings-update']));
        $settings = $this->getJson('/api/shop/settings/sales')->assertOk()->assertJsonPath('data.new_order_email', null)->json('data');
        $send = fn (?string $email) => $this->putJson('/api/shop/settings/sales', ['currencies' => $settings['currencies'], 'default_currency' => $settings['default_currency'], 'new_order_email' => $email]);
        $send('nobody')->assertStatus(422);
        $send('orders@example.com')->assertOk()->assertJsonPath('data.new_order_email', 'orders@example.com')->assertJsonPath('data.low_stock_email', null);
        $this->travel(61)->seconds();
        $number = $this->checkout()->assertCreated()->json('data.order_number');
        $id = ShopOrder::where('order_number', $number)->value('id');
        Mail::assertQueued(ShopNewOrder::class, 1);
        Mail::assertQueued(ShopNewOrder::class, function (ShopNewOrder $mail) use ($number, $id) {
            $html = $mail->render();
            foreach ([$number, '222,80', "https://shop.example.com/admin/shop/orders?record={$id}"] as $text) {
                $this->assertStringContainsString($text, $html);
            }
            foreach (['Novák', 'jan@example.com', 'Hlavní 1', '777111222'] as $private) {
                $this->assertStringNotContainsString($private, $html);
            }

            return $mail->hasTo('orders@example.com');
        });
        $send(null)->assertOk()->assertJsonPath('data.new_order_email', null);
    }

    /**
     * @description An order entered by hand has a language: the chosen one, otherwise the one of the last order of the customer; a change renames the goods
     *   for the buyer.
     * @input Orders of a customer: the last one in en; a new order without a language, of an unknown customer, with xx; then changed to cz.
     * @output en with the English name for the buyer; cz; 422; cz without another name.
     */
    public function test_language_of_an_order(): void
    {
        Mail::fake();
        $this->signIn($this->userWith(['shop-orders-create', 'shop-orders-update']));
        [$payment, $shipping] = [$this->paymentMethod()->id, $this->shippingMethod()->id];
        $mug = $this->product(['name' => 'Hrnek', 'translations' => ['name' => ['en' => 'Mug']]]);
        $this->order(null, ['customer_email' => 'eva@example.com', 'lang' => 'en']);
        $body = fn (array $more = []) => $more + ['email' => 'eva@example.com', 'first_name' => 'Eva', 'last_name' => 'Nová', 'phone' => '+420777111222',
            'shipping_address' => 'Dlouhá 1', 'shipping_city' => 'Praha', 'shipping_postal_code' => '11000', 'shipping_country' => 'CZ', 'payment_method_id' => $payment, 'shipping_method_id' => $shipping,
            'status' => 'pending', 'payment_status' => 'pending', 'items' => [['product_id' => $mug->id, 'quantity' => 1, 'unit_price' => 121]]];
        $data = $this->postJson('/api/shop/orders', $body())->assertCreated()->assertJsonPath('data.lang', 'en')->json('data');
        $item = ShopOrder::find($data['id'])->items[0];
        $this->assertSame(['Hrnek', 'Mug'], [$item->product_name, $item->buyerName()]);
        $this->postJson('/api/shop/orders', $body(['email' => 'new@example.com']))->assertCreated()->assertJsonPath('data.lang', 'cz');
        $this->postJson('/api/shop/orders', $body(['lang' => 'xx']))->assertStatus(422)->assertJsonValidationErrors(['lang']);
        $this->putJson("/api/shop/orders/{$data['id']}", ['lang' => 'cz'])->assertOk()->assertJsonPath('data.lang', 'cz');
        $this->assertSame('Hrnek', $item->fresh()->buyerName());
    }

    /**
     * @description English texts come with the release; the ones of the administrator stay.
     * @input An e-shop with an own English greeting and nothing else in English; the migration twice.
     * @output The greeting kept, nothing missing in English, the Czech texts untouched.
     */
    public function test_english_texts_come_with_the_release(): void
    {
        ShopSiteSetting::query()->delete();
        $settings = ShopSiteSetting::create(['is_shop_active' => true, 'order_email_subject_i18n' => ['cz' => 'Můj předmět'], 'order_email_labels_i18n' => ['cz' => ['greeting' => 'Ahoj'], 'en' => ['greeting' => 'Hi there', 'terms_link' => ' ']]]);
        $migration = require base_path('app/Apps/Shop/Database/Migrations/2027_01_02_000001_shop_order_email_english.php');
        $migration->up();
        $migration->up();
        $settings->refresh();
        $this->assertSame([], ShopOrderEmailTemplate::missingIn($settings, 'en'));
        $this->assertSame(['Hi there', 'Terms and conditions'], [$settings->order_email_labels_i18n['en']['greeting'], $settings->order_email_labels_i18n['en']['terms_link']]);
        $this->assertSame([['greeting' => 'Ahoj'], 'Můj předmět'], [$settings->order_email_labels_i18n['cz'], $settings->order_email_subject_i18n['cz']]);
        $this->assertSame(array_keys(ShopOrderEmailTemplate::DEFAULTS), array_keys(ShopOrderEmailTemplate::ENGLISH));
    }

    /**
     * @description The payment and shipping methods of the installation get their English texts.
     * @input Default cash and card, a renamed cash on delivery, a default pickup with an own English name; the migration twice.
     * @output English of the untouched ones; nothing for the renamed name; the own English name kept.
     */
    public function test_default_methods_get_english_texts(): void
    {
        $data = fn (string $file) => collect(require base_path("app/Apps/Shop/Database/Seeders/data/{$file}.php"))->keyBy('code');
        $payments = $data('shop_payment_methods');
        ShopPaymentMethod::query()->forceDelete();
        ShopShippingMethod::query()->forceDelete();
        foreach (['cash', 'stripe_card', 'cash_on_delivery'] as $code) {
            ShopPaymentMethod::create(array_diff_key($payments[$code], array_flip(['image', 'default_image', 'translations'])) + ['price' => 0]);
        }
        ShopPaymentMethod::where('code', 'cash_on_delivery')->update(['name' => 'Dobírka PPL']);
        ShopShippingMethod::create(['translations' => ['name' => ['en' => 'Our store']]] + $data('shop_shipping_methods')['local_pickup']);

        $migration = require base_path('app/Apps/Shop/Database/Migrations/2027_01_02_000002_shop_default_methods_english.php');
        $migration->up();
        $migration->up();

        $english = fn (string $code, string $field) => ShopPaymentMethod::where('code', $code)->sole()->translations[$field]['en'] ?? null;
        $this->assertSame(['Cash on personal pickup', 'Card payment online', null], [$english('cash', 'name'), $english('stripe_card', 'name'), $english('cash_on_delivery', 'name')]);
        $this->assertStringContainsString('courier', $english('cash_on_delivery', 'description'));
        $this->assertSame(['Our store', 'You pick up the order in person at our store. Free of charge.'], [ShopShippingMethod::sole()->textIn('name', 'en'), ShopShippingMethod::sole()->textIn('description', 'en')]);
    }
}
