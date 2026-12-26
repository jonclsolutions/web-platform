<?php

/**
 * @file CartReminderTest.php
 * @path tests/Apps/Shop/Feature/CartReminderTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reminder of an unfinished purchase: only with a consent, once, a day later, never after an order or a refusal; the links; personal data. And the goods of a list of favourites.
 * @dependencies ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopCartReminderConfirmMail;
use App\Apps\Shop\Mail\ShopCartReminderMail;
use App\Apps\Shop\Models\ShopCartReminder;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Services\CartReminders;
use App\Apps\Shop\Services\CustomerDataExport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

class CartReminderTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /** @var string */
    private const URL = '/api/shop/public/cart-reminders';

    /**
     * @description An e-shop with everything on.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->fakeCaptcha();
        $this->shopLanguages();
        config(['app.frontend_url' => 'https://shop.example.com']);
        $this->travelTo('2026-06-15 10:00:00');
        ShopSiteSetting::create(['is_shop_active' => true, 'switched_off' => []]);
    }

    /** @description The customer ticks the reminder. */
    private function ask(array $items, string $email = 'Eva@Example.com', array $more = []): TestResponse
    {
        return $this->postJson(self::URL, $more + ['email' => $email, 'consent' => true, 'items' => $items]);
    }

    /** @description The customer ticks the reminder and opens the link of the confirmation. */
    private function askAndConfirm(array $items, string $email = 'Eva@Example.com', array $more = []): TestResponse
    {
        $answer = $this->ask($items, $email, $more)->assertOk();
        $this->postJson(self::URL . '/confirm', ['token' => $this->confirmations()->last()->token])->assertOk()->assertJsonPath('data.confirmed', true);

        return $answer;
    }

    /** @description Confirmation e-mails sent so far. @return Collection<int, ShopCartReminderConfirmMail> */
    private function confirmations(): Collection
    {
        return Mail::queued(ShopCartReminderConfirmMail::class);
    }

    /**
     * @description One e-mail a day later with what can still be bought.
     * @input A cart with a variant, sold-out goods; the command after 23 hours, 24 hours and again; another wish of the same address.
     * @output Nothing; one e-mail marked as a commercial message with both links; nothing more.
     */
    public function test_one_reminder_a_day_later(): void
    {
        $shirt = $this->product(['name' => 'Tričko', 'translations' => ['name' => ['en' => 'T-shirt']]]);
        $small = $this->variant($shirt, ['variant_name' => 'S', 'stock_quantity' => 3]);
        $gone = $this->product(['name' => 'Vyprodané', 'stock_quantity' => 0]);
        $items = [['product_id' => $shirt->id, 'product_variant_id' => $small->id, 'quantity' => 2], ['product_id' => $gone->id, 'quantity' => 1]];
        $this->askAndConfirm($items, more: ['lang' => 'en']);

        $this->travel(23)->hours();
        $this->artisan('shop:cart-reminders')->assertSuccessful();
        Mail::assertNotQueued(ShopCartReminderMail::class);
        $this->travel(1)->hours();
        $this->artisan('shop:cart-reminders')->assertSuccessful();
        $this->artisan('shop:cart-reminders')->assertSuccessful();
        Mail::assertQueued(ShopCartReminderMail::class, 1);
        Mail::assertQueued(ShopCartReminderMail::class, function (ShopCartReminderMail $mail) use ($items) {
            $html = $mail->render();
            $this->assertStringContainsString('commercial message', $mail->envelope()->subject);
            foreach (['T-shirt – S', '2 pcs', 'https://shop.example.com/en/shop/cart#reminder=' . $mail->token, '#forget=' . $mail->token] as $text) {
                $this->assertStringContainsString($text, $html);
            }
            $this->assertStringNotContainsString('Vyprodané', $html);
            $this->postJson(self::URL . '/cart', ['token' => $mail->token])->assertOk()->assertJsonPath('data.0', $items[0]);
            $this->postJson(self::URL . '/forget', ['token' => $mail->token])->assertNoContent();

            return $mail->hasTo('eva@example.com');
        });
        $this->assertSame(0, ShopCartReminder::count());
    }

    /**
     * @description Who has just got one gets no other; the answer does not tell it.
     * @input A sent reminder, another wish of the same address, the command a day later.
     * @output The same kind of answer; no second e-mail.
     */
    public function test_no_second_reminder(): void
    {
        $item = [['product_id' => $this->product()->id, 'quantity' => 1]];
        $this->askAndConfirm($item);
        $this->travel(24)->hours();
        $this->assertSame(1, app(CartReminders::class)->run());
        $token = $this->ask($item)->assertOk()->json('data.token');
        $this->assertSame(40, strlen($token));
        $this->postJson(self::URL . '/cart', ['token' => $token])->assertOk()->assertJsonPath('data', []);
        $this->travel(24)->hours();
        $this->assertSame(0, app(CartReminders::class)->run());
    }

    /**
     * @description When nothing is stored or sent.
     * @input Without the consent; a wish taken back; another address of the same page; an old cart after an outage; the part switched off.
     * @output 422; no row; one row of the new address; deleted without an e-mail; 404 and the waiting ones deleted.
     */
    public function test_no_reminder(): void
    {
        $item = [['product_id' => $this->product()->id, 'quantity' => 1]];
        $this->ask($item, more: ['consent' => false])->assertStatus(422);
        $token = $this->ask($item, 'eva@exmaple.com')->json('data.token');
        $token = $this->ask($item, more: ['replaces' => $token])->assertOk()->json('data.token');
        $this->assertSame(['eva@example.com'], ShopCartReminder::pluck('email')->all());
        $this->postJson(self::URL . '/forget', ['token' => $token])->assertNoContent();
        $this->assertSame(0, ShopCartReminder::count());

        $this->askAndConfirm($item);
        $this->travel(80)->hours();
        $this->assertSame(0, app(CartReminders::class)->run());
        $this->assertSame(0, ShopCartReminder::count());

        $this->askAndConfirm($item);
        ShopSiteSetting::first()->update(['switched_off' => ['cart-reminders']]);
        $this->ask($item)->assertNotFound();
        $this->travel(24)->hours();
        $this->assertSame(0, app(CartReminders::class)->run());
        $this->assertSame(0, ShopCartReminder::count());
        Mail::assertNotQueued(ShopCartReminderMail::class);
    }

    /**
     * @description Without the click in the mailbox nothing is sent; the secret for it is only in the e-mail.
     * @input A wish; the secret of the page used as the one of the e-mail; two days; the real one twice; an old one after three days.
     * @output One e-mail that offers no goods; refused; no reminder; confirmed both times, the reminder a day after it; refused.
     */
    public function test_the_mailbox_confirms_the_wish(): void
    {
        $item = [['product_id' => $this->product(['name' => 'Hrnek'])->id, 'quantity' => 1]];
        $page = $this->ask($item)->assertOk()->assertJsonPath('data.confirmed', false)->json('data.token');
        $mail = $this->confirmations()->sole();
        $html = $mail->render();
        $this->assertTrue($mail->hasTo('eva@example.com'));
        $this->assertStringContainsString("https://shop.example.com/cs/shop/cart#confirm={$mail->token}", $html);
        $this->assertStringNotContainsString('Hrnek', $html);
        $confirm = fn (string $token) => $this->postJson(self::URL . '/confirm', ['token' => $token])->assertOk()->json('data.confirmed');
        $this->assertFalse($confirm($page));
        $this->travel(48)->hours();
        $this->assertSame(0, app(CartReminders::class)->run());
        $this->assertTrue($confirm($mail->token));
        $this->travel(23)->hours();
        $this->assertTrue($confirm($mail->token));
        $this->assertSame(0, app(CartReminders::class)->run());
        $this->travel(1)->hours();
        $this->assertSame(1, app(CartReminders::class)->run());

        $this->ask($item, 'jan@example.com')->assertOk();
        $this->travel(73)->hours();
        app(CartReminders::class)->run();
        $this->assertFalse($confirm($this->confirmations()->last()->token));
        $this->assertSame(1, ShopCartReminder::count());
    }

    /**
     * @description A changed cart needs no new confirmation; another address does; nobody floods a mailbox.
     * @input A confirmed wish with a changed cart of the same page; the same address from another page; another address of the page; the wish repeated from new pages.
     * @output No other e-mail and confirmed; a new confirmation is asked for; the first address is gone; three e-mails a day at most.
     */
    public function test_when_the_confirmation_is_asked_for(): void
    {
        $id = $this->product(['stock_quantity' => 9])->id;
        $items = fn (int $quantity) => [['product_id' => $id, 'quantity' => $quantity]];
        $token = $this->askAndConfirm($items(1))->json('data.token');
        $this->ask($items(3), more: ['replaces' => $token])->assertOk()->assertExactJson(['data' => ['token' => $token, 'confirmed' => true]]);
        $this->assertSame([3, 1], [ShopCartReminder::first()->items[0]['quantity'], $this->confirmations()->count()]);

        $second = $this->ask($items(1))->assertOk()->assertJsonPath('data.confirmed', false)->json('data.token');
        $this->assertNull(ShopCartReminder::first()->confirmed_at);
        $this->assertCount(2, $this->confirmations());
        $this->ask($items(1), 'jan@example.com', ['replaces' => $second])->assertOk();
        $this->assertSame(['jan@example.com'], ShopCartReminder::pluck('email')->all());
        $this->ask($items(1));
        $this->ask($items(1));
        $this->assertCount(4, $this->confirmations());
        $this->travel(25)->hours();
        $this->ask($items(1));
        $this->assertCount(5, $this->confirmations());
    }

    /**
     * @description The wish that came at the same moment as the order is not a reminder of anything.
     * @input A wish stored after the order was placed in the same minute; a day later.
     * @output No e-mail, no row.
     */
    public function test_no_reminder_of_a_finished_purchase(): void
    {
        $mug = $this->product();
        $this->askAndConfirm([['product_id' => $mug->id, 'quantity' => 1]]);
        $this->order(null, ['customer_email' => 'eva@example.com'], [[$mug, 1]]);
        $this->travel(24)->hours();
        $this->assertSame(0, app(CartReminders::class)->run());
        $this->assertSame(0, ShopCartReminder::count());
    }

    /**
     * @description A finished purchase and personal data.
     * @input A wish and an order with the same address; a wish of a customer, the export and the erasure.
     * @output No reminder after the order; the export has it; it goes with the customer.
     */
    public function test_order_and_personal_data(): void
    {
        $mug = $this->product(['stock_quantity' => 5]);
        $item = [['product_id' => $mug->id, 'quantity' => 1]];
        $this->ask($item, 'JAN@example.com');
        $body = ['email' => 'jan@example.com', 'first_name' => 'Jan', 'last_name' => 'Novák', 'phone' => '777111222', 'address' => 'Hlavní 1', 'city' => 'Brno', 'postal_code' => '60200', 'country' => 'CZ',
            'payment_method_id' => $this->paymentMethod()->id, 'shipping_method_id' => $this->shippingMethod()->id, 'terms_accepted' => true, 'items' => $item] + $this->captcha();
        $this->postJson('/api/shop/checkout/create-order', $body + ['total_amount' => $this->shownTotal($body)])->assertCreated();
        $this->assertSame(0, ShopCartReminder::count());

        $customer = $this->customer(['email' => 'eva@example.com']);
        $this->askAndConfirm($item);
        $export = CustomerDataExport::of($customer)['cart_reminder'];
        $this->assertSame([$mug->id, '2026-06-15T10:00:00.000000Z'], [$export['items'][0]['product_id'], $export['confirmed_at']]);
        $customer->anonymize();
        $this->assertSame(0, ShopCartReminder::count());
    }

    /**
     * @description Goods of the favourites and what the storefront is told.
     * @input Three products, the ids of two and an unknown one; the parts switched off.
     * @output Only the two; the settings say what to offer.
     */
    public function test_favorites(): void
    {
        [$a, $b] = [$this->product(['name' => 'A']), $this->product(['name' => 'B'])];
        $this->product(['name' => 'C']);
        $rows = $this->getJson("/api/shop/public/products?ids={$b->id},{$a->id},999,x&sort_by=name&sort_direction=asc")->assertOk()->json('data');
        $this->assertSame(['A', 'B'], array_column($rows, 'name'));
        $this->getJson('/api/shop/public/settings')->assertOk()->assertJsonPath('data.favorites', true)->assertJsonPath('data.cart_reminders', true);
        ShopSiteSetting::first()->update(['switched_off' => ['favorites', 'cart-reminders']]);
        $this->getJson('/api/shop/public/settings')->assertOk()->assertJsonPath('data.favorites', false)->assertJsonPath('data.cart_reminders', false);
    }
}
