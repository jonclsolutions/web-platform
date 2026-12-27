<?php

/**
 * @file DemoShopDataCommandTest.php
 * @path api/tests/Apps/Shop/Feature/DemoShopDataCommandTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of `php artisan demo:shop` (DemoShopDataCommand): it refuses to run outside a local installation; a local run writes
 *   marked records into every table of the e-shop, with a stock that agrees with its movements and prices that add up; it repeats without doubling,
 *   and `--remove` deletes only the demo records - never an order made of demo goods during a test.
 * @dependencies
 * - Tests\TestCase (InteractsWithAccounts), ShopFixtures; the clock frozen at 2026-12-07 10:00 UTC.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopCategory;
use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Support\ShopFeatures;
use Tests\Apps\Shop\Support\ShopFixtures;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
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
        Storage::fake('public');
        Storage::fake('local');
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake(['www.cnb.cz/*' => Http::response("04.12.2026 #235\nzemě|měna|množství|kód|kurz\nEMU|euro|1|EUR|24,300\n")]);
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
     * @description A local run writes marked records that the dashboard shows; a second run replaces them; a bad --days is refused; --remove deletes only them.
     * @input Local; a real record; demo:shop --days=30 twice; --days=3; --remove; the dashboard as the sysadmin.
     * @output marked customers (example.com) and orders, paid delivered ones and waiting new ones; the same counts after the second run; exit 1 for 3; the
     *   dashboard has revenue (money) and orders > 0 and an average order; after --remove only the real customer, order and log row, no product and no picture.
     */
    public function test_writes_marked_records_and_removes_only_them(): void
    {
        $this->order($this->customer(['email' => 'real@example.org']), ['order_number' => '202612-0001']);
        ShopLog::query()->insert(['origin' => '10.0.0.1', 'event_type' => 'update', 'module' => 'ShopOrder', 'description' => 'Real row', 'created_at' => now()]);
        $this->run30();
        $demo = ShopOrder::where('order_number', 'like', 'DEMO-%');
        $this->assertGreaterThan(20, (clone $demo)->count());
        $this->assertGreaterThan(0, (clone $demo)->where('status', 'delivered')->where('payment_status', 'paid')->count());
        $this->assertGreaterThan(0, (clone $demo)->where('status', 'pending')->count());
        $this->assertSame(0, ShopCustomer::where('email', 'like', 'demo-zakaznik-%')->where('email', 'not like', '%@example.com')->count());
        $first = $this->counts();
        $this->run30();
        $this->assertSame($first, $this->counts());
        $this->app->detectEnvironment(fn () => 'local');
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
        $this->assertSame([0, []], [ShopProduct::withTrashed()->count(), [...Storage::disk('public')->allFiles('products'), ...Storage::disk('local')->allFiles('shop')]]);
    }

    /**
     * @description With every part switched on there is something in every table of the e-shop, and it holds together.
     * @input demo:shop --days=30 --parts; the rates of the bank; afterwards the scheduled commands of the e-shop.
     * @output No empty table; pieces of every item = the sum of its movements, never below zero; the lines and the shipping give the price; no order from the
     *   future; nothing is e-mailed, reminded, canceled or issued for a demo order; every part is on.
     */
    public function test_fills_every_table_with_data_that_agree(): void
    {
        $this->sysadmin();
        $this->seed(\App\Apps\Shop\Database\Seeders\ShopBaseDataSeeder::class);
        $this->run30('--parts');

        $this->assertSame([], array_values(array_filter(array_column(Schema::getTables(), 'name'), fn (string $table) => str_starts_with($table, 'shop_') && !DB::table($table)->exists())));
        $this->assertSame([], ShopFeatures::off());
        foreach (DB::table('shop_products as p')->leftJoin('shop_product_variants as v', 'v.product_id', '=', 'p.id')->get(['p.id', 'v.id as variant', 'p.stock_quantity as own', 'v.stock_quantity as pieces']) as $item) {
            $movements = DB::table('shop_stock_movements')->where(['product_id' => $item->id, 'variant_id' => $item->variant]);
            $this->assertSame((int) ($item->variant ? $item->pieces : $item->own), (int) (clone $movements)->sum('pieces'));
            $this->assertSame(0, $movements->where('stock_after', '<', 0)->count());
        }
        foreach (ShopOrder::with('items')->get() as $order) {
            $this->assertEqualsWithDelta((float) $order->final_amount, $order->items->sum('total_price') - $order->discount_amount + $order->shipping_amount, 0.005, $order->order_number);
        }
        $this->assertSame(0, ShopOrder::where('created_at', '>', now())->count());

        $before = [ShopInvoice::count(), ShopOrder::where('status', 'canceled')->count()];
        foreach (['shop:invoices', 'shop:unpaid-orders', 'shop:cart-reminders', 'shop:sync-payments'] as $command) {
            $this->artisan($command)->assertExitCode(0);
        }
        $this->assertSame($before, [ShopInvoice::count(), ShopOrder::where('status', 'canceled')->count()]);
        Mail::assertNothingOutgoing();
    }

    /**
     * @description What was made of demo goods during a test is not lost with them, and the next run goes on with the same goods.
     * @input demo:shop; an own order of a demo product and an own product in a demo category; --remove; demo:shop again.
     * @output After --remove the order, its goods and the category stay, the other goods are gone; after the next run every demo product is there once.
     */
    public function test_keeps_what_real_records_use(): void
    {
        $this->run30();
        $mug = ShopProduct::where('sku', 'DEMO-HRNEK')->sole();
        $category = ShopCategory::where('slug', 'demo-papir')->sole();
        $order = $this->order(null, ['order_number' => '202612-0009'], [[$mug, 1]]);
        $this->product(['name' => 'Own', 'sku' => 'OWN-1', 'category_id' => $category->id]);
        $codes = ShopProduct::orderBy('sku')->pluck('sku')->all();

        $this->run30('--remove');
        $this->assertTrue($order->fresh()->items()->where('product_id', $mug->id)->exists());
        $this->assertSame(['DEMO-HRNEK', 'OWN-1'], ShopProduct::orderBy('sku')->pluck('sku')->all());
        $this->assertTrue(ShopCategory::whereKey($category->id)->exists());
        $this->assertFalse(ShopCategory::where('slug', 'demo-tricka')->exists());

        $this->run30();
        $this->assertSame($codes, ShopProduct::orderBy('sku')->pluck('sku')->all());
    }

    /**
     * @description Runs the command on a local installation, 30 days back.
     * @param string $more More options.
     * @return void
     */
    private function run30(string $more = ''): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $this->artisan(trim("demo:shop --days=30 {$more}"))->assertExitCode(0);
        $this->app->detectEnvironment(fn () => 'testing');
    }

    /**
     * @description Numbers of the demo records (to compare two runs).
     * @return array<int, int>
     */
    private function counts(): array
    {
        return [ShopCustomer::count(), ShopOrder::count(), ShopLog::count(), ShopProduct::count(), ShopInvoice::count()];
    }
}
