<?php

/**
 * @file GoodsReportTest.php
 * @path tests/Apps/Shop/Feature/GoodsReportTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Overviews of the goods and the e-mail about goods that are running out: what counts, currencies, purchase prices only for who may see them, one e-mail per fall.
 * @dependencies ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopLowStock;
use App\Apps\Shop\Models\ShopSiteSetting;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

class GoodsReportTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /** @var string */
    private const URL = '/api/shop/reports';

    /**
     * @description An e-shop with everything on, noon of a fixed day.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        ShopSiteSetting::create(['is_shop_active' => true, 'switched_off' => []]);
        $this->signIn($this->userWith(['view-eshop', 'shop-view-reports', 'shop-costs-view']));
    }

    /**
     * @description Best-selling goods of a period.
     * @input Paid orders in EUR and CZK with a returned piece and a discount; unpaid, canceled and older ones; goods returned whole.
     * @output Pieces without the returned ones, money of every currency by itself after the discount; the rest does not count; a reversed period is refused.
     */
    public function test_best_selling(): void
    {
        [$mug, $shirt, $back] = [$this->product(['name' => 'Hrnek']), $this->product(['name' => 'Tričko']), $this->product(['name' => 'Vrácené'])];
        $small = $this->variant($shirt, ['variant_name' => 'S']);
        $paid = ['payment_status' => 'paid', 'status' => 'delivered', 'currency' => 'EUR'];
        $this->order(null, $paid, [[$mug, 4], [$shirt, 1, $small]])->items()->where('product_id', $mug->id)->update(['restocked_quantity' => 1, 'discount_amount' => 84]);
        $this->order(null, ['currency' => 'CZK'] + $paid, [[$mug, 2]]);
        $this->order(null, $paid, [[$back, 1]])->items()->update(['discarded_quantity' => 1]);
        $this->order(null, ['payment_status' => 'unpaid'] + $paid, [[$shirt, 50, $small]]);
        $this->order(null, ['status' => 'canceled'] + $paid, [[$shirt, 50, $small]]);
        $this->order(null, $paid, [[$shirt, 50, $small]])->forceFill(['created_at' => '2026-05-31 21:00:00'])->save();

        // (4 × 121 − 84) × 3/4 = 300
        $this->getJson(self::URL . '/best?from=2026-06-01&to=2026-06-15')->assertOk()->assertExactJson(['data' => [
            ['name' => 'Hrnek', 'variant' => null, 'pieces' => 5, 'revenue' => ['CZK' => 242, 'EUR' => 300]],
            ['name' => 'Tričko', 'variant' => 'S', 'pieces' => 1, 'revenue' => ['EUR' => 121]],
        ]]);
        $this->getJson(self::URL . '/best?from=2026-06-15&to=2026-06-01')->assertStatus(422);
    }

    /**
     * @description Goods without a buyer.
     * @input Goods sold yesterday, 100 days ago, never; new goods; goods that are sold out.
     * @output For 90 days the never sold one first and then the old sale, with the value for who sees purchase prices.
     */
    public function test_idle_goods(): void
    {
        $old = ['stock_quantity' => 3, 'created_at' => '2025-01-01 00:00:00'];
        foreach (['Čerstvě prodané' => 1, 'Dávno prodané' => 100, 'Nikdy' => null, 'Vyprodané' => 100] as $name => $days) {
            $product = $this->product(['name' => $name] + ($name === 'Vyprodané' ? ['stock_quantity' => 0] : []) + $old, ['cost_price_eur' => 10]);
            $product->forceFill(['created_at' => $old['created_at']])->save();
            if ($days) {
                $this->order(null, [], [[$product, 1]])->forceFill(['created_at' => now()->subDays($days)])->save();
            }
        }
        $this->product(['name' => 'Nové', 'stock_quantity' => 5]);

        $rows = $this->getJson(self::URL . '/idle?days=90')->assertOk()->json('data');
        $this->assertSame([['Nikdy', null, 30], ['Dávno prodané', '2026-03-07T10:00:00.000000Z', 30]], array_map(fn (array $row) => [$row['name'], $row['last_sold'], $row['value']], $rows));
        $this->getJson(self::URL . '/idle?days=7')->assertStatus(422);

        $this->signIn($this->userWith(['view-eshop', 'shop-view-reports']));
        $this->getJson(self::URL . '/idle?days=90')->assertOk()->assertJsonPath('data.0.value', null);
        $this->getJson(self::URL . '/value')->assertForbidden();
    }

    /**
     * @description Value of the stock and the margins.
     * @input Goods bought for 40 and sold for 100 without VAT, 3 for sale and 2 set aside; goods without a purchase price; a seller without VAT.
     * @output Five pieces for 200, margin 60 = 60 %; the second is counted as unknown; without VAT the margin is from the whole price.
     */
    public function test_value_and_margin(): void
    {
        $lamp = $this->product(['name' => 'Lampa', 'stock_quantity' => 3], ['cost_price_eur' => 40, 'price_eur_without_vat' => 100, 'price_eur_with_vat' => 121]);
        // The form stores zero for an empty purchase price.
        $this->product(['name' => 'Bez nákupní', 'stock_quantity' => 1], ['cost_price_eur' => 0, 'price_eur_without_vat' => 100, 'price_eur_with_vat' => 121]);
        $this->order(null, ['status' => 'processing'], [[$lamp, 2]]);

        $data = $this->getJson(self::URL . '/value')->assertOk()->json('data');
        $this->assertEquals([['name' => 'Lampa', 'variant' => null, 'pieces' => 5, 'cost' => 40, 'price' => 100, 'margin' => 60, 'margin_percent' => 60, 'value' => 200],
            ['name' => 'Bez nákupní', 'variant' => null, 'pieces' => 1, 'cost' => null, 'price' => 100, 'margin' => null, 'margin_percent' => null, 'value' => null]], $data['rows']);
        $this->assertEquals([6, 200, 600, 1], [$data['pieces'], $data['value'], $data['sale_value'], $data['without_cost']]);

        ShopSiteSetting::first()->update(['is_vat_payer' => false]);
        $this->getJson(self::URL . '/value')->assertOk()->assertJsonPath('data.rows.0.margin', 81);
    }

    /**
     * @description Who gets in: the part is switched on and the account has the permission.
     * @input The part switched off; an account without the permission.
     * @output 404 like any page that is not here; 403.
     */
    public function test_part_and_permission(): void
    {
        ShopSiteSetting::first()->update(['switched_off' => ['reports']]);
        $this->getJson(self::URL . '/value')->assertNotFound();
        ShopSiteSetting::first()->update(['switched_off' => []]);
        $this->signIn($this->userWith(['view-eshop']));
        $this->getJson(self::URL . '/idle?days=30')->assertForbidden();
    }

    /**
     * @description E-mail about goods that are running out.
     * @input No address; an address with two low goods; the same stock again; one filled up; it falls again; goods not on sale.
     * @output Nothing without the address; one e-mail with both; no repeated one; a new one only about the goods that fell again.
     */
    public function test_low_stock_email(): void
    {
        Mail::fake();
        $mug = $this->product(['name' => 'Hrnek', 'stock_quantity' => 1, 'stock_warning_level' => 2]);
        $this->product(['name' => 'Miska', 'stock_quantity' => 0, 'stock_warning_level' => 2]);
        $this->product(['name' => 'Dost', 'stock_quantity' => 9, 'stock_warning_level' => 2]);
        $this->product(['name' => 'Skryté', 'stock_quantity' => 0, 'stock_warning_level' => 2, 'is_active' => false]);
        $this->artisan('shop:low-stock')->assertSuccessful();
        Mail::assertNothingQueued();

        ShopSiteSetting::first()->update(['low_stock_email' => 'sklad@example.com']);
        $this->artisan('shop:low-stock')->assertSuccessful();
        $this->artisan('shop:low-stock')->assertSuccessful();
        Mail::assertQueuedCount(1);
        Mail::assertQueued(ShopLowStock::class, function (ShopLowStock $mail) {
            $html = $mail->render();
            $this->assertStringContainsString('Hrnek', $html);
            $this->assertStringContainsString('preset=low_stock', $html);
            $this->assertStringNotContainsString('Skryté', $html);

            return $mail->hasTo('sklad@example.com') && $mail->count === 2 && $mail->all === 2;
        });

        $mug->update(['stock_quantity' => 8]);
        $this->artisan('shop:low-stock')->assertSuccessful();
        $mug->update(['stock_quantity' => 2]);
        $this->artisan('shop:low-stock')->assertSuccessful();
        Mail::assertQueuedCount(2);
        Mail::assertQueued(ShopLowStock::class, fn (ShopLowStock $mail) => $mail->rows === [['name' => 'Hrnek', 'pieces' => 2]] && $mail->all === 2);
    }

    /**
     * @description The e-mail switched off and on again starts from the whole list.
     * @input Low goods told once; the address emptied, the check, the address back.
     * @output The goods are told again.
     */
    public function test_low_stock_email_again(): void
    {
        Mail::fake();
        $this->product(['stock_quantity' => 0, 'stock_warning_level' => 2]);
        foreach (['sklad@example.com', null, 'sklad@example.com'] as $address) {
            ShopSiteSetting::first()->update(['low_stock_email' => $address]);
            $this->artisan('shop:low-stock')->assertSuccessful();
        }
        Mail::assertQueuedCount(2);
    }
}
