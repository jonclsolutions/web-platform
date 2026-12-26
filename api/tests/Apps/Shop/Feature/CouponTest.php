<?php

/**
 * @file CouponTest.php
 * @path api/tests/Apps/Shop/Feature/CouponTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the coupons administration (ShopCouponController): list,
 *   create / edit with validation, delete / restore and emptying the trash (coupons used by
 *   an order are kept).
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopCoupon;
use Tests\Apps\Shop\Support\ShopFixtures;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * @description /api/shop/coupons.
 */
class CouponTest extends TestCase
{
    use ShopFixtures;

    /** @var string[] All coupon permissions. */
    private const ALL = ['shop-coupons-view', 'shop-coupons-create', 'shop-coupons-update', 'shop-coupons-delete', 'shop-delete-permanently'];

    /**
     * @description A valid coupon form body.
     * @param array<string, mixed> $overrides Field overrides.
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge(['code' => 'WINTER', 'discount_type' => 'fixed', 'discount_value' => 5, 'applies_to' => 'all', 'is_active' => 'true'], $overrides);
    }

    /**
     * @description A percent discount above 100 % would pay the buyer (shop audit 2026-12-24, N-04) -
     *   refused when creating and editing; a fixed discount may be any amount.
     * @input percent 100.01, percent 100, fixed 500; edit of the percent coupon to 150.
     * @output 422 discount_value, 201, 201, 422.
     */
    public function test_percent_discount_is_at_most_100(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $this->postJson('/api/shop/coupons', $this->payload(['discount_type' => 'percent', 'discount_value' => 100.01]))->assertStatus(422)->assertJsonValidationErrors(['discount_value']);
        $id = $this->postJson('/api/shop/coupons', $this->payload(['discount_type' => 'percent', 'discount_value' => 100]))->assertCreated()->json('data.id');
        $this->postJson('/api/shop/coupons', $this->payload(['code' => 'BIG', 'discount_value' => 500]))->assertCreated();
        $this->putJson("/api/shop/coupons/{$id}", $this->payload(['discount_type' => 'percent', 'discount_value' => 150]))->assertStatus(422)->assertJsonValidationErrors(['discount_value']);
    }

    /**
     * @description List: permission, newest first, search, filters, trash, pagination, export.
     * @input A (SAVE10 percent), B (FIX5 fixed, inactive, 'Spring'), C trashed.
     * @output Each filter returns the expected coupon.
     */
    public function test_index(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/shop/coupons')->assertStatus(403);

        $this->signIn($this->userWith(['shop-coupons-view']));
        $a = $this->coupon();
        $b = $this->coupon(['code' => 'FIX5', 'discount_type' => 'fixed', 'is_active' => false, 'description' => 'Spring']);
        $this->coupon(['code' => 'GONE'])->delete();

        $ids = fn (string $q) => array_column($this->getJson("/api/shop/coupons?{$q}")->json('data'), 'id');
        $this->assertSame([$b->id, $a->id], $ids(''));
        $this->assertSame([$b->id], $ids('search=Spri'));
        $this->assertSame([$a->id], $ids('discount_type=percent'));
        $this->assertSame([$b->id], $ids('is_active=0'));
        $this->assertSame([], $ids('applies_to=products'));
        $this->assertSame(['GONE'], array_column($this->getJson('/api/shop/coupons?only_trashed=1')->json('data'), 'code'));
        $this->getJson('/api/shop/coupons?per_page=1')->assertJson(['meta' => ['total' => 2, 'last_page' => 2]]);
        $this->getJson('/api/shop/coupons?no_pagination=1')->assertOk()->assertJsonCount(2, 'data');
    }

    /**
     * @description A day of validity is a day of the installation, whatever the zone of the admin
     *   (the shop and its customers live there - audit 2026-12-03 U4); "Platí do" is valid as a
     *   whole day (U5). Stored in UTC, answered as days.
     * @input POST valid_from 2026-12-01 with X-Timezone America/New_York; valid_until 2026-12-31.
     * @output valid_from '2026-12-01' stored 2026-11-30 23:00 UTC; valid_until '2026-12-31' stored
     *   2026-12-31 22:59:59 UTC; the same bounds as moments valid_from_at / valid_until_at (UTC ISO,
     *   for a check in the browser - 2nd round R1).
     */
    public function test_days_of_validity_in_the_zone_of_the_person(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $from = $this->postJson('/api/shop/coupons', $this->payload(['code' => 'NEWYORK', 'valid_from' => '2026-12-01']), ['X-Timezone' => 'America/New_York'])
            ->assertCreated()->assertJsonPath('data.valid_from', '2026-12-01')
            ->assertJsonPath('data.valid_from_at', '2026-11-30T23:00:00.000000Z')->json('data.id');
        $until = $this->postJson('/api/shop/coupons', $this->payload(['code' => 'LASTDAY', 'valid_until' => '2026-12-31']))
            ->assertCreated()->assertJsonPath('data.valid_until', '2026-12-31')
            ->assertJsonPath('data.valid_until_at', '2026-12-31T22:59:59.000000Z')->assertJsonPath('data.valid_from_at', null)->json('data.id');
        $stored = fn (int $id, string $column) => \Illuminate\Support\Facades\DB::table('shop_coupons')->where('id', $id)->value($column);
        $this->assertSame(['2026-11-30 23:00:00', '2026-12-31 22:59:59'], [$stored($from, 'valid_from'), $stored($until, 'valid_until')]);
    }

    /**
     * @description Create and edit: validation (unique code, dates, type), boolean parsing of
     *   is_active, detail also of a trashed coupon, 404s, database errors.
     * @input POST valid ('false' active); POST same code; POST invalid; GET; PUT; PUT other's code;
     *        /999; for products without / with an unknown / with a product; failing UPDATE / INSERT.
     * @output 201 is_active false, valid_until the day '2026-12-01';
     *   422 "This coupon code already exists."; 422 errors; 200; 200; 422; 404; 500 / 500.
     */
    public function test_store_show_update(): void
    {
        $this->signIn($this->userWith(self::ALL));

        $id = $this->postJson('/api/shop/coupons', $this->payload(['is_active' => 'false', 'valid_from' => '2026-11-01', 'valid_until' => '2026-12-01']))
            ->assertCreated()->assertJsonPath('data.is_active', false)->assertJsonPath('data.valid_until', '2026-12-01') /* a day of the installation (U4) */->json('data.id');
        $this->assertShopLog('create', 'Created coupon: WINTER');
        $this->postJson('/api/shop/coupons', $this->payload())->assertStatus(422)->assertJsonPath('errors.code.0', 'This coupon code already exists.');
        $this->postJson('/api/shop/coupons', ['code' => 'AB', 'discount_type' => 'gift', 'valid_from' => '2026-12-01', 'valid_until' => '2026-11-01'])
            ->assertStatus(422)->assertJsonValidationErrors(['code', 'discount_type', 'discount_value', 'applies_to', 'is_active', 'valid_until']);

        // A coupon for chosen goods says for which ones (D-03); for all goods the choice is dropped.
        $product = $this->product();
        $this->putJson("/api/shop/coupons/{$id}", $this->payload(['applies_to' => 'products']))->assertStatus(422)->assertJsonValidationErrors(['target_ids']);
        $this->putJson("/api/shop/coupons/{$id}", $this->payload(['applies_to' => 'products', 'target_ids' => [999]]))->assertStatus(422)->assertJsonValidationErrors(['target_ids.0']);
        $this->putJson("/api/shop/coupons/{$id}", $this->payload(['applies_to' => 'products', 'target_ids' => [$product->id]]))->assertOk()->assertJsonPath('data.target_ids', [$product->id]);
        $this->putJson("/api/shop/coupons/{$id}", $this->payload(['target_ids' => [$product->id]]))->assertOk()->assertJsonPath('data.target_ids', []);

        $other = $this->coupon();
        ShopCoupon::find($id)->delete();
        $this->getJson("/api/shop/coupons/{$id}")->assertOk()->assertJsonPath('data.deleted_at', fn ($v) => $v !== null);
        $this->getJson('/api/shop/coupons/999')->assertStatus(404);
        $this->putJson("/api/shop/coupons/{$id}", $this->payload(['discount_value' => 7]))->assertOk()->assertJsonPath('data.discount_value', '7.00');
        $this->assertShopLog('update', 'Updated coupon: WINTER');
        $this->putJson("/api/shop/coupons/{$id}", $this->payload(['code' => 'SAVE10']))->assertStatus(422);
        $this->putJson('/api/shop/coupons/999', $this->payload(['code' => 'NEW1']))->assertStatus(404);

        $this->failOn('shop_coupons', 'UPDATE');
        $this->putJson("/api/shop/coupons/{$other->id}", $this->payload(['code' => 'SAVE10']))->assertStatus(500)->assertJson(['message' => 'Update failed.']);
        $this->failOn('shop_coupons', 'INSERT');
        $this->postJson('/api/shop/coupons', $this->payload(['code' => 'NEW2']))->assertStatus(500)->assertJson(['message' => 'Error creating coupon.']);
    }

    /**
     * @description Delete (soft / permanent), restore, emptying the trash keeps coupons that an
     *   order references; 404s; database error.
     * @input A, B, C (used by an order), D; actions in sequence; failing DELETE.
     * @output 204s; A restored; trash emptied except C (log "1 out of 2"); 404; 500.
     */
    public function test_delete_restore_and_trash(): void
    {
        $this->signIn($this->userWith(self::ALL));
        [$a, $b, $c, $d] = [$this->coupon(['code' => 'AAA']), $this->coupon(['code' => 'BBB']), $this->coupon(['code' => 'CCC']), $this->coupon(['code' => 'DDD'])];
        $this->order(null, ['coupon_id' => $c->id]);

        $this->deleteJson("/api/shop/coupons/{$a->id}")->assertNoContent();
        $this->assertSoftDeleted($a);
        $this->permanently("/api/shop/coupons/{$b->id}?force_delete=1")->assertNoContent();
        $this->assertNull(ShopCoupon::withTrashed()->find($b->id));
        $this->deleteJson('/api/shop/coupons/999')->assertStatus(404);
        $this->postJson("/api/shop/coupons/{$a->id}/restore")->assertOk()->assertJsonPath('data.deleted_at', null);
        $this->assertShopLog('restore', "Restored coupon ID: {$a->id}");
        $this->postJson('/api/shop/coupons/999/restore')->assertStatus(404);

        $c->delete();
        $d->delete();
        $this->permanently("/api/shop/coupons/{$c->id}?force_delete=1")->assertStatus(422)->assertJsonPath('error_code', 'SHOP_COUPON_USED');
        $this->permanently('/api/shop/coupons/force-delete-all')->assertOk()->assertJsonPath('data', ['deleted_count' => 1, 'skipped_count' => 1]);
        $this->assertSame([$c->id], ShopCoupon::onlyTrashed()->pluck('id')->all());
        $this->assertShopLog('force_delete_all', 'Permanently deleted: 1 out of 2');

        $e = $this->coupon(['code' => 'EEE']);
        $e->delete();
        $this->failOn('shop_coupons', 'DELETE');
        $this->permanently('/api/shop/coupons/force-delete-all')->assertStatus(500)->assertJson(['message' => 'Error clearing coupon trash.']);
    }

    /**
     * @description The end of validity of the old coupons (typed as a day = 00:00 of the last day)
     *   moves to 23:59:59 of that day of the installation; another time stays; down() returns (U5).
     * @input Coupons valid_until 2026-12-30 23:00 UTC (= 31. 12. 00:00 Prague) and 2026-12-31 10:00
     *   UTC; up(); down().
     * @output 2026-12-31 22:59:59 and 10:00 kept; after down() 2026-12-30 23:00 again.
     */
    public function test_coupons_valid_through_their_last_day(): void
    {
        $base = ['discount_type' => 'fixed', 'discount_value' => 5, 'applies_to' => 'all', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()];
        $day = DB::table('shop_coupons')->insertGetId($base + ['code' => 'DAY', 'valid_until' => '2026-12-30 23:00:00']);
        $time = DB::table('shop_coupons')->insertGetId($base + ['code' => 'TIME', 'valid_until' => '2026-12-31 10:00:00']);
        $migration = require base_path('app/Apps/Shop/Database/Migrations/2026_12_04_000001_coupon_validity_to_end_of_day.php');

        $migration->up();
        $this->assertSame(['2026-12-31 22:59:59', '2026-12-31 10:00:00'], [DB::table('shop_coupons')->where('id', $day)->value('valid_until'), DB::table('shop_coupons')->where('id', $time)->value('valid_until')]);
        $migration->down();
        $this->assertSame('2026-12-30 23:00:00', DB::table('shop_coupons')->where('id', $day)->value('valid_until'));
    }
}
