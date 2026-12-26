<?php

/**
 * @file PersonalDataTest.php
 * @path api/tests/Apps/Shop/Feature/PersonalDataTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Personal data of the buyers (GDPR): how long they stay in the orders and customers, what an erasure removes and the export
 *   of the data of a customer.
 * @dependencies Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopWithdrawal;
use App\Apps\Shop\Services\ShopRetentionSource;
use App\Models\Core\CoreRecordHistory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description ShopRetentionSource, ShopOrder::anonymize(), POST /api/shop/customers/{id}/export-data.
 */
class PersonalDataTest extends TestCase
{
    use ShopFixtures;

    /** @var array<string, string> Contact of the buyer in an order. */
    private const CONTACT = [
        'customer_first_name' => 'Eva', 'customer_last_name' => 'Nova', 'customer_email' => 'eva@example.com', 'customer_phone' => '777111222',
        'shipping_address' => 'Main 1', 'shipping_city' => 'Praha', 'shipping_postal_code' => '11000', 'shipping_country' => 'CZ',
        'customer_note' => 'Ring twice', 'notes' => 'VIP', 'tracking_number' => 'CZ1',
    ];

    /**
     * @description An order of the buyer.
     * @param array<string, mixed> $attributes Column overrides.
     * @param string|null $created Time of the order (and of its last change).
     */
    private function sale(array $attributes, ?string $created = null, ?ShopCustomer $customer = null): ShopOrder
    {
        $order = $this->order($customer ?? $this->customer(['email' => uniqid() . '@example.com']), $attributes + self::CONTACT);
        if ($created) {
            DB::table('shop_orders')->where('id', $order->id)->update(['created_at' => $created, 'updated_at' => $created]);
        }

        return $order->fresh();
    }

    /**
     * @description Canceled orders nobody paid lose their personal data after the period; paid, refunded and open ones stay, and so does
     *   one with a withdrawal that waits for the shop.
     * @input Seven old orders and a young canceled one.
     * @output Only the old canceled unpaid one erased: no contact, history only "anonymized", the number and the amount stay.
     */
    public function test_unpaid_orders(): void
    {
        $this->travelTo('2026-12-24 12:00:00');
        $old = '2026-01-10 10:00:00';
        $gone = $this->sale(['status' => 'canceled', 'payment_status' => 'unpaid'], $old);
        $this->sale(['status' => 'canceled', 'payment_status' => 'unpaid']);
        $this->sale(['status' => 'canceled', 'payment_status' => 'refunded'], $old);
        DB::table('shop_orders')->where('id', $this->sale(['status' => 'canceled', 'payment_status' => 'unpaid'], $old)->id)->update(['paid_at' => $old, 'updated_at' => $old]);
        $this->sale(['status' => 'pending', 'payment_status' => 'pending'], $old);
        $online = $this->sale(['status' => 'canceled', 'payment_status' => 'unpaid'], $old);
        DB::table('shop_payments')->insert(['order_id' => $online->id, 'amount' => 1, 'status' => 'completed', 'paid_at' => $old]);
        $waiting = $this->sale(['status' => 'canceled', 'payment_status' => 'unpaid'], $old);
        ShopWithdrawal::create(['order_id' => $waiting->id, 'order_number' => '1', 'name' => 'Eva', 'email' => 'eva@example.com']);
        DB::table('shop_payments')->insert(['order_id' => $gone->id, 'amount' => 1, 'status' => 'expired', 'gateway_response' => '{"email":"eva@example.com"}']);

        $source = new ShopRetentionSource();
        $this->assertSame(1, $source->purge(ShopRetentionSource::UNPAID_ORDERS, now()->subDays(180)));
        $this->assertSame([$gone->id], ShopOrder::whereNotNull('anonymized_at')->pluck('id')->all());

        $erased = $gone->fresh();
        $this->assertSame([$gone->order_number, $gone->final_amount, 'CZ'], [$erased->order_number, $erased->final_amount, $erased->shipping_country]);
        $this->assertSame('Anonymized customer', $erased->contact()['full_name']);
        $this->assertSame([null], array_values(array_unique(array_map(fn ($field) => $erased->{$field}, array_diff(array_keys(self::CONTACT), ['customer_first_name', 'customer_last_name', 'shipping_country'])))));
        $this->assertNull(DB::table('shop_payments')->where('order_id', $gone->id)->value('gateway_response'));
        $this->assertSame(['anonymized'], CoreRecordHistory::where('record_type', 'shop_order')->where('record_id', $gone->id)->pluck('event')->all());
        $this->assertSame(0, $source->purge(ShopRetentionSource::UNPAID_ORDERS, now()->subDays(180)));
    }

    /**
     * @description The period of the other orders runs from the end of the year (of the installation), also in the trash.
     * @input Orders of 31 December 2026 22:30 UTC (23:30 in Prague), 23:30 UTC (already 2027 in Prague); 31 December 2036; 1 January 2037.
     * @output Nothing; then only the order of 2026.
     */
    public function test_orders_after_the_accounting_period(): void
    {
        $order = $this->sale(['status' => 'delivered', 'payment_status' => 'paid', 'billing_address' => 'Dlouhá 5', 'billing_city' => 'Brno', 'billing_country' => 'CZ'], '2026-12-31 22:30:00');
        $next = $this->sale(['status' => 'delivered', 'payment_status' => 'paid'], '2026-12-31 23:30:00');
        $order->delete();
        $source = new ShopRetentionSource();
        $purge = fn () => $source->purge(ShopRetentionSource::ORDERS, now()->subDays($source->defaults()['shop_orders']));

        $this->travelTo('2036-12-31 12:00:00');
        $this->assertSame(0, $purge());
        $this->travelTo('2037-01-01 12:00:00');
        $this->assertSame(1, $purge());
        $this->assertNotNull($order->fresh()->anonymized_at);
        $this->assertSame([null, null, null], [$order->fresh()->billing_address, $order->fresh()->billing_city, $order->fresh()->billing_country]);
        $this->assertSame('Eva', $next->fresh()->customer_first_name);
    }

    /**
     * @description Customers go when no order with personal data needs them: one without orders is deleted, one with erased orders anonymised.
     * @input Old customers: without orders, with an erased order, with a kept order, with a user account; a young one without orders.
     * @output 2 processed: deleted, anonymised; the others as they were.
     */
    public function test_customers(): void
    {
        [$none, $erased, $kept, $account, $young] = array_map(fn ($i) => $this->customer(['email' => "c{$i}@example.com"]), range(1, 5));
        $this->sale(['status' => 'canceled'], null, $erased)->anonymize();
        $this->sale(['status' => 'delivered'], null, $kept);
        $account->forceFill(['user_id' => User::query()->value('id') ?? $this->user()->id])->save();
        DB::table('shop_customers')->where('id', '!=', $young->id)->update(['updated_at' => now()->subDays(400)]);

        $this->assertSame(2, (new ShopRetentionSource())->purge(ShopRetentionSource::CUSTOMERS, now()->subDays(365)));
        $this->assertNull(ShopCustomer::withTrashed()->find($none->id));
        $this->assertTrue($erased->fresh()->isAnonymized());
        $this->assertSame(['c3@example.com', 'c4@example.com', 'c5@example.com'], ShopCustomer::whereKey([$kept->id, $account->id, $young->id])->orderBy('id')->pluck('email')->all());
    }

    /**
     * @description An erased customer: finished orders lose the phone and the notes at once, an order on its way when it is finished;
     *   the name, address and e-mail stay. The history does not keep the removed values.
     * @input A delivered (with a changed phone in its history) and a shipped order; anonymize(); the shipped one delivered; the daily clean-up.
     * @output Contact without the phone; the shipped one complete, then the same; the orders of others untouched.
     */
    public function test_erased_customer_and_his_orders(): void
    {
        $this->signIn($this->userWith(['shop-customers-delete', 'shop-delete-permanently']));
        $customer = $this->customer(['email' => 'eva@example.com']);
        $done = $this->sale(['status' => 'delivered'], null, $customer);
        $done->update(['customer_phone' => '777999888', 'status' => 'delivered']);
        $sent = $this->sale(['status' => 'shipped'], null, $customer);
        $other = $this->sale(['status' => 'delivered']);

        $this->permanently("/api/shop/customers/{$customer->id}/anonymize", ['confirmed' => true], 'POST')->assertOk();
        $extra = fn (ShopOrder $order) => array_values($order->fresh()->only(['customer_phone', 'notes', 'customer_note']));
        $this->assertSame([null, null, null], $extra($done));
        $this->assertSame(['Eva Nova', 'eva@example.com', 'Main 1'], [$done->fresh()->contact()['full_name'], $done->fresh()->customer_email, $done->fresh()->shipping_address]);
        $history = CoreRecordHistory::where('record_type', 'shop_order')->where('record_id', $done->id)->get();
        $this->assertGreaterThan(0, $history->count());
        $this->assertStringNotContainsString('777', $history->toJson());
        $this->assertSame(['777111222', 'VIP', 'Ring twice'], $extra($sent));

        $sent->update(['status' => 'delivered']);
        $this->assertSame(['shop_order_contacts' => 1, 'shop_complaint_contacts' => 0], (new ShopRetentionSource())->cleanUp());
        $this->assertSame([null, null, null], $extra($sent));
        $this->assertSame(['777111222', 'VIP', 'Ring twice'], $extra($other));
    }

    /**
     * @description Export of the data of a customer: his record, orders with goods and withdrawals; no secrets, nothing about others.
     * @input POST as a user without / with the permissions; an unknown and an anonymised customer.
     * @output 403; 200 without caching, logged without the data; 404; 409.
     */
    public function test_export(): void
    {
        $customer = $this->customer(['email' => 'eva@example.com', 'notes' => 'Regular']);
        $order = $this->sale(['status' => 'delivered', 'terms_hash' => str_repeat('a', 64), 'billing_address' => 'Dlouhá 5', 'billing_country' => 'CZ'], null, $customer);
        $order->items()->create(['product_id' => $this->product(['name' => 'Mug'])->id, 'product_name' => 'Mug', 'quantity' => 2, 'unit_price' => 5, 'total_price' => 10]);
        ShopWithdrawal::create(['order_id' => $order->id, 'order_number' => $order->order_number, 'name' => 'Eva', 'email' => 'eva@example.com']);
        DB::table('shop_payments')->insert(['order_id' => $order->id, 'amount' => 10, 'status' => 'completed', 'return_hash' => str_repeat('b', 64), 'gateway_response' => '{"secret":"x"}']);
        $this->sale(['customer_first_name' => 'Somebody']);
        $url = "/api/shop/customers/{$customer->id}/export-data";

        $this->signIn($this->userWith(['shop-customers-view']));
        $this->postJson($url)->assertForbidden();
        $this->signIn($this->userWith(['shop-customers-view', 'shop-orders-view']));
        $response = $this->postJson($url)->assertOk()->assertJsonCount(1, 'data.orders')
            ->assertJsonPath('data.customer.email', 'eva@example.com')->assertJsonPath('data.customer.notes', 'Regular')
            ->assertJsonPath('data.orders.0.billing_address', 'Dlouhá 5')->assertJsonPath('data.orders.0.items.0.product_name', 'Mug')->assertJsonPath('data.orders.0.customer_note', 'Ring twice')
            ->assertJsonPath('data.orders.0.withdrawals.0.name', 'Eva')->assertJsonPath('data.orders.0.payments.0.status', 'completed');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        foreach (['secret', str_repeat('b', 64), 'Somebody'] as $never) {
            $this->assertStringNotContainsString($never, $response->getContent());
        }
        $this->assertStringNotContainsString('eva@', json_encode(ShopLog::where('event_type', 'personal_data_export')->sole()->toArray()));

        $this->postJson('/api/shop/customers/999/export-data')->assertNotFound();
        $customer->anonymize();
        $this->postJson($url)->assertStatus(409);
    }
}
