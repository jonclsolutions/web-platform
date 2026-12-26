<?php

/**
 * @file tests/Apps/Shop/Feature/CustomerMergeTest.php
 * @path Feature tests of merging the records of one person: the offered records, what moves, the e-mails that then belong to the kept record, erasure and rules.
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description ShopSchema, ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopCustomerEmail;
use App\Apps\Shop\Models\ShopOrder;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/customers/{id}/merge-candidates and /merge.
 */
class CustomerMergeTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /** @description Permissions of a person who may merge. */
    private const ALL = ['shop-customers-view', 'shop-customers-create', 'shop-customers-update', 'shop-customers-delete', 'shop-orders-view', 'shop-orders-create', 'shop-delete-permanently'];

    /**
     * @description Similar records are offered with the reason, others are found by a text.
     * @input Eva with a phone and IČO; the same phone, the same IČO, the same name in capitals, a stranger, an anonymised one, one in the trash.
     * @output Three with their reasons and the number of orders; the stranger by the search; 403 without the permission.
     */
    public function test_candidates(): void
    {
        $eva = $this->customer(['phone' => '+420777111222', 'ico' => '27082440']);
        $phone = $this->customer(['email' => 'a@example.com', 'first_name' => 'E.', 'phone' => '+420777111222']);
        $ico = $this->customer(['email' => 'b@example.com', 'first_name' => 'Firm', 'phone' => null, 'ico' => '27082440']);
        $name = $this->customer(['email' => 'c@example.com', 'first_name' => 'EVA', 'last_name' => 'NOVA', 'phone' => null]);
        $stranger = $this->customer(['email' => 'stranger@example.com', 'first_name' => 'Jan', 'last_name' => 'Novak', 'phone' => null]);
        $this->customer(['email' => 'd@example.com', 'phone' => '+420777111222'])->delete();
        $this->customer(['email' => 'e@example.com', 'phone' => '+420777111222'])->anonymize();
        $this->order($phone);
        $url = "/api/shop/customers/{$eva->id}/merge-candidates";

        $this->signIn($this->userWith(['shop-customers-view']));
        $this->getJson($url)->assertForbidden();
        $this->signIn($this->userWith(self::ALL));
        $rows = $this->getJson($url)->assertOk()->json('data');
        $this->assertSame([[$phone->id, ['phone'], 1], [$ico->id, ['ico'], 0], [$name->id, ['name'], 0]], array_map(fn (array $row) => [$row['id'], $row['reasons'], $row['orders_count']], $rows));
        $this->assertSame([$stranger->id], array_column($this->getJson("{$url}?search=stranger")->json('data'), 'id'));
    }

    /**
     * @description The orders move and keep their contact, missing data are filled in, nothing is overwritten; the other record is gone and
     *   its e-mail finds the kept one - in the checkout, in an order of the admin, in the search and for the limit of a coupon.
     * @input Eva without a city; her second record with a city, another phone, a note and an order with a coupon for one use; merged; orders with the old e-mail.
     * @output 403 without the password; one record with both orders; her phone; both notes; no new customer; the coupon refused; in the data export; erased.
     */
    public function test_merge(): void
    {
        $this->fakeCaptcha();
        $eva = $this->customer(['phone' => '+420777111222', 'notes' => 'First']);
        $second = $this->customer(['email' => 'second@example.com', 'phone' => '+420777999888', 'city' => 'Brno', 'notes' => 'Second']);
        $this->order($eva, ['customer_email' => 'eva@example.com', 'status' => 'confirmed', 'final_amount' => 100]);
        $coupon = $this->coupon(['max_usage_per_customer' => 1]);
        $moved = $this->order($second, ['customer_email' => 'second@example.com', 'status' => 'confirmed', 'final_amount' => 50, 'coupon_id' => $coupon->id]);
        $this->signIn($this->userWith(self::ALL));

        $this->postJson("/api/shop/customers/{$eva->id}/merge", ['customer_id' => $second->id])->assertForbidden()->assertJsonPath('error_code', 'PASSWORD_CONFIRMATION_REQUIRED');
        $this->permanently("/api/shop/customers/{$eva->id}/merge", ['customer_id' => $second->id], 'POST')->assertOk()
            ->assertJsonPath('data.phone', '+420777111222')->assertJsonPath('data.city', 'Brno')->assertJsonPath('data.notes', "First\nSecond")
            ->assertJsonPath('data.other_emails', 'second@example.com')->assertJsonPath('data.total_spent', 150);
        $this->assertNull(ShopCustomer::withTrashed()->find($second->id));
        $this->assertSame([$eva->id, 'second@example.com'], [$moved->fresh()->customer_id, $moved->fresh()->customer_email]);

        $body = ['email' => 'Second@Example.com', 'first_name' => 'Eva', 'last_name' => 'Nova', 'phone' => '777111222', 'address' => 'Main 1', 'city' => 'Praha', 'postal_code' => '11000', 'country' => 'CZ',
            'payment_method_id' => $this->paymentMethod()->id, 'shipping_method_id' => $this->shippingMethod()->id, 'items' => [['product_id' => $this->product()->id, 'quantity' => 1]], 'terms_accepted' => true, 'total_amount' => 126];
        $this->postJson('/api/shop/checkout/create-order', $body + $this->captcha())->assertCreated();
        $this->assertSame([$eva->id, 1], [ShopOrder::latest('id')->first()->customer_id, ShopCustomer::withTrashed()->count()]);
        $this->assertTrue($coupon->fresh()->isUsedUpBy('eva@example.com'));
        $this->assertSame([$eva->id], array_column($this->getJson('/api/shop/customers?search=second@')->json('data'), 'id'));
        $this->postJson("/api/shop/customers/{$eva->id}/export-data")->assertJsonPath('data.customer.other_emails', ['second@example.com'])->assertJsonCount(3, 'data.orders');

        $this->postJson('/api/shop/customers', ['email' => 'second@example.com', 'first_name' => 'X', 'last_name' => 'Y', 'is_active' => true])->assertStatus(422)->assertJsonValidationErrors(['email']);
        $this->assertStringNotContainsString('second@', json_encode(\App\Apps\Shop\Models\ShopLog::where('description', 'like', 'Merged customer%')->sole()->toArray()));
        $this->permanently("/api/shop/customers/{$eva->id}/anonymize", ['confirmed' => true], 'POST')->assertOk();
        $this->assertSame(0, ShopCustomerEmail::count());
    }

    /**
     * @description What cannot be merged.
     * @input The same record; an unknown one; one in the trash; an anonymised one.
     * @output 422 ×4, all records stay.
     */
    public function test_refusals(): void
    {
        $eva = $this->customer();
        $trashed = $this->customer(['email' => 'a@example.com']);
        $trashed->delete();
        $erased = $this->customer(['email' => 'b@example.com']);
        $erased->anonymize();
        $this->signIn($this->userWith(self::ALL));
        foreach ([$eva->id, 999, $trashed->id, $erased->id] as $id) {
            $this->permanently("/api/shop/customers/{$eva->id}/merge", ['customer_id' => $id], 'POST')->assertStatus(422)->assertJsonValidationErrors(['customer_id']);
        }
        $this->assertSame(3, ShopCustomer::withTrashed()->count());
    }
}
