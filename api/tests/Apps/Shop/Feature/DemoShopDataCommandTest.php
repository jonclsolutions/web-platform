<?php

/**
 * @file DemoShopDataCommandTest.php
 * @path api/tests/Apps/Shop/Feature/DemoShopDataCommandTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of `php artisan demo:shop` (DemoShopDataCommand): it refuses to run outside a local
 *   installation; a local run writes marked demo records over the period (customers, orders without a payment method, log rows) that the
 *   dashboard shows, repeats without doubling, and `--remove` deletes only the demo records.
 * @dependencies
 * - Tests\TestCase (InteractsWithAccounts), ShopFixtures; the clock frozen at 2026-12-07 10:00 UTC.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopProduct;
use Tests\Apps\Shop\Support\ShopFixtures;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * @description php artisan demo:shop [--days] [--remove].
 */
class DemoShopDataCommandTest extends TestCase
{
    use ShopFixtures;

    /**
     * @description Freezes the clock.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 10:00:00');
    }

    /**
     * @description Unfreezes the clock.
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @description Outside APP_ENV=local nothing is written.
     * @input Environment testing; demo:shop.
     * @output Exit 1 with the reason; no demo record.
     */
    public function test_refuses_outside_a_local_installation(): void
    {
        $this->artisan('demo:shop')->expectsOutputToContain('local installation')->assertExitCode(1);
        $this->assertSame(0, ShopOrder::count() + ShopLog::count());
    }

    /**
     * @description A local run writes marked records that the dashboard shows; a second run
     *   replaces them; a bad --days is refused; --remove deletes only the demo records.
     * @input Local; a real record; demo:shop --days=30 twice; --days=3; --remove; the dashboard as
     *   the sysadmin.
     * @output marked customers (example.com) and orders (DEMO-, no payment method), paid delivered ones and pending new ones, no product made; the same counts after the second run; exit 1 for 3; the dashboard has revenue (money) and orders > 0 and an average order; after --remove only the real customer, order and log row.
     */
    public function test_writes_marked_records_and_removes_only_them(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $this->order($this->customer(['email' => 'real@example.org']), ['order_number' => '202612-0001']);
        ShopLog::query()->insert(['origin' => '10.0.0.1', 'event_type' => 'update', 'module' => 'ShopOrder', 'description' => 'Real row', 'created_at' => now()]);
        $products = ShopProduct::count();
        $this->artisan('demo:shop --days=30')->assertExitCode(0);
        $demo = ShopOrder::where('order_number', 'like', 'DEMO-%');
        $this->assertGreaterThan(20, (clone $demo)->count());
        $this->assertSame(0, (clone $demo)->whereNotNull('payment_method_id')->count());
        $this->assertGreaterThan(0, (clone $demo)->where('status', 'delivered')->where('payment_status', 'paid')->count());
        $this->assertGreaterThan(0, (clone $demo)->where('status', 'pending')->count());
        $this->assertSame(0, ShopCustomer::where('email', 'like', 'demo-zakaznik-%')->where('email', 'not like', '%@example.com')->count());
        $this->assertSame($products, ShopProduct::count());
        $first = $this->counts();
        $this->artisan('demo:shop --days=30')->assertExitCode(0);
        $this->assertSame($first, $this->counts());
        $this->artisan('demo:shop --days=3')->assertExitCode(1);

        $this->signIn($this->sysadmin());
        $metrics = collect($this->getJson('/api/core/dashboard/trends?module=shop&range=1m')->assertOk()->json('data.metrics'))->keyBy('key');
        $this->assertSame(['money', 'EUR'], [$metrics['revenue']['unit'], $metrics['revenue']['currency']]);
        $this->assertGreaterThan(0, $metrics['revenue']['current_sum']);
        $this->assertGreaterThan(0, $metrics['orders']['current_sum']);
        $this->assertGreaterThan(0, $metrics['avg_order']['current_sum']);
        $this->artisan('demo:shop --remove')->assertExitCode(0);
        $this->assertSame(['real@example.org'], ShopCustomer::pluck('email')->all());
        $this->assertSame(['202612-0001'], ShopOrder::pluck('order_number')->all());
        $this->assertSame(['Real row'], ShopLog::pluck('description')->all());
    }

    /**
     * @description Numbers of the demo records (to compare two runs).
     * @return array<int, int>
     */
    private function counts(): array
    {
        return [ShopCustomer::count(), ShopOrder::count(), ShopLog::count()];
    }
}
