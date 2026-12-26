<?php

/**
 * @file WithdrawalTest.php
 * @path api/tests/Apps/Shop/Feature/WithdrawalTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Withdrawal from the contract online (§ 1830a of the Czech Civil Code, shop audit
 *   2026-12-24, P-02): the public form with its confirmation e-mail, no answer about whose order it
 *   is, no personal data in the log, availability during maintenance; the administration (list,
 *   settling), the calendar and the order; the link in the order confirmation; unpaid orders;
 *   retention and erasure of a customer.
 * @dependencies ShopFixtures, CommonFixtures (captcha of the public forms).
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopOrderConfirmation;
use App\Apps\Shop\Mail\ShopWithdrawalReceived;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Models\ShopWithdrawal;
use App\Apps\Shop\Services\ShopRetentionSource;
use App\Apps\Shop\Services\UnpaidOrders;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/public/withdrawals and /api/shop/withdrawals.
 */
class WithdrawalTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /** @description Catches the e-mails; the captcha accepts the test token. @return void */
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->fakeCaptcha();
    }

    /**
     * @description Sends the public form.
     * @param array<string, mixed> $data Field overrides.
     * @return TestResponse
     */
    private function send(array $data = []): TestResponse
    {
        $this->travel(61)->seconds(); // limit of the public forms per minute

        return $this->postJson('/api/shop/public/withdrawals', $data + ['name' => 'Jan Novák', 'email' => 'jan@example.com', 'order_number' => '2026120001'] + $this->captcha());
    }

    /**
     * @description A stored withdrawal without sending the form.
     * @param array<string, mixed> $attributes Column overrides.
     * @return ShopWithdrawal
     */
    private function withdrawal(array $attributes = []): ShopWithdrawal
    {
        return ShopWithdrawal::create($attributes + ['order_number' => '1', 'name' => 'Jan', 'email' => 'jan@example.com'])->fresh();
    }

    /**
     * @description The form stores the withdrawal, links the order (number with spaces, e-mail in
     *   another case) and at once queues the confirmation with a copy of the withdrawal and the date
     *   and time; the log says which order, never who.
     * @input Order of jan@example.com; "# 2026 12…", "Jan@Example.com", scope "1× hrnek <b>"; then without scope, lang en.
     * @output 201 {submitted_at, order_number}; row linked, status new; e-mail to the address with the statement,
     *   number, scope escaped, name, time 14:05:09; "Celá objednávka"; log without name / e-mail / scope.
     */
    public function test_form_stores_and_confirms_the_withdrawal(): void
    {
        $order = $this->order($this->customer(['email' => 'jan@example.com']));
        $number = $order->order_number;
        $this->travelTo('2026-12-24 13:04:08');

        $this->send(['email' => 'Jan@Example.com', 'order_number' => '# ' . substr($number, 0, 4) . ' ' . substr($number, 4), 'scope' => '1× hrnek <b>'])->assertCreated()
            ->assertExactJson(['data' => ['submitted_at' => '2026-12-24T13:05:09.000000Z', 'order_number' => '# ' . substr($number, 0, 4) . ' ' . substr($number, 4)]]);

        $row = ShopWithdrawal::sole();
        $this->assertSame([$order->id, 'new', 'cz', '1× hrnek <b>'], [$row->order_id, $row->fresh()->status, $row->lang, $row->scope]);
        Mail::assertQueued(ShopWithdrawalReceived::class, function (ShopWithdrawalReceived $mail) {
            $html = $mail->render();
            $this->assertTrue($mail->hasTo('Jan@Example.com'));
            $this->assertSame('Potvrzení o přijetí odstoupení od smlouvy', $mail->envelope()->subject);
            foreach (['Oznamuji, že odstupuji od kupní smlouvy', '1× hrnek &lt;b&gt;', 'Jan Novák', '24.12.2026 14:05:09'] as $text) {
                $this->assertStringContainsString($text, $html);
            }

            return true;
        });
        $log = ShopLog::latest('id')->first();
        $this->assertSame("Withdrawal from the contract received for order {$number}.", $log->description);
        foreach (['Novák', 'xample.com', 'hrnek'] as $personal) {
            $this->assertStringNotContainsString($personal, json_encode($log->getAttributes(), JSON_UNESCAPED_UNICODE));
        }

        $this->send(['order_number' => $number])->assertCreated();
        $this->assertStringContainsString('Celá objednávka', (new ShopWithdrawalReceived(ShopWithdrawal::latest('id')->first()))->render());
    }

    /**
     * @description SECURITY: the answer does not say whether the order exists or whose it is; such a
     *   withdrawal is stored without the order and confirmed too, what the visitor typed as the number
     *   is not in the log.
     * @input Order of eva@example.com sent with jan@example.com; an unknown number "KONEC-9".
     * @output 201 of the same shape twice; order_id null; two confirmations; log "its order was not found".
     */
    public function test_unmatched_withdrawal_is_accepted_and_not_disclosed(): void
    {
        $order = $this->order($this->customer());

        foreach ([$order->order_number, 'KONEC-9'] as $number) {
            $this->assertSame(['submitted_at', 'order_number'], array_keys($this->send(['order_number' => $number])->assertCreated()->json('data')));
        }
        $this->assertSame([null, null], ShopWithdrawal::pluck('order_id')->all());
        Mail::assertQueued(ShopWithdrawalReceived::class, 2);
        $this->assertShopLog('create', 'its order was not found');
        $this->assertStringNotContainsString('KONEC-9', json_encode(ShopLog::all()));
    }

    /**
     * @description The function is available during maintenance; the form has the protection of the
     *   public forms; only the data the law allows are required; a failed e-mail does not refuse the withdrawal.
     * @input Shop in maintenance; no captcha; honeypot; {}; too long values; mailer failing.
     * @output 201; 422 captcha_required; 204 and nothing stored; 422 name, order_number, email only; 422; 201 + log 'error'.
     */
    public function test_availability_protection_and_validation(): void
    {
        ShopSiteSetting::create(['is_shop_active' => false]);
        $this->getJson('/api/shop/public/products')->assertStatus(503);
        $this->send()->assertCreated();

        $this->travel(61)->seconds();
        $this->postJson('/api/shop/public/withdrawals', ['name' => 'Jan', 'email' => 'jan@example.com', 'order_number' => '1'])->assertStatus(422)->assertJsonPath('captcha_required', true);
        $this->send(['jsw_hp' => 'bot'])->assertNoContent();
        $this->assertSame(1, ShopWithdrawal::count());
        $this->assertSame(['name', 'order_number', 'email'], array_keys($this->send(['name' => '', 'email' => '', 'order_number' => ''])->assertStatus(422)->json('errors')));
        $this->send(['name' => str_repeat('x', 201), 'scope' => str_repeat('x', 1001), 'order_number' => ['x']])->assertStatus(422)->assertJsonValidationErrors(['name', 'scope', 'order_number']);

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP down'));
        $this->send(['email' => 'eva@example.com'])->assertCreated();
        $this->assertShopLog('error', 'Failed to send the confirmation of a withdrawal: SMTP down');
    }

    /**
     * @description Administration: list (permission, newest first, search, filter, preset, export), detail,
     *   settling and opening again; what the consumer sent cannot be changed; the order shows the withdrawal.
     * @input A (2026-12-01, order of Jan), B (unmatched, settled); PUT {status, note, name}; PUT new; PUT x; /999.
     * @output 401 / 403; [B, A]; matched flags; refund_by 2026-12-15; resolved_at set and cleared, name unchanged; 422; 404; withdrawal_at.
     */
    public function test_administration(): void
    {
        $this->getJson('/api/shop/withdrawals')->assertStatus(401);
        $this->signIn($this->userWith(['shop-products-view']));
        $this->getJson('/api/shop/withdrawals')->assertStatus(403);

        $this->travelTo('2026-12-01 10:00:00');
        $order = $this->order($this->customer(['email' => 'jan@example.com']));
        $a = $this->withdrawal(['order_id' => $order->id, 'order_number' => $order->order_number]);
        $this->travelTo('2026-12-02 10:00:00');
        $b = $this->withdrawal(['order_number' => 'X-1', 'name' => 'Eva', 'status' => 'resolved']);

        $this->signIn($this->userWith(['shop-orders-view']));
        $ids = fn (string $query) => array_column($this->getJson("/api/shop/withdrawals?{$query}")->assertOk()->json('data'), 'id');
        $this->assertSame([$b->id, $a->id], $ids(''));
        $this->assertSame([$b->id], $ids('search=x-1'));
        $this->assertSame([$a->id], $ids('preset=open'));
        $this->assertSame([$a->id, $b->id], $ids('no_pagination=1&sort_by=created_at&sort_direction=asc'));
        $this->getJson("/api/shop/withdrawals/{$a->id}")->assertJsonPath('data.matched', true)->assertJsonPath('data.refund_by', '2026-12-15T10:00:00.000000Z');
        $this->getJson("/api/shop/withdrawals/{$b->id}")->assertJsonPath('data.matched', false);
        $this->getJson('/api/shop/withdrawals/999')->assertStatus(404);
        $this->getJson("/api/shop/orders/{$order->id}")->assertJsonPath('data.withdrawal_at', '2026-12-01T10:00:00.000000Z');
        $this->putJson("/api/shop/withdrawals/{$a->id}", ['status' => 'resolved'])->assertStatus(403);

        $this->signIn($this->userWith(['shop-orders-update']));
        $this->putJson("/api/shop/withdrawals/{$a->id}", ['status' => 'resolved', 'note' => 'Refunded', 'name' => 'Hacked'])->assertOk()
            ->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.note', 'Refunded')->assertJsonPath('data.name', 'Jan')->assertJsonPath('data.resolved_at', '2026-12-02T10:00:00.000000Z');
        $this->assertStringNotContainsString('Refunded', json_encode(ShopLog::all()));
        $this->putJson("/api/shop/withdrawals/{$a->id}", ['status' => 'new'])->assertOk()->assertJsonPath('data.resolved_at', null);
        $this->putJson("/api/shop/withdrawals/{$a->id}", ['status' => 'x'])->assertStatus(422);
    }

    /**
     * @description The order confirmation links the form with the number filled in - in the language of the
     *   order and without personal data; whoever withdrew gets no payment reminder and no cancellation.
     * @input Order in cz; two overdue bank transfers, one with a withdrawal.
     * @output Link /cs/shop/withdrawal?order=<number> "Odstoupit od smlouvy online"; only the other one cancelled.
     */
    public function test_order_links_the_form_and_unpaid_orders_leave_it_alone(): void
    {
        $bank = $this->paymentMethod(['code' => 'bank_transfer_cz']);
        $order = $this->order(null, ['payment_method_id' => $bank->id, 'customer_email' => 'jan@example.com', 'lang' => 'cz']);
        $html = (new ShopOrderConfirmation($order))->render();
        $this->assertStringContainsString("/cs/shop/withdrawal?order={$order->order_number}\"", $html);
        $this->assertStringContainsString('Odstoupit od smlouvy online', $html);

        $other = $this->order(null, ['payment_method_id' => $bank->id, 'customer_email' => 'eva@example.com']);
        ShopOrder::query()->update(['created_at' => now()->subDays(30)]);
        $this->withdrawal(['order_id' => $order->id]);
        $this->assertSame(1, (new UnpaidOrders())->run()['canceled']);
        $this->assertSame(['pending', 'canceled'], [$order->fresh()->status, $other->fresh()->status]);
    }

    /**
     * @description Personal data are not kept longer than needed: the retention deletes settled
     *   withdrawals after the period, never open ones; erasing a customer deletes the settled ones of his orders.
     * @input Settled 4 years ago, settled yesterday, open 4 years old; cut-off 3 years; customer with a settled and an open one.
     * @output 1 deleted, the others stay; after anonymize() only the open one of the customer.
     */
    public function test_retention_and_erasure(): void
    {
        $old = $this->withdrawal(['status' => 'resolved', 'resolved_at' => now()->subYears(4)]);
        $recent = $this->withdrawal(['status' => 'resolved', 'resolved_at' => now()->subDay()]);
        $open = $this->withdrawal();
        $source = new ShopRetentionSource();
        $this->assertSame(1095, $source->defaults()['shop_withdrawals']);
        $this->assertSame(1, $source->purge(ShopRetentionSource::WITHDRAWALS, now()->subDays(1095)));
        $this->assertSame([null, true, true], [$old->fresh(), $recent->fresh() !== null, $open->fresh() !== null]);

        $customer = $this->customer();
        $order = $this->order($customer);
        $settled = $this->withdrawal(['order_id' => $order->id, 'status' => 'resolved']);
        $waiting = $this->withdrawal(['order_id' => $order->id]);
        $customer->anonymize();
        $this->assertNull($settled->fresh());
        $this->assertNotNull($waiting->fresh());
    }

    /**
     * @description The 14 days for the refund are watched: 4 days before their end the shop gets a notification, the day is in the calendar.
     * @input Withdrawals 11, 9 and 20 days old, a settled one 12 days old.
     * @output Preset due and the notification: the ones 20 and 11 days old; the calendar has the last day of the ones which are not over.
     */
    public function test_the_period_for_the_refund_is_watched(): void
    {
        $at = function (string $day, string $number, string $status = 'new'): ShopWithdrawal {
            $this->travelTo("{$day} 10:00:00");

            return $this->withdrawal(['order_number' => $number, 'status' => $status]);
        };
        [$over, $settled, $soon, $later] = [$at('2026-11-30', 'A'), $at('2026-12-08', 'B', 'resolved'), $at('2026-12-09', 'C'), $at('2026-12-11', 'D')];
        $this->travelTo('2026-12-20 10:00:00');
        $this->signIn($this->userWith(['view-eshop', 'shop-orders-view']));

        $this->assertSame([$soon->id, $over->id], array_column($this->getJson('/api/shop/withdrawals?preset=due')->assertOk()->json('data'), 'id'));
        $kind = collect($this->getJson('/api/core/notifications')->json('data.kinds'))->firstWhere('kind', 'shop_withdrawals_due');
        $this->assertSame([2, '/admin/shop/withdrawals?preset=due'], [$kind['count'], $kind['link']]);
        $events = $this->getJson('/api/core/agenda?from=2026-12-01&to=2026-12-31')->assertOk()->json('data.events');
        $this->assertSame([['withdrawal_refund', '2026-12-23', 'C'], ['withdrawal_refund', '2026-12-25', 'D']],
            array_values(array_filter(array_map(fn ($event) => [$event['type'], $event['date'], $event['subject']], $events), fn ($event) => $event[1] >= '2026-12-20')));
        $this->assertNotContains($settled->order_number, array_column($events, 'subject'));
    }
}
