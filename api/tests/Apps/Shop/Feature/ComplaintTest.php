<?php

/**
 * @file ComplaintTest.php
 * @path tests/Apps/Shop/Feature/ComplaintTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Tests of the complaints: entering, the legal period, settling, confirmations, reminders and the personal data.
 * @dependencies ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopComplaintMail;
use App\Apps\Shop\Models\ShopComplaint;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Services\CustomerDataExport;
use App\Apps\Shop\Services\ShopRetentionSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/complaints.
 */
class ComplaintTest extends TestCase
{
    use ShopFixtures;

    /** @description Address of the API. */
    private const URL = '/api/shop/complaints';

    /** @description Values of a complaint without its goods. */
    private const VALUES = ['quantity' => 1, 'name' => 'Eva Nová', 'email' => 'eva@example.com', 'phone' => '+420 777 000 111', 'description' => 'Torn <b>seam</b>', 'demand' => 'repair', 'received_on' => '2026-11-10'];

    /**
     * @description Freezes the clock and signs an administrator of the orders in.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 10:00:00');
        Mail::fake();
        $this->signIn($this->userWith(['view-eshop', 'shop-orders-view', 'shop-orders-update']));
    }

    /**
     * @description A stored complaint.
     * @param array<string, mixed> $values Other values.
     * @return ShopComplaint
     */
    private function complaint(array $values = []): ShopComplaint
    {
        static $number = 0;

        return ShopComplaint::create($values + self::VALUES + ['number' => 'REK-' . ++$number, 'product_name' => 'Shirt', 'due_on' => '2026-12-10']);
    }

    /**
     * @description From the order to the settlement: the customer and the goods come from the order, the period is 30 days, the customer gets both
     *   confirmations with what the law asks for.
     * @input Order with a shirt M, found by "# number"; a complaint received on 10 November with an e-mail; settled by a repair of 5 days; settled again.
     * @output contact and goods; REK-2026-0001 due on 10 December, 20 days left; the mails with the number, the day, the escaped description, the demand and
     *   the contact / the way and the duration; 422; the order lists it; log without the name.
     */
    public function test_course_of_a_complaint(): void
    {
        $shirt = $this->product(['name' => 'Shirt']);
        $order = $this->order(null, ['customer_first_name' => 'Eva', 'customer_last_name' => 'Nová', 'customer_email' => 'eva@example.com', 'status' => 'delivered'], [[$shirt, 2, $this->variant($shirt, ['variant_name' => 'M'])]]);
        $found = $this->getJson(self::URL . '/order?number=' . urlencode("# {$order->order_number}"))->assertOk()->assertJsonPath('data.name', 'Eva Nová')->json('data');
        $this->assertSame([['id' => $order->items[0]->id, 'name' => 'Shirt – M', 'quantity' => 2]], $found['items']);
        $this->getJson(self::URL . '/order?number=999')->assertOk()->assertJsonPath('data', null);

        $id = $this->postJson(self::URL, self::VALUES + ['order_id' => $order->id, 'order_item_id' => $found['items'][0]['id'], 'notify' => true])->assertCreated()
            ->assertJsonPath('data.number', 'REK-2026-0001')->assertJsonPath('data.due_on', '2026-12-10')->assertJsonPath('data.days_left', 20)->assertJsonPath('meta.notified', true)->json('data.id');
        Mail::assertQueued(ShopComplaintMail::class, function (ShopComplaintMail $mail) {
            $html = $mail->render();
            foreach (['REK-2026-0001', '10.11.2026', '10.12.2026', 'Torn &lt;b&gt;seam', 'Oprava', 'eva@example.com, +420 777 000 111', 'Shirt – M'] as $text) {
                $this->assertStringContainsString($text, $html);
            }

            return !$mail->resolved && $mail->hasTo('eva@example.com');
        });

        $this->postJson(self::URL . "/{$id}/resolve", ['resolution' => 'repair', 'notify' => true])->assertStatus(422)->assertJsonValidationErrors(['repair_days']);
        $this->postJson(self::URL . "/{$id}/resolve", ['resolution' => 'repair', 'repair_days' => 5, 'notify' => true])->assertOk()->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.days_left', null);
        Mail::assertQueued(ShopComplaintMail::class, fn (ShopComplaintMail $mail) => $mail->resolved && str_contains($mail->render(), 'Doba trvání opravy ve dnech') && str_contains($mail->render(), '20.11.2026'));
        $this->postJson(self::URL . "/{$id}/resolve", ['resolution' => 'refund'])->assertStatus(422)->assertJsonValidationErrors(['status']);
        $this->getJson("/api/shop/orders/{$order->id}")->assertJsonPath('data.complaints.0.number', 'REK-2026-0001');
        $this->assertShopLog('create', 'REK-2026-0001');
        $this->assertDatabaseMissing('shop_logs', ['description' => 'Eva']);
    }

    /**
     * @description A replacement can take the goods from the stock; a rejection needs its reasons and tells them.
     * @input Replacement of 2 pieces with 1 in the stock, then with 3; a rejection without and with the reasons
     * @output 422 and nothing changed; 1 left with a write-off under the number; 422; the reasons in the mail
     */
    public function test_replacement_and_rejection(): void
    {
        $lamp = $this->product(['name' => 'Lamp', 'stock_quantity' => 1]);
        $complaint = $this->complaint(['product_id' => $lamp->id, 'quantity' => 2, 'lang' => 'cz']);
        $body = ['resolution' => 'replacement', 'take_stock' => true];
        $this->postJson(self::URL . "/{$complaint->id}/resolve", $body)->assertStatus(422)->assertJsonPath('error_code', 'SHOP_OUT_OF_STOCK');
        $this->assertSame('open', $complaint->fresh()->status);
        $lamp->update(['stock_quantity' => 3]);
        $this->postJson(self::URL . "/{$complaint->id}/resolve", $body)->assertOk()->assertJsonPath('meta.notified', false);
        $this->assertSame(1, $lamp->fresh()->stock_quantity);
        $this->assertDatabaseHas('shop_stock_movements', ['reason' => 'damage', 'pieces' => -2, 'document' => $complaint->number]);

        $rejected = $this->complaint();
        $this->postJson(self::URL . "/{$rejected->id}/resolve", ['resolution' => 'rejected'])->assertStatus(422)->assertJsonValidationErrors(['statement']);
        $this->postJson(self::URL . "/{$rejected->id}/resolve", ['resolution' => 'rejected', 'statement' => 'Cut by scissors', 'notify' => true])->assertOk();
        Mail::assertQueued(ShopComplaintMail::class, fn (ShopComplaintMail $mail) => str_contains($mail->render(), 'Odůvodnění zamítnutí') && str_contains($mail->render(), 'Cut by scissors'));
    }

    /**
     * @description Goods without an order, a longer agreed period, changes, refusals.
     * @input Typed goods with a day in January; a change; a foreign item of an order; the future; the end before the start; a change of a settled one.
     * @output saved without an order; changed; 422 ×3; of the settled one only the note changes
     */
    public function test_entering_and_changing(): void
    {
        $id = $this->postJson(self::URL, self::VALUES + ['product_name' => 'Old lamp', 'due_on' => '2027-01-15'])->assertCreated()->assertJsonPath('data.due_on', '2027-01-15')
            ->assertJsonPath('data.order_id', null)->assertJsonPath('meta.notified', false)->json('data.id');
        $this->putJson(self::URL . "/{$id}", ['demand' => 'refund'] + self::VALUES)->assertOk()->assertJsonPath('data.demand', 'refund')->assertJsonPath('data.due_on', '2026-12-10')->assertJsonPath('data.product_name', 'Old lamp');

        [$order, $other] = [$this->order(null, [], [[$this->product(), 1]]), $this->order(null, [], [[$this->product(), 1]])];
        $this->postJson(self::URL, self::VALUES + ['order_id' => $order->id, 'order_item_id' => $other->items[0]->id])->assertStatus(422)->assertJsonValidationErrors(['order_item_id']);
        $this->postJson(self::URL, ['received_on' => '2026-11-21', 'product_name' => 'X'] + self::VALUES)->assertStatus(422)->assertJsonValidationErrors(['received_on']);
        $this->postJson(self::URL, self::VALUES + ['due_on' => '2026-11-09', 'product_name' => 'X'])->assertStatus(422)->assertJsonValidationErrors(['due_on']);

        $this->postJson(self::URL . "/{$id}/resolve", ['resolution' => 'refund'])->assertOk();
        $this->putJson(self::URL . "/{$id}", ['name' => 'Other', 'note' => 'Sent back'] + self::VALUES)->assertOk()->assertJsonPath('data.name', 'Eva Nová')->assertJsonPath('data.note', 'Sent back');
    }

    /**
     * @description Reminders of the period: the lists, the notification and the calendar; permissions.
     * @input Open complaints due in 3 and in 20 days, one over, one settled; an account without the orders; a reader
     * @output preset due = 2, open = 3; notification 2; event of the day and the reminder; 403s
     */
    public function test_reminders_and_permissions(): void
    {
        [$soon, , $over] = [$this->complaint(['due_on' => '2026-11-23']), $this->complaint(), $this->complaint(['due_on' => '2026-11-19'])];
        $this->complaint(['due_on' => '2026-11-21', 'status' => 'resolved']);
        $this->assertSame([$over->id, $soon->id], array_column($this->getJson(self::URL . '?preset=due')->assertOk()->json('data'), 'id'));
        $this->assertSame(-1, $this->getJson(self::URL . "/{$over->id}")->json('data.days_left'));
        $this->assertCount(3, $this->getJson(self::URL . '?preset=open')->json('data'));
        $kind = collect($this->getJson('/api/core/notifications')->json('data.kinds'))->firstWhere('kind', 'shop_complaints_due');
        $this->assertSame([2, '/admin/shop/complaints?preset=due'], [$kind['count'], $kind['link']]);
        $agenda = $this->getJson('/api/core/agenda?from=2026-11-20&to=2026-11-30')->assertOk();
        $this->assertSame([['complaint_due', '2026-11-23', $soon->number]], array_map(fn ($event) => [$event['type'], $event['date'], $event['subject']], $agenda->json('data.events')));
        $this->assertSame(3, collect($agenda->json('data.reminders'))->firstWhere('type', 'shop_complaints_open')['count']);

        $this->signIn($this->userWith(['shop-orders-view']));
        $this->postJson(self::URL, [])->assertForbidden();
        $this->postJson(self::URL . "/{$soon->id}/resolve", [])->assertForbidden();
        $this->getJson(self::URL . '/order?number=1')->assertForbidden();
        $this->signIn($this->userWith(['shop-customers-view']));
        $this->getJson(self::URL)->assertForbidden();
    }

    /**
     * @description Personal data: the export has the complaints; an erased customer loses the phone and the note of the settled ones; an open one keeps the order;
     *   the retention deletes the settled ones.
     * @input A customer with a settled and an open complaint; export; anonymisation; retention of the complaints with the cut-off after and before
     * @output both in the export; phone and note null only at the settled one; the order is not erasable; 1 deleted, the open one stays
     */
    public function test_personal_data(): void
    {
        $customer = $this->customer(['email' => 'eva@example.com']);
        $order = $this->order($customer, ['status' => 'delivered'], [[$this->product(), 1]]);
        $settled = $this->complaint(['order_id' => $order->id, 'status' => 'resolved', 'resolved_at' => now(), 'note' => 'Rude']);
        $open = $this->complaint(['order_id' => $order->id, 'note' => 'Call']);
        $this->assertSame([$settled->number, $open->number], array_column(CustomerDataExport::of($customer)['orders'][0]['complaints'], 'number'));

        $customer->anonymize();
        $this->assertSame([null, null, 'Eva Nová'], [$settled->fresh()->phone, $settled->fresh()->note, $settled->fresh()->name]);
        $this->assertSame('Call', $open->fresh()->note);
        $this->assertFalse(ShopOrder::erasable()->whereKey($order->id)->exists());

        $source = new ShopRetentionSource();
        $this->assertSame(0, $source->purge(ShopRetentionSource::COMPLAINTS, now()->subDay()));
        $this->assertSame(1, $source->purge(ShopRetentionSource::COMPLAINTS, now()->addDay()));
        $this->assertNotNull($open->fresh());
        $open->update(['status' => 'resolved', 'resolved_at' => now()]);
        $order->fresh()->anonymize();
        $this->assertNull($open->fresh());
    }

    /**
     * @description Nobody complains about more pieces than he bought; the detail says whether the money went back.
     * @input Order with 2 shirts: a complaint about 3, about 2, changed to 3 and to 1; the order paid 40, 15 returned.
     * @output 422 quantity, 201, 422, 200; order_money {EUR, 40, 15} in the detail, not in the list.
     */
    public function test_pieces_and_money_of_the_order(): void
    {
        $shirt = $this->product(['name' => 'Shirt']);
        $order = $this->order(null, [], [[$shirt, 2]]);
        $order->forceFill(['paid_amount' => 40, 'refunded_amount' => 15])->save();
        $body = self::VALUES + ['order_id' => $order->id, 'order_item_id' => $order->items[0]->id];
        $this->postJson(self::URL, ['quantity' => 3] + $body)->assertStatus(422)->assertJsonValidationErrors(['quantity']);
        $id = $this->postJson(self::URL, ['quantity' => 2] + $body)->assertCreated()->json('data.id');
        $this->putJson(self::URL . "/{$id}", ['quantity' => 3] + self::VALUES + ['due_on' => '2026-12-10'])->assertStatus(422)->assertJsonValidationErrors(['quantity']);
        $this->putJson(self::URL . "/{$id}", ['quantity' => 1] + self::VALUES + ['due_on' => '2026-12-10'])->assertOk();
        $this->assertEquals(['currency' => 'EUR', 'paid' => 40, 'refunded' => 15], $this->getJson(self::URL . "/{$id}")->json('data.order_money'));
        $this->assertArrayNotHasKey('order_money', $this->getJson(self::URL)->json('data.0'));
    }
}
